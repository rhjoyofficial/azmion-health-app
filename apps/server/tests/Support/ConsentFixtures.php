<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use stdClass;

/**
 * Fixtures of the WP-08 group C tests (consent). A class, not Pest helper functions, so every test file can use them
 * without two files declaring the same global function (CLAUDE.md trap).
 */
final class ConsentFixtures
{
    /** The contract a tick-1 withdrawal stops at (plan-WP-08 decision 24); group D's Action fills it at step 4. */
    public const string DELETION = 'App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal';

    /** The published text of $key in this language (the seeded one, or the one a test published after it). */
    public static function document(string $key, string $locale = 'bn'): ConsentDocument
    {
        return ConsentDocument::query()->where('key', $key)->where('locale', $locale)->where('status', 'published')->sole();
    }

    /**
     * The deletion-request contract as a spy, bound for this test: `open` and `cancel` are recorded and do nothing.
     * A test that needs one of them to fail says so on the spy it gets back.
     */
    public static function deletions(): MockInterface
    {
        $spy = Mockery::spy(self::DELETION);
        app()->instance(self::DELETION, $spy);

        return $spy;
    }

    /**
     * The consent rows of a person with the key and version of their text, oldest first.
     *
     * @return Collection<int, stdClass>
     */
    public static function rows(string $personId): Collection
    {
        return DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->where('r.person_id', $personId)->orderBy('r.recorded_at')->orderBy('r.id')
            ->get(['r.*', 'd.key', 'd.version', 'd.locale']);
    }

    /** The newest consent row of a person (key and version of its text with it). */
    public static function last(string $personId): stdClass
    {
        return self::rows($personId)->last() ?? throw new RuntimeException('this person has no consent row');
    }

    /**
     * The headers of a doctor's app: another account kind, which no patient route lets in.
     *
     * @return array<string, string>
     */
    public static function doctorApp(): array
    {
        return ['Authorization' => 'Bearer '.FlowsFixtures::bareToken(FlowsFixtures::login(['DOC']), ['app:doctor']), 'Accept-Language' => 'en'];
    }

    /** Signs $user in for an Action called straight from a test (no request): the audit rows name this actor. */
    public static function actor(User $user): void
    {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        test()->actingAs($user);
    }
}
