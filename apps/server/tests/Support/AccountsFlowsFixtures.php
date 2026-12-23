<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;

/** Fixtures for the WP-07 group C Accounts tests (sign-up, re-consent, phone move, freeze link). */
final class AccountsFlowsFixtures
{
    /** A sign-up ticket for a new number, through the real API (code asked and verified). @return array{0: string, 1: string} phone, ticket */
    public static function signUpTicket(?string $phone = null): array
    {
        $phone ??= FlowsFixtures::phone();
        test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone])->assertStatus(202);
        $answer = test()->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])
            ->assertOk()->assertJsonPath('next_step', 'sign_up');

        return [$phone, (string) $answer->json('sign_up_ticket')];
    }

    /** The current versions of the sign-up documents. @return array{signup_required: int, signup_optional: int} */
    public static function versions(): array
    {
        $current = app(ConsentStatus::class)->current('bn');

        return ['signup_required' => (int) $current->get('signup_required')?->version, 'signup_optional' => (int) $current->get('signup_optional')?->version];
    }

    /** A complete API register body for the ticket. @param array<string, mixed> $override */
    public static function registerBody(string $ticket, array $override = []): array
    {
        return array_replace([
            'ticket' => $ticket,
            'ticks' => ['signup_required' => true, 'signup_optional' => false],
            'versions' => self::versions(),
            // The language of the texts the app showed (WP-08, consent): one text per key, version and language.
            'shownLocale' => 'bn',
            'name' => 'Rahima Begum',
            'birth_date' => '1990-04-12',
            'sex' => 'female',
            'upazila_id' => self::upazila(),
            'language' => 'bn',
            'pin' => '927361',
            'pin_confirmation' => '927361',
        ], $override);
    }

    public static function upazila(): string
    {
        return (string) DB::table('areas')->where('level', 'upazila')->orderBy('sort')->value('id');
    }

    /**
     * Publish a new version of a sign-up document (both languages); every older consent becomes stale. As
     * PublishConsentText does (plan-WP-08 decision 25), the published version it replaces is retired first: the
     * database keeps one published version per key and language.
     */
    public static function publishNewVersion(string $key = 'signup_required'): int
    {
        $rows = DB::table('consent_documents')->where('key', $key)->orderByDesc('version')->get()->groupBy('locale');
        DB::table('consent_documents')->where('key', $key)->where('status', 'published')->update(['status' => 'retired']);
        $version = 0;
        foreach ($rows as $versions) {
            $latest = (array) $versions->first();
            $version = (int) $latest['version'] + 1;
            unset($latest['id'], $latest['created_at'], $latest['updated_at']);
            DB::table('consent_documents')->insert(array_replace($latest, ['version' => $version, 'published_at' => DB::raw('now()')]));
        }

        return $version;
    }

    /** The freeze link token of the newest "this was not me" SMS to a phone, or null. */
    public static function freezeToken(string $phone): ?string
    {
        $body = MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
            ->orderByDesc('created_at')->orderByDesc('id')->value('body_enc');

        return is_string($body) && preg_match('#/freeze/([A-Za-z0-9_-]{43})#', $body, $match) === 1 ? $match[1] : null;
    }

    /** The newest code sent to a phone that is not $except (the two phone-move codes go out together). */
    public static function codeFor(string $phone): string
    {
        return (string) FlowsFixtures::code($phone);
    }

    public static function surface(): Surface
    {
        return Surface::PatientApp;
    }
}
