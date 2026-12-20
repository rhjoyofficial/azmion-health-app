<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 step 4, the props the carried UI items need (brief-S4, items 1 to 5):
 * - F-C2: the CMS editor gets `imageDeleteUrls`, the DELETE link of each live picture its draft names (keyed by file
 *   id, never inside a block: a save strips only `url` from an image block), and an upload answers with the
 *   `deleteUrl` of the new picture, so a page never builds a URL.
 * - Item 2: an image block whose picture was taken back comes with `url` null (the renderer shows a placeholder,
 *   never a broken picture), and has no delete link.
 * - F-A3: every RolePermissionRow carries the permission matrix letter of the role for that key (A, O, S, R or N; a
 *   trailing note mark is dropped and `-` reads N), a custom role the letters of the system role it goes back to.
 * - F-A5: every StaffRow carries `lastSignInAt` (users.last_login_at, written by WP-07 at sign-in) in Dhaka time, or
 *   null before the first sign-in.
 */

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** @return array<string, mixed> the props of an Inertia visit, after checking the component */
function step4Props(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $test->flushHeaders();

    return $response->json('props');
}

it('gives the CMS editor the delete link of each live picture of the draft, and url null with no link for a picture taken back (F-C2, item 2)', function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::pair('page', 'about-us')['en'];
    $live = CmsFixtures::liveImage();
    $gone = CmsFixtures::liveImage();
    CmsFixtures::version($entry, ['blocks' => [
        CmsFixtures::imageBlock($live->id, 'A clinic'),
        CmsFixtures::paragraph('Between the pictures.'),
        CmsFixtures::imageBlock($gone->id, 'An old picture'),
    ]]);
    DB::table('files')->where('id', $gone->id)->update(['deleted_at' => now()]);

    $props = step4Props($this, "/admin/cms/entries/{$entry->id}", 'admin/cms/edit');

    expect(array_keys($props['imageDeleteUrls']))->toBe([$live->id])
        ->and($props['imageDeleteUrls'][$live->id])->toEndWith("/admin/cms/images/{$live->id}")
        ->and($props['draft']['blocks'][0]['url'])->toEndWith("/media/{$live->id}")
        ->and($props['draft']['blocks'][2])->toMatchArray(['type' => 'image', 'fileId' => $gone->id, 'url' => null, 'alt' => 'An old picture']);
});

it('gives no delete link when the draft names no picture (F-C2)', function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::pair('page', 'contact')['en'];

    $props = step4Props($this, "/admin/cms/entries/{$entry->id}", 'admin/cms/edit');

    expect($props)->toHaveKey('imageDeleteUrls')
        ->and($props['imageDeleteUrls'])->toBe([]);
});

it('answers an upload with the delete link of the new picture (F-C2)', function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['CE']);

    $answer = $this->post('/admin/cms/images', ['file' => UploadedFile::fake()->createWithContent('clinic.png', ContentFixtures::png(300, 100))], ['Accept' => 'application/json'])
        ->assertStatus(201)->json();

    expect(array_keys($answer))->toEqualCanonicalizing(['fileId', 'url', 'deleteUrl'])
        ->and($answer['deleteUrl'])->toEndWith("/admin/cms/images/{$answer['fileId']}");
});

it('gives every permission row the matrix letter of the role, and a custom role the letters of its system role (F-A3)', function (): void {
    AccessFixtures::boot();
    AccessFixtures::actor(['ADM']);
    $letters = fn (string $code): array => collect(step4Props($this, '/admin/roles/'.AccessFixtures::role($code)->id, 'admin/roles/show')['permissions'])
        ->pluck('letter', 'key')->all();

    $ops = $letters('OPS');
    $fin = $letters('FIN');
    $ml = $letters('ML');
    $dut = $letters('DUT');
    $pat = $letters('PAT');
    AccessFixtures::customRole('FIN', 'FINX');
    $custom = $letters('FINX');

    /** @var list<array{key: string, letters: string}> $matrix */
    $matrix = require database_path('data/permission-matrix.php');
    $wrong = [];
    foreach ($matrix as $row) {
        $cell = explode(' ', $row['letters'])[9]; // the OPS column (role order PAT FAD DEP CG DOC DUT SUP HW PU OPS ...)
        $want = $cell[0] === '-' ? 'N' : $cell[0];
        if (($ops[$row['key']] ?? null) !== $want) {
            $wrong[] = "{$row['key']}: ".var_export($ops[$row['key']] ?? null, true).", want {$want}";
        }
    }

    expect($wrong)->toBe([])
        ->and(count($ops))->toBe(count($matrix))
        ->and($ops['foundation.audit.read'])->toBe('N')
        ->and($ops['foundation.fraud.work'])->toBe('A')
        ->and($fin['foundation.fraud.work'])->toBe('S')
        ->and($ml['foundation.audit.read'])->toBe('R')
        ->and($dut['foundation.emergency_access.open'])->toBe('R')
        ->and($pat['foundation.access_log.read_own'])->toBe('O')
        ->and($custom['foundation.fraud.work'])->toBe('S')
        ->and($custom['foundation.audit.read'])->toBe('N');
});

it('shows the last sign-in of each staff account from users.last_login_at in Dhaka time, null before the first (F-A5)', function (): void {
    AccessFixtures::boot();
    $admin = AccessFixtures::actor(['ADM']);
    AccessFixtures::profile($admin, 'Sample Admin');
    $seen = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $never = AccessFixtures::staff(['FIN'], 'Karim Uddin');
    DB::table('users')->where('id', $seen->id)->update(['last_login_at' => '2027-01-14 03:02:00+00']);
    DB::table('users')->where('id', $never->id)->update(['last_login_at' => null]);

    $rows = collect(step4Props($this, '/admin/staff?limit=100', 'admin/staff/index')['staff']['data'])->keyBy('userId');

    expect($rows[$seen->id])->toHaveKey('lastSignInAt')
        ->and($rows[$seen->id]['lastSignInAt'])->toBe('2027-01-14T09:02:00+06:00')
        ->and($rows[$never->id])->toHaveKey('lastSignInAt')
        ->and($rows[$never->id]['lastSignInAt'])->toBeNull();
});
