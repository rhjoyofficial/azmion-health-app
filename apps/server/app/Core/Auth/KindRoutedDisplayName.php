<?php

declare(strict_types=1);

namespace App\Core\Auth;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Auth\Defaults\MaskedPhoneName;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one class behind both name contracts (shared base of WP-08 and WP-09; plan-WP-09 decision 49, review R9):
 * `AccountDisplayName` (the name a page shows for the signed-in account) and `Ui\Contracts\AuditActorLabels` (the
 * names in an audit trail). It sends each user to the `DisplayNamesForKind` resolver tagged for the user's
 * `account_kind`, and falls back when no resolver has a name: the masked phone on a page, the short id in a trail.
 *
 * Both contracts are bound to this class once, in CoreServiceProvider. A module adds a kind with the tag and
 * binds neither contract, so no provider can take another kind's names away by booting later.
 *
 * Cost: a page name asks the resolver of the account's kind once. A trail page asks one query for the account
 * kinds of its actors, then each resolver once (one query per kind, whatever the page size). With no resolver
 * registered a trail page costs no query at all.
 *
 * The tag is read at each call, so a resolver registered late (a later provider, a test) is seen. Two resolvers
 * for one kind is a mistake that `DisplayNamesTest` refuses for the app's own providers; here the one registered
 * last answers, so a test can put a fake over a module's resolver.
 */
final class KindRoutedDisplayName implements AccountDisplayName, AuditActorLabels
{
    public function __construct(private readonly Container $container) {}

    public function for(User $user): string
    {
        $resolver = $this->resolvers()[$user->account_kind] ?? null;
        $name = $resolver?->namesFor([$user->id])[$user->id] ?? null;

        return self::usable($name) ?? (new MaskedPhoneName)->for($user);
    }

    public function labels(array $actors): array
    {
        $names = $this->namesOf(array_column($actors, 'user_id'));

        return array_map(
            fn (array $actor): string => $names[strtolower($actor['user_id'])] ?? ShortAuditActorLabels::short($actor['user_id']),
            $actors,
        );
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, string> lower-case user id => name, only for the users a resolver named
     */
    private function namesOf(array $userIds): array
    {
        $resolvers = $this->resolvers();
        $ids = array_values(array_unique(array_filter(array_map(strtolower(...), $userIds), Str::isUuid(...))));
        if ($resolvers === [] || $ids === []) {
            return [];
        }

        $byKind = [];
        foreach (DB::table('users')->whereIn('id', $ids)->whereIn('account_kind', array_keys($resolvers))->pluck('account_kind', 'id') as $id => $kind) {
            $byKind[(string) $kind][] = (string) $id;
        }

        $names = [];
        foreach ($byKind as $kind => $idsOfKind) {
            foreach ($resolvers[$kind]->namesFor($idsOfKind) as $id => $name) {
                $name = self::usable($name);
                if ($name !== null && in_array($id, $idsOfKind, true)) {
                    $names[$id] = $name;
                }
            }
        }

        return $names;
    }

    /** @return array<string, DisplayNamesForKind> account kind => its resolver (the one registered last) */
    private function resolvers(): array
    {
        $resolvers = [];
        foreach ($this->container->tagged(DisplayNamesForKind::TAG) as $resolver) {
            if ($resolver instanceof DisplayNamesForKind) {
                $resolvers[$resolver->kind()] = $resolver;
            }
        }

        return $resolvers;
    }

    private static function usable(mixed $name): ?string
    {
        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }
}
