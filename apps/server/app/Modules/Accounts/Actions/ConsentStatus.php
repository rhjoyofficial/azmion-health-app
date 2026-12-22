<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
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

    /** The account's own person row (sign-up made it); null for an account without one (staff). */
    public function personId(User $user): ?string
    {
        $id = DB::table('persons')->where('user_id', $user->id)->whereNull('deleted_at')->orderBy('created_at')->value('id');

        return is_string($id) ? $id : null;
    }

    public function isCurrent(User $user): bool
    {
        return $this->due($user, $user->locale)->filter(fn (ConsentDocument $doc): bool => $doc->is_required)->isEmpty();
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

    /**
     * The sign-up documents the person has not accepted in their latest version (required ones first).
     *
     * @return Collection<string, ConsentDocument>
     */
    public function due(User $user, string $locale): Collection
    {
        $current = $this->current($locale);
        $personId = $this->personId($user);
        if ($personId === null || $current->isEmpty()) {
            // Fail closed: an account with no profile, or no published text, cannot show its consent as current.
            return $current->isEmpty() ? collect(['signup_required' => new ConsentDocument(['key' => 'signup_required', 'is_required' => true])]) : $current;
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
