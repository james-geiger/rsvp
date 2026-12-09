<?php

namespace App\Http\Controllers;

use App\Enums\QuestionType;
use App\Models\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportGuestListController extends Controller
{
    public function __invoke(Event $event): StreamedResponse
    {
        Gate::authorize('view', $event);

        $questions = $event->questions;
        $invitations = $event->invitations()->with('guests.answers')->orderBy('name')->get();
        $filename = Str::slug($event->title).'-guests.csv';

        return response()->streamDownload(function () use ($event, $questions, $invitations): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, [
                'Household', 'Guest', 'Extra guest', 'Reply', 'Replied at', ...$questions->pluck('label')->all(), 'Private link',
            ]);

            foreach ($invitations as $invitation) {
                foreach ($invitation->guests as $guest) {
                    $answers = $guest->answers->keyBy('event_question_id');

                    fputcsv($out, [
                        self::safe($invitation->name),
                        self::safe($guest->displayName()),
                        $guest->is_extra ? 'yes' : 'no',
                        self::safe($event->labelFor($guest->status)),
                        $guest->responded_at?->setTimezone($event->timezone)->format('Y-m-d H:i'),
                        ...$questions->map(function ($question) use ($answers): string {
                            $value = (string) $answers->get($question->id)?->value;

                            return $question->type === QuestionType::Checkbox && $value !== ''
                                ? ($value === '1' ? 'yes' : 'no')
                                : self::safe($value);
                        })->all(),
                        $invitation->url(),
                    ]);
                }
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Neutralise spreadsheet formula injection in guest-supplied text.
     */
    private static function safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
