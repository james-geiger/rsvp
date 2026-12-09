<?php

namespace App\Actions\Events;

use App\Actions\Rsvp\CreateInvitation;
use App\Enums\EventState;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Invitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Copies an event as a new draft: details, cover, reply options and questions. Optionally
 * invites the same people again, with fresh links and no replies.
 */
class DuplicateEvent
{
    public function __construct(private CreateInvitation $invite) {}

    public function handle(Event $event, bool $withGuests = false): Event
    {
        return DB::transaction(function () use ($event, $withGuests): Event {
            $copy = $event->replicate(['ulid', 'public_token']);
            $copy->title = Str::limit($event->title, 240, '').' (copy)';
            $copy->state = EventState::Draft;
            $copy->theme = $event->theme ?? (string) $event->id; // keep the same placeholder cover
            $copy->cover_image_path = $this->copyCover($event->cover_image_path);
            $copy->save();

            foreach ($event->questions as $question) {
                $copy->questions()->save($question->replicate(['event_id']));
            }

            if ($withGuests) {
                $event->invitations()
                    ->where('self_registered', false)
                    ->with(['guests' => fn ($q) => $q->where('is_extra', false)->with('contact'), 'household'])
                    ->orderBy('id')
                    ->each(function (Invitation $invitation) use ($copy): void {
                        $guests = $invitation->guests
                            ->map(fn (Guest $g) => $g->contact ?? (string) $g->name)
                            ->filter(fn ($g) => $g !== '')
                            ->values()
                            ->all();

                        if ($guests !== []) {
                            $this->invite->handle($copy, $invitation->name, $guests, $invitation->extra_guests_allowed, $invitation->household);
                        }
                    });
            }

            return $copy;
        });
    }

    private function copyCover(?string $path): ?string
    {
        $disk = Storage::disk('public');

        if ($path === null || ! $disk->exists($path)) {
            return null;
        }

        $new = 'covers/'.Str::random(40).'.'.pathinfo($path, PATHINFO_EXTENSION);
        $disk->copy($path, $new);

        return $new;
    }
}
