<?php

namespace App\Actions\Rsvp;

use App\Enums\GuestStatus;
use App\Enums\QuestionType;
use App\Enums\RsvpActor;
use App\Models\EventQuestion;
use App\Models\Guest;
use App\Models\Invitation;
use App\Notifications\HouseholdReplied;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies a household's RSVP (from the guest page, or a host override) in one transaction.
 *
 * Input shape:
 *   guests:        [guest_id => ['status' => string, 'answers' => [question_id => mixed], 'name' => ?string, 'remove' => bool]]
 *   extra_guests:  [['name' => ?string, 'status' => string, 'answers' => [question_id => mixed]]]
 *   message:       ?string
 *
 * 'name' and 'remove' are honoured only for extra guests. Extra guests must be named.
 */
class RecordRsvp
{
    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param  array{guests?: array<int|string, array<string, mixed>>, extra_guests?: array<int, array<string, mixed>>, message?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function handle(Invitation $invitation, array $input, RsvpActor $actor = RsvpActor::Guest): Invitation
    {
        $this->errors = [];
        $invitation->loadMissing(['event.questions', 'guests']);
        $event = $invitation->event;
        $questions = $event->questions->keyBy('id');

        if ($actor === RsvpActor::Guest && ! $event->isAcceptingResponses()) {
            throw ValidationException::withMessages(['event' => 'This event is no longer accepting responses.']);
        }

        $guestsById = $invitation->guests->keyBy('id');
        $updates = [];
        $removals = [];

        foreach ($input['guests'] ?? [] as $guestId => $row) {
            $guest = $guestsById->get((int) $guestId);

            if (! $guest instanceof Guest) {
                $this->errors["guests.$guestId"] = 'That guest is not on this invitation.';

                continue;
            }

            if (! empty($row['remove'])) {
                $guest->is_extra
                    ? $removals[] = $guest
                    : $this->errors["guests.$guestId.remove"] = 'Only added guests can be removed.';

                continue;
            }

            $status = $this->status($row['status'] ?? null, "guests.$guestId.status", $actor, $invitation);
            $answers = $this->answers($row['answers'] ?? [], "guests.$guestId.answers", $status, $questions, $actor);
            $name = $guest->is_extra && array_key_exists('name', $row)
                ? $this->requiredName($row['name'], "guests.$guestId.name")
                : $guest->name;
            $updates[] = [$guest, $status, $answers, $name];
        }

        $additions = [];

        foreach ($input['extra_guests'] ?? [] as $i => $row) {
            $status = $this->status($row['status'] ?? null, "extra_guests.$i.status", $actor, $invitation);
            $answers = $this->answers($row['answers'] ?? [], "extra_guests.$i.answers", $status, $questions, $actor);
            $additions[] = [$this->requiredName($row['name'] ?? null, "extra_guests.$i.name"), $status, $answers];
        }

        $extrasAfter = $invitation->guests->where('is_extra', true)->count() - count($removals) + count($additions);

        $cap = $invitation->extraGuestCap();

        if ($extrasAfter > $cap) {
            $this->errors['extra_guests'] = $cap === 0
                ? 'This invitation does not include additional guests.'
                : "This invitation includes up to {$cap} additional ".str('guest')->plural($cap).'.';
        }

        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        $message = trim((string) ($input['message'] ?? ''));

        DB::transaction(function () use ($invitation, $actor, $updates, $removals, $additions, $message): void {
            foreach ($updates as [$guest, $status, $answers, $name]) {
                $this->apply($invitation, $guest, $status, $answers, $actor, $name);
            }

            foreach ($removals as $guest) {
                $invitation->activities()->create([
                    'guest_id' => null,
                    'actor' => $actor,
                    'from_status' => $guest->status,
                    'to_status' => null,
                    'message' => 'Removed '.$guest->displayName(),
                ]);
                $guest->delete();
            }

            foreach ($additions as [$name, $status, $answers]) {
                $guest = $invitation->guests()->create(['name' => $name, 'is_extra' => true]);
                $guest->setRelation('invitation', $invitation);
                $this->apply($invitation, $guest, $status, $answers, $actor, $name);
            }

            if ($message !== '') {
                $invitation->activities()->create(['actor' => $actor, 'message' => $message]);
            }
        });

        if ($actor === RsvpActor::Guest) {
            $invitation->event->host->notify(new HouseholdReplied($invitation, $message !== '' ? $message : null));
        }

        return $invitation->unsetRelation('guests')->load('guests.answers');
    }

    /**
     * @param  array<int, string|null>  $answers
     */
    private function apply(Invitation $invitation, Guest $guest, GuestStatus $status, array $answers, RsvpActor $actor, ?string $name): void
    {
        $from = $guest->status;
        $guest->name = $name;

        if ($from !== $status) {
            $guest->status = $status;
            $guest->responded_at = $status === GuestStatus::Pending ? null : now();

            $invitation->activities()->create([
                'guest_id' => $guest->id,
                'actor' => $actor,
                'from_status' => $from,
                'to_status' => $status,
            ]);
        }

        $guest->save();

        foreach ($answers as $questionId => $value) {
            $guest->answers()->updateOrCreate(['event_question_id' => $questionId], ['value' => $value]);
        }
    }

    private function status(mixed $value, string $key, RsvpActor $actor, Invitation $invitation): GuestStatus
    {
        $status = is_string($value) ? GuestStatus::tryFrom($value) : null;

        $allowed = $status !== null && (
            $invitation->event->offers($status)
            || ($actor === RsvpActor::Host && $status === GuestStatus::Pending)
        );

        if (! $allowed) {
            $this->errors[$key] = 'Choose one of the available responses.';

            return GuestStatus::Pending;
        }

        return $status;
    }

    /**
     * Validate answers against the event's questions. Required questions apply only when a guest
     * marks themself as attending; a host recording a reply on someone's behalf may not know the answers.
     *
     * @param  Collection<int, EventQuestion>  $questions
     * @return array<int, string|null>
     */
    private function answers(mixed $given, string $key, GuestStatus $status, Collection $questions, RsvpActor $actor): array
    {
        $enforceRequired = $status === GuestStatus::Attending && $actor === RsvpActor::Guest;
        $given = is_array($given) ? $given : [];
        $clean = [];

        foreach (array_keys($given) as $questionId) {
            if (! $questions->has((int) $questionId)) {
                $this->errors["$key.$questionId"] = 'Unknown question.';
            }
        }

        foreach ($questions as $question) {
            if (! array_key_exists($question->id, $given)) {
                if ($question->required && $enforceRequired) {
                    $this->errors["$key.{$question->id}"] = "{$question->label} is required.";
                }

                continue;
            }

            $value = $given[$question->id];

            $value = match ($question->type) {
                QuestionType::Checkbox => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
                default => is_scalar($value) ? trim((string) $value) : '',
            };

            if ($question->type === QuestionType::Select && $value !== '' && ! in_array($value, $question->options ?? [], true)) {
                $this->errors["$key.{$question->id}"] = "Choose an option for {$question->label}.";

                continue;
            }

            if ($question->required && $enforceRequired && in_array($value, ['', '0'], true)) {
                $this->errors["$key.{$question->id}"] = "{$question->label} is required.";

                continue;
            }

            if (mb_strlen($value) > 2000) {
                $this->errors["$key.{$question->id}"] = 'That answer is too long.';

                continue;
            }

            $clean[$question->id] = $value === '' ? null : $value;
        }

        return $clean;
    }

    /**
     * Every guest is named, extras included: the host needs to know who is coming.
     */
    private function requiredName(mixed $name, string $key): ?string
    {
        $name = is_string($name) ? trim($name) : '';

        if ($name === '') {
            $this->errors[$key] = 'Enter this guest\'s name.';

            return null;
        }

        return mb_substr($name, 0, 255);
    }
}
