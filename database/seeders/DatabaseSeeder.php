<?php

namespace Database\Seeders;

use App\Actions\Rsvp\CreateInvitation;
use App\Actions\Rsvp\RecordRsvp;
use App\Enums\GuestStatus;
use App\Enums\QuestionType;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed a demo host with one event and a mix of household responses.
     */
    public function run(CreateInvitation $invite, RecordRsvp $rsvp): void
    {
        $host = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $event = Event::factory()->for($host, 'host')->create([
            'title' => 'Summer Garden Party',
            'default_extra_guests' => 1,
        ]);

        $event->questions()->createMany([
            ['position' => 0, 'label' => 'Dietary needs', 'type' => QuestionType::Text],
            ['position' => 1, 'label' => 'Meal choice', 'type' => QuestionType::Select, 'options' => ['Chicken', 'Fish', 'Vegetarian'], 'required' => true],
        ]);
        [$dietary, $meal] = $event->questions()->get()->all();

        $households = [
            'The Smiths' => ['Jane Smith', 'John Smith', 'Ava Smith'],
            'The Garcias' => ['Maria Garcia', 'Luis Garcia'],
            'The Chens' => ['Wei Chen', 'Lin Chen'],
            'Priya Patel' => ['Priya Patel'],
        ];

        $invitations = [];

        foreach ($households as $name => $members) {
            $household = $host->households()->create(['name' => $name]);

            foreach ($members as $member) {
                $household->contacts()->save($host->contacts()->make([
                    'name' => $member,
                    // Adults get an email; Priya also has a mobile for trying text invitations.
                    'email' => in_array($member, ['Jane Smith', 'Maria Garcia', 'Wei Chen', 'Priya Patel'], true)
                        ? str($member)->lower()->replace(' ', '.').'@example.com'
                        : null,
                    'phone' => $member === 'Priya Patel' ? '+12025550143' : null,
                ]));
            }

            $invitations[$name] = $invite->forHousehold($event, $household);
        }

        // The Smiths: complete with mixed answers — two going, one can't make it, one plus-one.
        // Guests are created in alphabetical order by contact name.
        [$ava, $jane, $john] = $invitations['The Smiths']->guests->all();
        $rsvp->handle($invitations['The Smiths'], [
            'guests' => [
                $jane->id => ['status' => 'attending', 'answers' => [$meal->id => 'Fish']],
                $john->id => ['status' => 'attending', 'answers' => [$meal->id => 'Chicken', $dietary->id => 'No nuts']],
                $ava->id => ['status' => 'declined'],
            ],
            'extra_guests' => [['name' => 'Sam Lee', 'status' => 'attending', 'answers' => [$meal->id => 'Vegetarian']]],
            'message' => "Ava has a recital that night, but the rest of us can't wait!",
        ]);

        // The Garcias: complete — declined.
        $rsvp->handle($invitations['The Garcias'], [
            'guests' => $invitations['The Garcias']->guests
                ->mapWithKeys(fn ($guest) => [$guest->id => ['status' => GuestStatus::Declined->value]])
                ->all(),
        ]);

        // The Chens: partial — Wei answered "maybe", Lin hasn't responded.
        $wei = $invitations['The Chens']->guests->firstWhere('name', 'Wei Chen');
        $rsvp->handle($invitations['The Chens'], ['guests' => [$wei->id => ['status' => 'maybe']]]);

        // Priya: not responded yet.
    }
}
