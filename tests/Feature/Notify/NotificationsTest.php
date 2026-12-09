<?php

use App\Actions\Notify\SendInvitation;
use App\Actions\Rsvp\RecordRsvp;
use App\Enums\DeliveryChannel;
use App\Enums\DeliveryKind;
use App\Enums\DeliveryStatus;
use App\Enums\EventState;
use App\Enums\RsvpActor;
use App\Models\Contact;
use App\Models\Event;
use App\Models\Invitation;
use App\Notifications\Channels\TwilioChannel;
use App\Notifications\GuestInvitation;
use App\Notifications\HouseholdReplied;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->event = Event::sole();
    $this->host = $this->event->host;
    $this->priya = Invitation::firstWhere('name', 'Priya Patel');
    $this->smiths = Invitation::firstWhere('name', 'The Smiths');
    $this->chens = Invitation::firstWhere('name', 'The Chens');
    $this->priyaContact = Contact::firstWhere('name', 'Priya Patel');
});

function enableTwilio(): void
{
    config(['services.twilio' => ['sid' => 'AC123', 'token' => 'secret', 'from' => '+15005550006', 'messaging_service_sid' => null]]);
}

test('an invitation goes by email to each named guest who has an address', function () {
    Notification::fake();

    $count = app(SendInvitation::class)->handle($this->smiths);

    // Jane has an email; John and Ava don't; the extra guest Sam is never contacted.
    expect($count)->toBe(1)->and($this->smiths->fresh()->sent_at)->not->toBeNull();

    $jane = Contact::firstWhere('name', 'Jane Smith');
    Notification::assertSentTo($jane, GuestInvitation::class, function (GuestInvitation $n, array $channels) use ($jane) {
        $mail = $n->toMail($jane);

        return $channels === ['mail']
            && $mail->subject === "You're invited: Summer Garden Party"
            && $mail->actionUrl === $this->smiths->url()
            && $mail->replyTo === [[$this->host->email, $this->host->name]]
            && str_contains(implode(' ', $mail->introLines), 'Test User has invited you');
    });
    Notification::assertNotSentTo(Contact::firstWhere('name', 'John Smith'), GuestInvitation::class);
});

test('with Twilio set up, people with a phone also get a text, and both deliveries are logged', function () {
    enableTwilio();
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);

    app(SendInvitation::class)->handle($this->priya);

    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
        && $r['To'] === '+12025550143'
        && $r['From'] === '+15005550006'
        && str_contains($r['Body'], 'Priya, Test User invited you to Summer Garden Party')
        && str_contains($r['Body'], $this->priya->url())
        && str_contains($r['Body'], 'Reply STOP to opt out'));

    expect($this->priya->deliveries()->get()->map(fn ($d) => [$d->channel, $d->status, $d->kind])->sortBy(fn ($r) => $r[0]->value)->values()->all())
        ->toBe([
            [DeliveryChannel::Email, DeliveryStatus::Sent, DeliveryKind::Invitation],
            [DeliveryChannel::Sms, DeliveryStatus::Sent, DeliveryKind::Invitation],
        ]);
});

test('without Twilio settings nobody is texted', function () {
    Notification::fake();
    Http::fake();

    app(SendInvitation::class)->handle($this->priya);

    Notification::assertSentTo($this->priyaContact, GuestInvitation::class, fn ($n, array $channels) => $channels === ['mail']);
    Http::assertNothingSent();
});

test('a refused text is logged, and STOP refusals stop future texts', function () {
    enableTwilio();
    Http::fake(['api.twilio.com/*' => Http::response(['code' => 21610, 'message' => 'Attempt to send to unsubscribed recipient'], 400)]);

    app(SendInvitation::class)->handle($this->priya);

    $sms = $this->priya->deliveries()->where('channel', 'sms')->sole();
    expect($sms->status)->toBe(DeliveryStatus::Failed)
        ->and($sms->error)->toBe('They replied STOP to an earlier text.')
        ->and($this->priyaContact->fresh()->sms_opted_out_at)->not->toBeNull()
        ->and($this->priyaContact->fresh()->canReceiveSms())->toBeFalse();

    $this->actingAs($this->host)->get(route('events.show', $this->event))->assertSee('Text to Priya Patel failed');
});

test('a reminder goes only to people who have not replied', function () {
    Notification::fake();
    $send = app(SendInvitation::class);
    $send->handle($this->chens);

    // Wei answered maybe (and has the email); Lin hasn't answered but has no contact details.
    expect($send->handle($this->chens, DeliveryKind::Reminder))->toBe(0);

    $send->handle($this->priya);
    expect($send->handle($this->priya, DeliveryKind::Reminder))->toBe(1)
        ->and($this->priya->fresh()->last_reminded_at)->not->toBeNull();

    Notification::assertSentTo($this->priyaContact, GuestInvitation::class, function (GuestInvitation $n) {
        return $n->kind === DeliveryKind::Reminder
            && $n->toMail($this->priyaContact)->subject === 'Reminder: please reply to Summer Garden Party';
    });
});

test('drafts cannot send, and queued sends are dropped if the event is cancelled', function () {
    $this->event->update(['state' => EventState::Draft]);

    expect(fn () => app(SendInvitation::class)->handle($this->priya->fresh()))->toThrow(InvalidArgumentException::class);

    $this->event->update(['state' => EventState::Cancelled]);
    $notification = new GuestInvitation($this->priya->fresh(), DeliveryKind::Invitation);

    expect($notification->shouldSend($this->priyaContact, 'mail'))->toBeFalse();
});

test('reminders go out automatically once, close to the reply-by date', function () {
    Notification::fake();
    $this->event->update(['rsvp_deadline' => now()->addDays(2)]);
    $this->priya->forceFill(['sent_at' => now()->subDays(5)])->save();
    $this->chens->forceFill(['sent_at' => now()->subHours(3)])->save(); // too recent

    $this->artisan('rsvp:send-reminders')->expectsOutput('Reminded 1 household.')->assertSuccessful();
    $this->artisan('rsvp:send-reminders')->expectsOutput('Reminded 0 households.');

    Notification::assertSentToTimes($this->priyaContact, GuestInvitation::class, 1);
});

test('no automatic reminder while the reply-by date is still far off', function () {
    Notification::fake();
    $this->event->update(['rsvp_deadline' => now()->addDays(10)]);
    $this->priya->forceFill(['sent_at' => now()->subDays(5)])->save();

    $this->artisan('rsvp:send-reminders')->expectsOutput('Reminded 0 households.');

    Notification::assertNothingSent();
});

test('the host is emailed when a household replies, but not for their own changes', function () {
    Notification::fake();
    $guest = $this->priya->guests->first();

    app(RecordRsvp::class)->handle($this->priya, ['guests' => [$guest->id => ['status' => 'declined']], 'message' => 'Sorry!']);

    Notification::assertSentTo($this->host, HouseholdReplied::class, function (HouseholdReplied $n) {
        $mail = $n->toMail($this->host);

        return $mail->subject === 'Priya Patel replied to Summer Garden Party'
            && in_array("- Priya Patel — **Can't go**", $mail->introLines, true)
            && in_array('*“Sorry\\!”*', $mail->introLines, true)
            && $mail->actionUrl === route('events.show', $this->event);
    });

    Notification::fake();
    app(RecordRsvp::class)->handle($this->priya->fresh(), ['guests' => [$guest->id => ['status' => 'attending']]], RsvpActor::Host);
    Notification::assertNothingSent();
});

test('the host previews and sends from the event page', function () {
    Notification::fake();
    $this->actingAs($this->host);

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->assertSee('Send invitations')
        // Smiths (Jane), Garcias (Maria), Chens (Wei), Priya: four emails; no texts without Twilio.
        ->assertSet('sendPreview.invite', ['invitations' => 4, 'emails' => 4, 'texts' => 0, 'unreachable' => 0])
        ->assertSee('Text messages are off')
        ->call('sendAll', 'invitation')
        ->assertSet('sendPreview.invite.invitations', 0)
        ->assertSee('sent ');

    expect(Invitation::whereNull('sent_at')->count())->toBe(0);
    Notification::assertCount(4);
});

test('households with nobody to contact are flagged', function () {
    $this->actingAs($this->host);
    Contact::query()->update(['email' => null, 'phone' => null]);

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->assertSee('no email or phone')
        ->assertSet('sendPreview.invite.unreachable', 4)
        ->call('sendOne', $this->priya->id, 'invitation')
        ->assertDispatched('toast-show', fn ($name, $params) => str_contains($params['slots']['text'] ?? '', 'has no email or phone number'));

    expect($this->priya->fresh()->sent_at)->toBeNull();
});

test('the Twilio webhook needs a valid signature and records STOP and START', function () {
    enableTwilio();
    $url = route('webhooks.twilio');
    $post = fn (array $params, ?string $signature = null) => $this->post($url, $params, ['X-Twilio-Signature' => $signature ?? twilioSignature($url, $params)]);

    $post(['From' => '+12025550143', 'Body' => 'STOP'], 'forged')->assertForbidden();
    expect($this->priyaContact->fresh()->sms_opted_out_at)->toBeNull();

    $post(['From' => '+12025550143', 'Body' => 'stop', 'OptOutType' => 'STOP'])->assertOk()->assertHeader('Content-Type', 'text/xml; charset=utf-8');
    expect($this->priyaContact->fresh()->sms_opted_out_at)->not->toBeNull();

    $post(['From' => '(202) 555-0143', 'Body' => 'START'])->assertOk();
    expect($this->priyaContact->fresh()->sms_opted_out_at)->toBeNull();
});

function twilioSignature(string $url, array $params): string
{
    ksort($params);

    return base64_encode(hash_hmac('sha1', $url.collect($params)->map(fn ($v, $k) => $k.$v)->join(''), 'secret', true));
}

test('contact phone numbers are stored in international format and validated', function () {
    $this->actingAs($this->host);

    Livewire::test('pages::contacts.index')
        ->call('newContact')->set('name', 'Sam Lee')->set('phone', '555-1234')
        ->call('saveContact')->assertHasErrors('phone')
        ->set('phone', '(415) 555-2671')
        ->call('saveContact')->assertHasNoErrors();

    expect(Contact::firstWhere('name', 'Sam Lee')->phone)->toBe('+14155552671');
    expect(TwilioChannel::enabled())->toBeFalse();
});

test('guest-typed text cannot add links or formatting to the host email', function () {
    $html = (string) (new HouseholdReplied($this->priya, '[Claim your prize](https://evil.example) **now**'))
        ->toMail($this->host)->render();

    expect($html)->not->toContain('href="https://evil.example"')
        ->and($html)->not->toContain('<strong>now</strong>')
        ->and($html)->toContain('[Claim your prize](https://evil.example) **now**');
});
