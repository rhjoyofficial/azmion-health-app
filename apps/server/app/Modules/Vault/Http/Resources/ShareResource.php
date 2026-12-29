<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Resources;

use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Vault\Contracts\ShareableDoctor;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\SharedPapers;
use Carbon\CarbonImmutable;

/**
 * Shares with doctors for the own side: the rows of "My shares" (types/vault-pages.d.ts) and `VaultShare` of the API. A title that
 * is missing from $titles is null: the paper is gone, its share is still listed.
 */
final class ShareResource
{
    /**
     * One card for a doctor and an end as the page prints it, to the minute: papers whose shares were made longer one after the
     * other end seconds apart. Its end is the last of them, so a later end chosen for one paper is later than every one.
     *
     * @param  list<DoctorShare>  $shares  the soonest end first
     * @param  array<string, string>  $titles
     * @return list<array<string, mixed>>
     */
    public static function liveRows(string $personId, array $shares, array $titles): array
    {
        $base = "/app/people/{$personId}/vault/shares";
        $rows = [];
        foreach ($shares as $share) {
            $key = $share->doctorId.$share->endsAt->format('|Y-m-d H:i');
            $rows[$key] ??= [
                'doctorName' => self::doctorName($share->doctorTitle, $share->doctorName),
                'doctorNumber' => $share->doctorNumber,
                'endsAt' => $share->endsAt->toIso8601String(),
                'papers' => [],
                'stopAllUrl' => "{$base}/doctors/{$share->doctorId}",
            ];
            $rows[$key]['endsAt'] = $share->endsAt->toIso8601String();
            $rows[$key]['papers'][] = [
                'title' => $titles[$share->itemId ?? ''] ?? null,
                'sharedByName' => $share->sharedByName,
                'startedAt' => $share->startedAt->toIso8601String(),
                'stopUrl' => "{$base}/{$share->id}",
                'extendUrl' => "{$base}/{$share->id}/extend",
            ];
        }

        return array_values($rows);
    }

    /**
     * One row for what one person shared with one doctor at once and what ended at once.
     *
     * @param  list<DoctorShare>  $shares  the newest end first
     * @param  array<string, string>  $titles
     * @return list<array<string, mixed>>
     */
    public static function endedRows(array $shares, array $titles): array
    {
        $rows = [];
        foreach ($shares as $share) {
            $endedAt = $share->endedAt ?? $share->endsAt;
            $key = $share->doctorId.$share->sharedByUserId.self::key($share->startedAt).self::key($endedAt);
            $rows[$key] ??= [
                'doctorName' => self::doctorName($share->doctorTitle, $share->doctorName),
                'doctorNumber' => $share->doctorNumber,
                'titles' => [],
                'sharedByName' => $share->sharedByName,
                'startedAt' => $share->startedAt->toIso8601String(),
                'endedAt' => $endedAt->toIso8601String(),
            ];
            $rows[$key]['titles'][] = $titles[$share->itemId ?? ''] ?? null;
        }

        return array_values($rows);
    }

    /**
     * @param  array<string, string>  $titles
     * @return array<string, string|null> `VaultShare`; `ended_at` is absent while the share lives
     */
    public static function forApi(DoctorShare $share, array $titles): array
    {
        return [
            'id' => $share->id,
            'doctor_name' => self::doctorName($share->doctorTitle, $share->doctorName),
            'doctor_number' => $share->doctorNumber,
            'item_title' => $titles[$share->itemId ?? ''] ?? null,
            'shared_by' => $share->sharedByName,
            'started_at' => $share->startedAt->toIso8601String(),
            'ends_at' => $share->endsAt->toIso8601String(),
            ...($share->endedAt === null ? [] : ['ended_at' => $share->endedAt->toIso8601String()]),
        ];
    }

    /** @return array{id: string, name: string|null, bmdcNumber: string, readsUrl: string} a doctor who can be chosen */
    public static function doctor(string $personId, ShareableDoctor $doctor): array
    {
        return [
            'id' => $doctor->id, 'name' => self::doctorName($doctor->title, $doctor->name), 'bmdcNumber' => $doctor->bmdcNumber,
            'readsUrl' => "/app/people/{$personId}/vault/shares/doctors/{$doctor->id}",
        ];
    }

    /** @return array{itemId: string|null, endsAt: string} a paper the chosen doctor can read already */
    public static function reads(DoctorShare $share): array
    {
        return ['itemId' => $share->itemId, 'endsAt' => $share->endsAt->toIso8601String()];
    }

    /**
     * What "My shares" says after a share: how many papers are new, and how many keep which later end. No title and no name, because it
     * waits in the session.
     *
     * @return array{given: int, kept: list<array{count: int, endsAt: string}>}
     */
    public static function justShared(SharedPapers $shared): array
    {
        $ends = [];
        foreach ($shared->kept() as $share) {
            $minute = $share->endsAt->format('Y-m-d H:i');
            $ends[$minute] = ['count' => ($ends[$minute]['count'] ?? 0) + 1, 'endsAt' => $share->endsAt->toIso8601String()];
        }

        return ['given' => count($shared->shares) - count($shared->kept()), 'kept' => array_values($ends)];
    }

    /** @return array{id: string, kind: string, title: string, occurredOn: string} a paper that can be chosen */
    public static function paper(VaultItem $item): array
    {
        return ['id' => $item->id, 'kind' => $item->kind, 'title' => (string) $item->title, 'occurredOn' => CarbonImmutable::parse((string) $item->occurred_on)->format('Y-m-d')];
    }

    private static function doctorName(?string $title, ?string $name): ?string
    {
        return $name === null ? null : trim("{$title} {$name}");
    }

    /** To the microsecond: the page shows less, but two ends are not one because they look alike. */
    private static function key(CarbonImmutable $at): string
    {
        return '|'.$at->format('U.u');
    }
}
