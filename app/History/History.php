<?php

namespace App\History;

use Anvil\Core\Clock;
use App\Models\HistoryEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Writes and reads the activity history (plan decision K4): every add, edit,
 * delete, import and undo, with what changed from what. Entries are only
 * ever added. The person who did it is whoever is signed in (nobody, for the
 * command line).
 */
final class History
{
    /**
     * Add one entry.
     *
     * @param  array<string, mixed>|null  $before  what the subject was (only the changed fields, for an edit)
     * @param  array<string, mixed>|null  $after  what it became
     * @param  array{account_id?: int|null, import_id?: int|null, batch?: string|null, user_id?: int|null}  $context  user_id: who did it, where nobody is signed in yet or any more (a sign-in, a sign-out)
     */
    public static function record(string $action, string $subjectType, ?int $subjectId, ?array $before, ?array $after, array $context = []): HistoryEntry
    {
        return HistoryEntry::query()->create([
            'happened_at' => Clock::utc(),
            'user_id' => array_key_exists('user_id', $context) ? $context['user_id'] : auth()->id(),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'account_id' => $context['account_id'] ?? null,
            'import_id' => $context['import_id'] ?? null,
            'batch' => $context['batch'] ?? null,
            'old_values' => $before,
            'new_values' => $after,
        ]);
    }

    /** A new batch id, for changes made together. */
    public static function batch(): string
    {
        return (string) Str::uuid();
    }

    /**
     * One subject's entries, newest first.
     *
     * @return Collection<int, HistoryEntry>
     */
    public static function of(string $subjectType, int $subjectId): Collection
    {
        return HistoryEntry::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->orderByDesc('happened_at')
            ->orderByDesc('id')
            ->get();
    }

    /** How many entries share a batch: "with 11 other transactions at once". */
    public static function batchSize(string $batch): int
    {
        return HistoryEntry::query()->where('batch', $batch)->count();
    }
}
