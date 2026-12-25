<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Support\Collection;

/** What the three writers of the consent texts share (AD-36, plan-WP-08 decision 25): the lock, the languages, the purposes. */
final class ConsentTexts
{
    public const array LOCALES = ['bn', 'en'];

    /** Every purpose a text may name, in the order the pages show them (the CHECK of consent_documents). */
    public const array PURPOSES = ['terms', 'privacy', 'recording', 'ai_listening', 'improvement', 'offers', 'consult', 'sharing', 'consult_form'];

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
     * The row version of each language of one version of a text (plan-WP-08 decision 8): what the page shows and a save
     * sends back for its own language.
     *
     * @param  Collection<int, ConsentDocument>  $version  the rows of one version
     * @return array<string, string> by document id
     */
    public static function rowVersions(Collection $version): array
    {
        return $version->mapWithKeys(fn (ConsentDocument $row): array => [(string) $row->id => (string) ETag::of('consent_documents', (string) $row->id)])->all();
    }

    /**
     * The two languages together: another value as soon as either is saved. A publish sends it, because it puts out both.
     *
     * @param  array<string, string>  $rowVersions  of rowVersions()
     */
    public static function draftVersion(array $rowVersions): string
    {
        return ETag::ofSet('consent_texts', $rowVersions);
    }

    /**
     * Refuses the publish of a page that showed other words than the drafts hold now.
     *
     * @param  Collection<int, ConsentDocument>  $drafts  the locked rows of one version
     *
     * @throws StaleWrite
     */
    public static function assertFresh(Collection $drafts, ?string $sent): void
    {
        if (! ETag::matches($sent, self::draftVersion(self::rowVersions($drafts)))) {
            throw new StaleWrite;
        }
    }

    /**
     * Both languages are there with a title and a text of their own. A new pair starts with the same words in both, so
     * the same title or the same text (spaces and line breaks apart) means that one language was never written.
     *
     * @param  Collection<int, ConsentDocument>  $version  the rows of one version
     */
    public static function complete(Collection $version): bool
    {
        $written = $version->filter(fn (ConsentDocument $row): bool => trim((string) $row->title) !== '' && trim((string) $row->body) !== '')
            ->pluck('locale')->all();

        return array_diff(self::LOCALES, $written) === [] && self::differ($version, 'title') && self::differ($version, 'body');
    }

    /** @param  Collection<int, ConsentDocument>  $version */
    private static function differ(Collection $version, string $field): bool
    {
        $words = $version->map(fn (ConsentDocument $row): string => trim((string) preg_replace('/\s+/u', ' ', (string) $row->getAttribute($field))));

        return $words->unique()->count() === $version->count();
    }
}
