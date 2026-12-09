<?php

namespace App\Actions\Rsvp;

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Imports a CSV with a header row. Recognised columns (case-insensitive):
 * name (required), email, phone, household. Rows sharing a household name are grouped.
 * Contacts already in the address book with the same name and email are reused.
 */
class ImportContacts
{
    public const MAX_ROWS = 1000;

    /**
     * @return array{contacts: int, households: int, skipped: int, bad_phones: int}
     */
    public function handle(User $user, string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'That file could not be read.']);
        }

        $header = fgetcsv($handle, escape: '\\');
        $columns = array_map(fn ($h) => mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header ?: []);
        $nameAt = array_search('name', $columns, true);

        if ($nameAt === false) {
            fclose($handle);

            throw ValidationException::withMessages(['file' => 'The first row must include a "name" column.']);
        }

        $col = fn (array $row, string $key): string => ($i = array_search($key, $columns, true)) !== false ? trim((string) ($row[$i] ?? '')) : '';

        $rows = [];

        while (($row = fgetcsv($handle, escape: '\\')) !== false && count($rows) < self::MAX_ROWS) {
            $rows[] = $row;
        }

        fclose($handle);

        return DB::transaction(function () use ($user, $rows, $col, $nameAt): array {
            $stats = ['contacts' => 0, 'households' => 0, 'skipped' => 0, 'bad_phones' => 0];
            $households = [];

            foreach ($rows as $row) {
                $name = mb_substr(trim((string) ($row[$nameAt] ?? '')), 0, 255);

                if ($name === '') {
                    $stats['skipped']++;

                    continue;
                }

                $email = mb_substr($col($row, 'email'), 0, 255) ?: null;
                $contact = $user->contacts()->where('name', $name)->where('email', $email)->first();

                if ($contact === null) {
                    $phone = PhoneNumber::normalize($col($row, 'phone'));
                    $stats['bad_phones'] += $phone === null && $col($row, 'phone') !== '' ? 1 : 0;
                    $contact = $user->contacts()->create(['name' => $name, 'email' => $email, 'phone' => $phone]);
                    $stats['contacts']++;
                }

                $householdName = mb_substr($col($row, 'household'), 0, 255);

                if ($householdName !== '') {
                    if (! isset($households[$householdName])) {
                        $households[$householdName] = $user->households()->firstOrCreate(['name' => $householdName]);
                        $stats['households'] += $households[$householdName]->wasRecentlyCreated ? 1 : 0;
                    }

                    // A contact is in one household; a later row moves them.
                    $contact->forceFill(['household_id' => $households[$householdName]->id])->save();
                }
            }

            return $stats;
        });
    }
}
