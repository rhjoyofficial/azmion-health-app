<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\CurrentConsent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Is a person's sign-up consent current (FR-ACC-08, plan-WP-07 decision 33)? The two sign-up documents
 * (`signup_required`, `signup_optional`) in their latest published version, compared with the person's latest
 * whole-document record in `consent_current`. Only a newer REQUIRED version makes the consent due; the optional
 * one is offered again on the same page but never blocks.
 */
final class ConsentStatus
{
    public const array SIGN_UP_KEYS = ['signup_required', 'signup_optional'];

    /**
     * The latest published version of each sign-up document in this language (the other language when this one has
     * none), keyed by document key.
     *
     * @return Collection<string, ConsentDocument>
     */
    public function current(string $locale): Collection
    {
        /** @var Collection<int, ConsentDocument> $rows */
        $rows = ConsentDocument::query()->whereIn('key', self::SIGN_UP_KEYS)->where('audience', 'patient')
            ->where('status', 'published')->orderByDesc('version')->get();

        /** @var Collection<string, ConsentDocument> $current */
        $current = $rows->groupBy('key')->map(function (Collection $docs) use ($locale): ConsentDocument {
            $top = (int) $docs->max('version');
            $latest = $docs->where('version', $top);

            return $latest->firstWhere('locale', $locale) ?? $latest->firstOrFail();
        });

        return $current;
    }

    /**
     * No sign-up text is published or retired from here to the end of this transaction (review of group C, M3): a shared
     * lock on every version of them, so what is read next stays true until the commit. Call it after the person lock.
     * The publisher (ConsentTexts::lock) takes the same rows for itself, in the same order, and waits for no person or
     * account, so the two never wait for each other in a ring; people who answer at one moment do not wait at all.
     */
    public function hold(): void
    {
        DB::table('consent_documents')->whereIn('key', self::SIGN_UP_KEYS)->orderBy('id')->sharedLock()->pluck('id');
    }

    /**
     * The published sign-up texts in exactly this language, keyed by document key, the required one first: what a page
     * showed when it sends this language back (`shownLocale`). A language without a published text gives nothing; it
     * never falls back to the other one, whose words the person did not read.
     *
     * @return Collection<string, ConsentDocument>
     */
    public function shown(string $locale): Collection
    {
        /** @var Collection<int, ConsentDocument> $rows */
        $rows = ConsentDocument::query()->whereIn('key', self::SIGN_UP_KEYS)->where('audience', 'patient')
            ->where('status', 'published')->where('locale', $locale)->orderBy('id')->get();

        /** @var Collection<string, ConsentDocument> $shown */
        $shown = $rows->sortByDesc(fn (ConsentDocument $doc): bool => $doc->is_required)->keyBy('key');

        return $shown;
    }

    /** The account's own person row (sign-up made it); null for an account without one (staff). */
    public function personId(User $user): ?string
    {
        $id = DB::table('persons')->where('user_id', $user->id)->whereNull('deleted_at')->orderBy('created_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Of these people, the ones whose required sign-up consent is not current, in the order given. One query for all.
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    public function dueAmong(array $personIds): array
    {
        $required = $this->current('bn')->filter(fn (ConsentDocument $doc): bool => $doc->is_required);
        if ($personIds === [] || $required->isEmpty()) {
            return $personIds;
        }
        $accepted = [];
        foreach (DB::table('consent_current')->whereIn('person_id', $personIds)->whereNull('purpose')->whereIn('key', $required->keys()->all())
            ->get(['person_id', 'key', 'version', 'action']) as $row) {
            $doc = $required->get((string) $row->key);
            if ($doc !== null && (int) $row->version >= $doc->version && $row->action === 'given') {
                $accepted[(string) $row->person_id][(string) $row->key] = true;
            }
        }

        return array_values(array_filter($personIds, fn (string $id): bool => count($accepted[$id] ?? []) < $required->count()));
    }

    /** @param  Collection<string, ConsentDocument>  $published */
    public static function hasRequired(Collection $published): bool
    {
        return $published->contains(fn (ConsentDocument $doc): bool => $doc->is_required);
    }

    /**
     * No required text is published: fail closed, the required consent reads as due, also while the optional one stands.
     *
     * @return Collection<string, ConsentDocument>
     */
    private function nothingPublished(): Collection
    {
        return collect(['signup_required' => new ConsentDocument(['key' => 'signup_required', 'is_required' => true])]);
    }

    /**
     * The person's latest answer on a text: 'given', 'withdrawn', or null when there is none. Without $purpose the answer
     * on the whole text; with it the answer on that purpose alone.
     */
    public function stateOf(string $personId, string $key, ?string $purpose = null): ?string
    {
        $action = DB::table('consent_current')->where('person_id', $personId)->where('key', $key)
            ->when($purpose === null, fn ($query) => $query->whereNull('purpose'), fn ($query) => $query->where('purpose', $purpose))->value('action');

        return is_string($action) ? $action : null;
    }

    /**
     * May this purpose be used for the person now (plan-WP-08 decision 24)? Yes when the latest whole-text answer on a
     * sign-up text that names the purpose is `given`, and the purpose itself is not withdrawn alone (that choice stays
     * until it is given back, also through a re-consent). Read from the rows at every call: a withdrawal counts at once.
     */
    public function allows(string $personId, string $purpose): bool
    {
        $rows = DB::table('consent_current')->where('person_id', $personId)->whereIn('key', self::SIGN_UP_KEYS)->where('audience', 'patient')
            ->where(fn ($query) => $query->whereNull('purpose')->orWhere('purpose', $purpose))
            ->whereRaw('? = ANY (purposes)', [$purpose])->get(['key', 'purpose', 'action']);
        if ($rows->isEmpty() || $rows->contains(fn (object $row): bool => $row->action !== 'given')) {
            return false;
        }

        return $rows->contains(fn (object $row): bool => $row->purpose === null);
    }

    /** The account's own required consent is current (the thin call of decision 50 on the own person). */
    public function isCurrent(User $user): bool
    {
        return $this->due($user, $user->locale)->filter(fn (ConsentDocument $doc): bool => $doc->is_required)->isEmpty();
    }

    /**
     * The sign-up documents the account's own person has not accepted in their latest version (required ones first).
     *
     * @return Collection<string, ConsentDocument>
     */
    public function due(User $user, string $locale): Collection
    {
        $personId = $this->personId($user);
        if ($personId === null) {
            // Fail closed: an account with no profile cannot show its consent as current.
            $current = $this->current($locale);

            return self::hasRequired($current) ? $current : $this->nothingPublished();
        }

        return $this->dueFor($personId, $locale);
    }

    /**
     * Is this person's required sign-up consent current (plan-WP-08 decision 50)? The rule WP-12 and WP-16 read for the
     * person a booking, a queue entry or a consult is for; a dependant's answer comes from the rows a family manager
     * gave. A person with no row, or who does not exist, is not current.
     */
    public function isCurrentFor(string $personId): bool
    {
        return $this->currentConsentOf($personId) !== null;
    }

    /** The question of isCurrentFor(), with an answer that can be handed on in the same transaction; null is no. */
    public function currentConsentOf(string $personId): ?CurrentConsent
    {
        $published = $this->current('bn');
        $required = fn (ConsentDocument $doc): bool => $doc->is_required;
        if ($this->dueOf($personId, $published)->contains($required)) {
            return null;
        }

        return CurrentConsent::found($personId, $published->filter($required)->map(fn (ConsentDocument $doc): int => $doc->version)->all());
    }

    /**
     * The sign-up documents this person has not accepted in their latest version (required ones first): no row, an
     * older version, or the required tick withdrawn. Patient texts only (decision 25): a text for doctors is never due.
     *
     * @return Collection<string, ConsentDocument>
     */
    public function dueFor(string $personId, string $locale): Collection
    {
        return $this->dueOf($personId, $this->current($locale));
    }

    /**
     * @param  Collection<string, ConsentDocument>  $current  of current()
     * @return Collection<string, ConsentDocument>
     */
    private function dueOf(string $personId, Collection $current): Collection
    {
        if (! self::hasRequired($current)) {
            return $this->nothingPublished();
        }

        $accepted = DB::table('consent_current')->where('person_id', $personId)->whereNull('purpose')
            ->whereIn('key', self::SIGN_UP_KEYS)->get(['key', 'version', 'action'])->keyBy('key');

        return $current->filter(function (ConsentDocument $doc, string $key) use ($accepted): bool {
            $row = $accepted->get($key);
            if ($row === null) {
                return true;
            }

            return (int) $row->version < $doc->version || ($doc->is_required && $row->action !== 'given');
        })->sortByDesc(fn (ConsentDocument $doc): bool => $doc->is_required);
    }
}
