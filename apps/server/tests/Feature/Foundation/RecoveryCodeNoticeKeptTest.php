<?php

declare(strict_types=1);

use App\Core\Ui\RecoveryCodeNotice;
use App\Core\Ui\SharedUiProps;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\RecoveryCodes;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;

/*
 * WP-07 verifier round 2, N8 (plan-WP-07 decision 14, B-V4): the "set up your authenticator again" notice of a
 * recovery-code sign-in waits in the session until a page that DRAWS the banner has been served, and is gone after it.
 * A page that does not draw it (the sign-in page of another surface), a redirect, an error page, a JSON answer, a poll
 * and a discarded page (stale assets, 409) never spend it. The server's list of pages that draw the banner is checked
 * against the JS source, so the two cannot drift apart.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** A doctor or staff account with an authenticator and fresh recovery codes, signed in at /{prefix} with one of them. */
function n8SignInWithRecoveryCode(string $prefix, string $role): User
{
    $user = FlowsFixtures::login([$role], method: 'totp');
    $codes = RecoveryCodes::generate($user->id);
    UserTwoFactor::query()->where('user_id', $user->id)->sole()->forceFill(['recovery_codes_enc' => $codes['stored']])->save();

    FlowsFixtures::webSignIn($user, $prefix, pin: null)->assertRedirect("/{$prefix}/sign-in/second-step");
    test()->post("/{$prefix}/sign-in/second-step", ['recovery_code' => $codes['plain'][2]])->assertRedirect("/{$prefix}");

    return $user;
}

/**
 * The Inertia page of a full page answer (200).
 *
 * @return array<string, mixed>
 */
function n8Page(TestResponse $response): array
{
    return $response->assertOk()->viewData('page');
}

/** The codes left that a full page answer carries for the banner, or null. */
function n8Left(TestResponse $response): ?int
{
    return n8Page($response)['props']['notices']['recoveryCodeUsed'];
}

/**
 * The headers of an Inertia visit (the answer is the page as JSON).
 *
 * @return array<string, string>
 */
function n8Visit(string $version): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest'];
}

/** The source of a JS file without its comments. */
function n8Source(string $path): string
{
    $source = (string) file_get_contents($path);
    $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);

    return (string) preg_replace('#(?<![:\'"])//[^\n]*#', '', $source);
}

/**
 * Every component source under resources/js (no tests, no test kit), comments removed: relative path => source.
 *
 * @return array<string, string>
 */
function n8JsSources(): array
{
    $root = str_replace('\\', '/', resource_path('js'));
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', (string) $file);
        if (str_ends_with($path, '.tsx') && ! str_ends_with($path, '.test.tsx') && ! str_contains($path, '/kit/test/')) {
            $files[substr($path, strlen($root) + 1)] = n8Source($path);
        }
    }

    return $files;
}

/**
 * Follows the banner through the JS source: the components that mount `<RecoveryCodeBanner>` (and the components that
 * mount those, to any depth) and the pages under `pages/` that mount one of them.
 *
 * @param  array<string, string>  $files  relative path => source
 * @return array{pages: list<string>, carriers: list<string>}
 */
function n8BannerInTheSource(array $files): array
{
    $carriers = ['RecoveryCodeBanner'];
    $pages = [];
    do {
        $grew = false;
        // As a tag, or handed over: `<DeskComplaints Frame={AdminDesk} />` draws its page in that frame.
        $names = implode('|', $carriers);
        $mounts = "/<(?:{$names})[\\s\\/>]|=\\{(?:{$names})\\}/";
        foreach ($files as $name => $source) {
            if (preg_match_all($mounts, $source, $found, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            // A page is what a file under pages/ gives as its default; a file without one holds parts of the pages beside it.
            if (str_starts_with($name, 'pages/') && preg_match('/^export default\b/m', $source) === 1) {
                $pages[substr($name, strlen('pages/'), -strlen('.tsx'))] = true;

                continue;
            }
            foreach ($found[0] as [, $offset]) {
                // The top-level component the mount sits in: the last declaration at column 0 before it.
                preg_match_all('/^(?:export\s+)?(?:default\s+)?(?:function|const)\s+(\w+)/m', substr($source, 0, $offset), $declared);
                $component = end($declared[1]);
                if (! is_string($component)) {
                    throw new RuntimeException("{$name} mounts the banner outside a top-level component");
                }
                if (! in_array($component, $carriers, true)) {
                    $carriers[] = $component;
                    $grew = true;
                }
            }
        }
    } while ($grew);

    // A page that draws the page of somebody else (a health worker beside the patient, plan-WP-24) shows what that one shows.
    do {
        $known = count($pages);
        foreach ($files as $name => $source) {
            if (! str_starts_with($name, 'pages/') || preg_match('/^export default\b/m', $source) !== 1) {
                continue;
            }
            preg_match_all("/^import (\w+) from '@\/pages\/([^']+)';/m", $source, $borrowed, PREG_SET_ORDER);
            foreach ($borrowed as [, $component, $page]) {
                if (isset($pages[$page]) && preg_match("/<{$component}[\s\/>]/", $source) === 1) {
                    $pages[substr($name, strlen('pages/'), -strlen('.tsx'))] = true;
                }
            }
        }
    } while (count($pages) > $known);

    $pages = array_keys($pages);
    sort($pages);

    return ['pages' => $pages, 'carriers' => $carriers];
}

it('keeps the notice when the first page served does not draw the banner, then shows it once (verifier case 3)', function (): void {
    n8SignInWithRecoveryCode('console', 'DOC');

    // The patient sign-in page shows to a signed-in doctor (GuestSurface: a GET signs nobody out). It has no banner.
    $elsewhere = n8Page($this->get('/app/sign-in'));
    $first = n8Left($this->get('/console'));
    $second = n8Left($this->get('/console'));

    expect($elsewhere['component'])->toBe('patient/auth/sign-in')
        ->and($elsewhere['props']['auth']['user'])->not->toBeNull()
        ->and($first)->toBe(7)
        ->and($second)->toBeNull()
        // A page that does not draw the banner does not carry the number either.
        ->and($elsewhere['props']['notices'])->toBe(['recoveryCodeUsed' => null])
        ->and(session()->has(SharedUiProps::RECOVERY_CODE_USED_SESSION_KEY))->toBeFalse();
});

it('keeps the notice across a redirect, an error page and a JSON answer, on its own surface and on the patient one', function (): void {
    n8SignInWithRecoveryCode('console', 'DOC');

    $this->get('/console/sign-in')->assertRedirect('/console');
    $this->get('/app')->assertForbidden();
    $this->getJson('/app')->assertForbidden();
    $this->get('/app/settings/security')->assertForbidden();
    $this->get('/console/no-such-page')->assertNotFound();
    $this->getJson('/console/no-such-page')->assertNotFound();

    expect(n8Left($this->get('/console')))->toBe(7)
        ->and(n8Left($this->get('/console')))->toBeNull();
});

it('keeps the notice when the page is thrown away for a reload (an Inertia visit with stale assets, 409)', function (): void {
    n8SignInWithRecoveryCode('console', 'DOC');

    $this->withHeaders(n8Visit('stale-assets'))->get('/console')->assertStatus(409)->assertHeader('X-Inertia-Location');
    $this->flushHeaders();

    expect(n8Left($this->get('/console')))->toBe(7)
        ->and(n8Left($this->get('/console')))->toBeNull();
});

it('a poll or a partial reload of other props never spends the notice', function (): void {
    // The asset version, read as a guest: no signed-in page is served before the poll.
    $version = (string) n8Page($this->get('/console/sign-in'))['version'];
    n8SignInWithRecoveryCode('console', 'DOC');

    $poll = $this->withHeaders([...n8Visit($version), 'X-Dorodi-Poll' => '1', 'X-Inertia-Partial-Component' => 'console/home', 'X-Inertia-Partial-Data' => 'auth'])
        ->get('/console')->assertOk();
    $this->flushHeaders();

    expect($poll->json('props'))->toHaveKey('auth')->not->toHaveKey('notices')
        ->and(n8Left($this->get('/console')))->toBe(7)
        ->and(n8Left($this->get('/console')))->toBeNull();
});

it('an Inertia visit of a page that draws the banner carries the notice once', function (): void {
    $version = (string) n8Page($this->get('/console/sign-in'))['version'];
    n8SignInWithRecoveryCode('console', 'DOC');

    $first = $this->withHeaders(n8Visit($version))->get('/console/settings/security')->assertOk();
    $second = $this->withHeaders(n8Visit($version))->get('/console')->assertOk();
    $this->flushHeaders();

    expect($first->json('component'))->toBe('console/settings/security')
        ->and($first->json('props.notices'))->toBe(['recoveryCodeUsed' => 7])
        ->and($second->json('props.notices'))->toBe(['recoveryCodeUsed' => null]);
});

it('every reachable page on the server list, served first, carries the notice and spends it', function (string $prefix, string $role, string $url, string $component): void {
    n8SignInWithRecoveryCode($prefix, $role);

    $first = n8Page($this->get($url));

    expect($first['component'])->toBe($component)
        ->and(RecoveryCodeNotice::PAGES)->toContain($component)
        ->and($first['props']['notices'])->toBe(['recoveryCodeUsed' => 7])
        ->and(n8Left($this->get($url)))->toBeNull();
})->with([
    // Patients have no recovery codes (plan-WP-07 open question 3): their two pages draw the banner but never get one.
    ['console', 'DOC', '/console', 'console/home'],
    ['console', 'DOC', '/console/settings/security', 'console/settings/security'],
    ['admin', 'OPS', '/admin', 'admin/home'],
    ['admin', 'OPS', '/admin/settings/security', 'admin/settings/security'],
]);

it('the server list of pages that draw the banner is exactly the pages whose JS source mounts it', function (): void {
    $source = n8BannerInTheSource(n8JsSources());

    // The reader works on the real tree: it finds the frame that mounts the banner and a page known to use that frame.
    expect($source['carriers'])->toContain('AuthWorkArea')
        ->and($source['pages'])->toContain('console/home');

    $server = RecoveryCodeNotice::PAGES;
    sort($server);

    expect($server)->toBe($source['pages'], 'RecoveryCodeNotice::PAGES and the pages that mount <RecoveryCodeBanner> differ: a page on the list '
        .'without the banner spends the notice unseen; a page with the banner that is not on the list never shows it.');
});

it('the source reader follows a frame inside a frame and a page that mounts the banner itself, and nothing else', function (): void {
    $found = n8BannerInTheSource([
        'kit/auth/recovery-code-banner.tsx' => "export function RecoveryCodeBanner() {\n    return null;\n}\n",
        'kit/auth/frame.tsx' => "export function Quiet() {\n    return <p />;\n}\n\nexport function Frame() {\n    return <RecoveryCodeBanner securityHref=\"/x\" />;\n}\n",
        'kit/layouts/outer.tsx' => "export const Outer = () => (\n    <Frame>\n        <p />\n    </Frame>\n);\n",
        'pages/x/through-two-frames.tsx' => "export default function One() {\n    return <Outer />;\n}\n",
        'pages/x/direct.tsx' => "export default function Two() {\n    return <RecoveryCodeBanner\n        securityHref=\"/x\"\n    />;\n}\n",
        'pages/x/without.tsx' => "export default function Three() {\n    return <Quiet />;\n}\n",
        'pages/x/handed-over.tsx' => "export default function Five() {\n    return <Desk Frame={Outer} page={props} />;\n}\n",
        'pages/x/parts.tsx' => "export function Part() {\n    return <Outer />;\n}\n",
        'pages/x/through-parts.tsx' => "export default function Six() {\n    return <Part />;\n}\n",
        'pages/x/borrowed.tsx' => "import One from '@/pages/x/through-two-frames';\n\nexport default function Seven() {\n    return <One />;\n}\n",
        'pages/x/borrowed-without.tsx' => "import Three from '@/pages/x/without';\n\nexport default function Eight() {\n    return <Three />;\n}\n",
        'pages/x/near-name.tsx' => "export default function Four() {\n    return <FrameLike />;\n}\n",
    ]);

    expect($found['pages'])->toBe(['x/borrowed', 'x/direct', 'x/handed-over', 'x/through-parts', 'x/through-two-frames'])
        ->and($found['carriers'])->toBe(['RecoveryCodeBanner', 'Frame', 'Outer', 'Part']);
});
