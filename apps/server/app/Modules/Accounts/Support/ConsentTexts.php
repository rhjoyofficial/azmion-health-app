<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Support\Collection;

/** What the three writers of the consent texts share (AD-36, plan-WP-08 decision 25): the lock, the languages, the purposes. */
final class ConsentTexts
{
    public const array LOCALES = ['bn', 'en'];

    /** Every purpose a text may name, in the order the pages show them (the CHECK of consent_documents). */
    public const array PURPOSES = ['terms', 'privacy', 'recording', 'ai_listening', 'improvement', 'offers', 'consult', 'sharing'];

    /**
     * Every version of the key in both languages, newest first, locked until this transaction ends: one admin at a time
     * writes the texts of a key.
     *
     * @return Collection<int, ConsentDocument>
     */
    public function lock(string $key): Collection
    {
        // Locked in one fixed order, then sorted.
        return ConsentDocument::query()->where('key', $key)->orderBy('id')->lockForUpdate()->get()
            ->sortBy([['version', 'desc'], ['locale', 'asc']])->values()->toBase();
    }

    /**
     * @param  array<array-key, mixed>  $earlier  the purposes of the version before it
     * @param  list<string>  $purposes
     *
     * @throws AccountsProblem consent_purpose_dropped (422)
     */
    public function assertKept(array $earlier, array $purposes): void
    {
        if (array_diff($earlier, $purposes) !== []) {
            throw new AccountsProblem('consent_purpose_dropped', 422, 'purposes');
        }
    }

    /**
     * @param  array<array-key, mixed>  $purposes
     * @return list<string>
     */
    public function ordered(array $purposes): array
    {
        return array_values(array_intersect(self::PURPOSES, $purposes));
    }

    /**
     * Both languages are there with a title and a text.
     *
     * @param  Collection<int, ConsentDocument>  $version  the rows of one version
     */
    public static function complete(Collection $version): bool
    {
        $written = $version->filter(fn (ConsentDocument $row): bool => trim((string) $row->title) !== '' && trim((string) $row->body) !== '')
            ->pluck('locale')->all();

        return array_diff(self::LOCALES, $written) === [];
    }
}
