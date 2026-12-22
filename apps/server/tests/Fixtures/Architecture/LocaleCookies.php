<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use App\Core\Ui\UiPreferences;
use App\Modules\Admin\Models\CmsEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Planted violations for the rule "only UiPreferences::localeCookie() makes the locale cookie"
 * (tests/Architecture/RulesTest.php). Never run and never loaded by the app: the rule's own test reads this file as
 * text. It must report every line marked BAD, at that line, and no other line.
 */
final class LocaleCookies
{
    private const string LOCALE_COOKIE = 'locale';

    public function bad(Response $answer, string $language): void
    {
        $answer->withCookie(cookie('locale', $language, 60)); // BAD: the helper
        $answer->withCookie(cookie(UiPreferences::LOCALE_COOKIE, $language, 60)); // BAD: the helper with the constant
        $answer->withCookie(cookie(self::LOCALE_COOKIE, $language)); // BAD: a constant of its own
        $answer->withCookie(\cookie('locale', $language)); // BAD: from the root namespace
        $answer->withCookie(cookie(value: $language, name: 'locale')); // BAD: named arguments
        $answer->withCookie(Cookie::make('locale', $language)); // BAD: the facade
        $answer->withCookie(Cookie::forever(UiPreferences::LOCALE_COOKIE, $language)); // BAD: for ever
        Cookie::queue('locale', $language, 60); // BAD: queued
        $answer->headers->setCookie(HttpCookie::create('locale', $language)); // BAD: Symfony's own
        $answer->headers->setCookie(new HttpCookie('locale', $language)); // BAD: constructed
        $answer->withCookie(cookie()->make('locale', $language)); // BAD: the factory
        $answer->cookie('locale', $language, 60); // BAD: on the response
    }

    public function good(Request $request, Response $answer, string $language, string $name): ?string
    {
        $answer->withCookie(cookie('appearance', $language, 60));
        $answer->withCookie(cookie($name, 'locale', 60));
        $answer->withCookie(Cookie::make('dorodi_low_data', '1'));
        $answer->withCookie(UiPreferences::localeCookie($language));
        app()->setLocale('locale');
        CmsEntry::query()->create(['locale' => $language]);

        return $request->cookie(UiPreferences::LOCALE_COOKIE) ?? $request->cookie('locale');
    }
}
