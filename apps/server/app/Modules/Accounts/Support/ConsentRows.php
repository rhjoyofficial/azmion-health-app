<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which text families, invitations and caregiver links ask about (plan-WP-08 decisions 13, 14, 21, 22, 26, 27), and whether
 * what a form sends fits it. It reads only: every row is written by `Actions\Consent\RecordConsent` (decision 23), on the
 * text held() gives.
 */
final class ConsentRows
{
    /**
     * The latest published patient text of each key, in the page's language (the other one when this has none), in the
     * order of $keys: what a page shows.
     *
     * @return Collection<string, ConsentDocument>
     */
    public function current(string ...$keys): Collection
    {
        return $this->latest($keys, null);
    }

    /**
     * The same texts to write a consent on, inside the caller's transaction and after its person lock. Nobody publishes or
     * retires one of them until the commit: the shared lock of ConsentStatus::hold(), on the same rows in the same order.
     *
     * @param  string|null  $shown  the language the page showed (`shownLocale`): exactly this text, never the other language,
     *                              whose words the person did not read; null when no text was shown (the end of a link)
     * @return Collection<string, ConsentDocument>
     */
    public function held(?string $shown, string ...$keys): Collection
    {
        DB::table('consent_documents')->whereIn('key', $keys)->orderBy('id')->sharedLock()->pluck('id');

        return $this->latest($keys, $shown);
    }

    /**
     * @param  array<array-key, string>  $keys
     * @return Collection<string, ConsentDocument>
     */
    private function latest(array $keys, ?string $shown): Collection
    {
        $rows = ConsentDocument::query()->whereIn('key', $keys)->where('audience', 'patient')->where('status', 'published')
            ->orderByDesc('version')->get()->toBase();
        $current = collect();
        foreach ($keys as $key) {
            $ofKey = $rows->where('key', $key);
            $latest = $ofKey->where('version', $ofKey->max('version'));
            $doc = $shown === null ? $latest->firstWhere('locale', app()->getLocale()) ?? $latest->first() : $latest->firstWhere('locale', $shown);
            // No published text: nothing can be agreed to, so the caller's save must fail, not pass without a row.
            $current->put($key, $doc ?? throw new AccountsProblem('consent_text_changed', 409, 'versions'));
        }

        return $current;
    }

    /** Whether the last row of this person on the text says `given` (any version of it). */
    public function isGiven(string $personId, string $key): bool
    {
        return DB::table('consent_current')->where('person_id', $personId)->where('key', $key)->whereNull('purpose')->value('action') === 'given';
    }

    /**
     * Every required document ticked, and every one in the version the page showed.
     *
     * @param  Collection<string, ConsentDocument>  $documents
     * @param  array<array-key, mixed>  $ticks  document key => true when ticked
     * @param  array<array-key, mixed>  $versions  document key => the version shown
     *
     * @throws AccountsProblem consent_tick_required (422), consent_text_changed (409)
     */
    public function assertTicked(Collection $documents, array $ticks, array $versions): void
    {
        foreach ($documents as $key => $doc) {
            if ($doc->is_required && ($ticks[$key] ?? null) !== true) {
                throw new AccountsProblem('consent_tick_required', 422, 'ticks');
            }
            self::assertVersion($doc, $versions);
        }
    }

    /** @param  array<array-key, mixed>  $versions */
    public static function assertVersion(ConsentDocument $doc, array $versions): void
    {
        $shown = $versions[(string) $doc->key] ?? null;
        if (! is_numeric($shown) || (int) $shown !== $doc->version) {
            throw new AccountsProblem('consent_text_changed', 409, 'versions');
        }
    }
}
