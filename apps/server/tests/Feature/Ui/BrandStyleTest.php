<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

function uiStyleDefine(string $key, string $type, mixed $default): void
{
    DB::table('setting_definitions')->insert([
        'key' => $key, 'group' => explode('.', $key)[0], 'type' => $type,
        'default_value' => json_encode($default, JSON_THROW_ON_ERROR),
        'scope_types' => '{global}', 'edit_permission' => 'settings.edit', 'takes_effect' => 'now',
        'is_sensitive' => false, 'description_en' => 'WP-06 test',
    ]);
}

beforeEach(function (): void {
    // A page of the web group; `/` is the website's redirect now (plan-WP-10 decision 5).
    Route::middleware('web')->get('/_ui-test/page', fn () => Inertia::render('website/error'));
});

/** The text inside <style id="brand-theme">, asserting there is exactly one such element. */
function uiStyleBlock(string $html): string
{
    expect(substr_count($html, '<style id="brand-theme"'))->toBe(1);
    preg_match('#<style id="brand-theme"[^>]*>(.*?)</style>#s', $html, $match);

    return $match[1];
}

it('puts one brand style in the head, holding only "--name: #RRGGBB;" lines for Light', function (): void {
    $css = trim(uiStyleBlock($this->get('/_ui-test/page')->assertOk()->getContent()));
    $lines = array_map(trim(...), explode("\n", $css));

    expect($lines[0])->toBe(':root:not(.dark) {')
        ->and(end($lines))->toBe('}');

    foreach (array_slice($lines, 1, -1) as $line) {
        expect($line)->toMatch('/\A--[a-z0-9-]+: #[0-9A-F]{6};\z/');
    }

    expect($css)->toContain('--dorodi-primary-600: #0E7C74;');
});

it('never lets a stored value out of the style element (refused, design value used)', function (): void {
    uiStyleDefine('brand.colour_tokens', 'json', ['primary' => '#fff;}</style><script>alert(1)</script>']);

    $html = $this->get('/_ui-test/page')->assertOk()->getContent();

    expect($html)->not->toContain('alert(1)')
        ->and($html)->not->toContain('</style><script>')
        ->and(uiStyleBlock($html))->toContain('--dorodi-primary-600: #0E7C74;');
});

it('shows an admin colour in the style of the next page load, with no rebuild', function (): void {
    uiStyleDefine('brand.colour_tokens', 'json', ['primary' => '#6B3FA0']);

    expect(uiStyleBlock($this->get('/_ui-test/page')->getContent()))->toContain('--dorodi-primary-600: #6B3FA0;');
});

it('titles the page with the brand name, loads no third-party font and sets html lang', function (): void {
    $html = $this->get('/_ui-test/page')->getContent();

    expect($html)->toMatch('#<title[^>]*>দরদী</title>#u')
        ->and($html)->toContain('<html lang="bn"')
        ->and($html)->not->toContain('fonts.bunny.net')
        ->and($html)->not->toContain('fonts.googleapis.com');
});

it('marks large text and Night on the html element from allow-listed cookies', function (): void {
    $html = $this->withUnencryptedCookies(['dorodi_large_text' => '1', 'appearance' => 'dark'])->get('/_ui-test/page')->getContent();
    preg_match('#<html[^>]*>#', $html, $tag);

    expect($tag[0])->toContain('large-text')->and($tag[0])->toContain('dark');
});

it('never writes a raw appearance cookie into the page (R23)', function (): void {
    $html = $this->withUnencryptedCookie('appearance', "dark';alert(1)//")->get('/_ui-test/page')->getContent();
    preg_match('#<html[^>]*>#', $html, $tag);

    expect($html)->not->toContain('alert(1)')
        ->and($tag[0])->not->toContain('dark');
});
