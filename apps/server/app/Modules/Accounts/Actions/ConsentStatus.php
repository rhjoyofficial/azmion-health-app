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
