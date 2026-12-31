<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminNavTree;
use Tests\Support\ApplyFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The entries of the menus that lead to the health videos (plan-WP-23, screens DC-33, AD-67 and AD-69), over the real permission
 * matrix: whoever sees an entry gets the page, and whoever would be refused does not see it. The menus are read from their source,
 * what a person holds from the page the server sent.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

const VIDEO_MENU_STAFF = ['OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

/** The page behind "My videos" and the key that shows it, as the console menu has them. @return array{href: string, permission: string} */
function videoMenuOfConsole(): array
{
    $source = (string) file_get_contents(resource_path('js/kit/auth/session-timeout-dialog.tsx'));
    preg_match("/key: 'videos',[^}]*?href: '(\/console[^']*)',\s+permission: '([^']+)',\s+\}/s", $source, $entry);

    return ['href' => $entry[1] ?? '', 'permission' => $entry[2] ?? ''];
}

/** The menu number a page of this address carries. @return array<string, int>|null */
function videoMenuCounts(string $url): ?array
{
    return VideoVisits::visit($url)->assertOk()->json('props.menuCounts');
}

it('shows staff an entry exactly when its page opens', function (string $role): void {
    VideoFixtures::onAdmin($role);
    $visible = AdminNavTree::visibleItems(VideoVisits::visit('/admin')->assertOk()->json('props.auth.permissions'));

    foreach (['videos' => '/admin/videos', 'video-reviews' => '/admin/videos/review', 'video-reports' => '/admin/videos/reports'] as $key => $href) {
        $item = array_values(array_filter(AdminNavTree::walk(AdminNavTree::tree()), fn (array $entry): bool => $entry['node']['key'] === $key))[0]['node'] ?? null;
        expect($item['href'] ?? null)->toBe($href, "{$key} leads somewhere else, or is missing")
            ->and(VideoVisits::visit($href)->getStatusCode() === 200)->toBe(in_array($key, $visible, true), "{$role}: {$key}");
    }
})->with(VIDEO_MENU_STAFF);

it('has asked every role that holds a key of these pages', function (): void {
    $holders = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->whereIn('permissions.key', [VideoKeys::READ_REPORTS, VideoKeys::DECIDE])->distinct()->pluck('roles.code')->all();

    // The three roles of doctors hold the first key for their own numbers and never stand on the admin panel.
    expect(array_diff($holders, VIDEO_MENU_STAFF, ['DOC', 'DUT', 'SUP']))->toBe([]);
});

it('shows a doctor "My videos" exactly when the page opens', function (string $who, bool $sees): void {
    $doctor = $who === 'an applicant' ? ApplyFixtures::applicant('applied') : VideoFixtures::doctor();
    $action = ['a paused doctor' => 'suspend', 'a doctor who left' => 'mark_left'][$who] ?? null;
    if ($action !== null) {
        app(SetDoctorStatus::class)->handle(AccessFixtures::actor(['ML']), $doctor->id, $action, 'Complaint in review', ReviewFixtures::version('doctors', $doctor->id));
    }
    if ($who === 'a doctor without the role') {
        DB::table('user_roles')->where('user_id', $doctor->user_id)->update(['revoked_at' => now()]);
    }
    $login = ApplyFixtures::signIn($doctor->refresh());
    $entry = videoMenuOfConsole();
    // What `auth.permissions` of every page is made of; an applicant has no first page of the console to read it from.
    $permissions = app(PermissionLookup::class)->permissionsFor($login);

    expect($entry)->toBe(['href' => '/console/videos', 'permission' => VideoKeys::MANAGE_OWN])
        ->and(in_array($entry['permission'], $permissions, true))->toBe($sees)
        ->and(VideoVisits::visit($entry['href'])->getStatusCode() === 200)->toBe($sees);
})->with([
    'approved' => ['an approved doctor', true],
    // A paused doctor reads the own videos and takes one off, so the entry stays.
    'paused' => ['a paused doctor', true],
    'left' => ['a doctor who left', false],
    'no role' => ['a doctor without the role', false],
    'applicant' => ['an applicant', false],
]);

it('says how many videos wait, to who may approve and to nobody else', function (): void {
    $doctor = VideoFixtures::doctor();
    AccessFixtures::actor(['ML'], stepUp: false);
    expect(VideoVisits::visit('/admin')->assertOk()->json('props'))->not->toHaveKey('menuCounts');

    VideoFixtures::video($doctor, 'in_review');
    VideoFixtures::video($doctor, 'in_review');
    VideoFixtures::video($doctor, 'published');
    expect(videoMenuCounts('/admin'))->toBe(['video-reviews' => 2])
        ->and(videoMenuCounts('/admin/videos'))->toBe(['video-reviews' => 2]);

    VideoFixtures::onAdmin('CE');
    expect(videoMenuCounts('/admin'))->toBeNull();
    VideoFixtures::onConsole($doctor);
    expect(videoMenuCounts('/console'))->toBeNull();
});

it('costs one small count on a page of the admin panel, and one line of the desk on its first page, only for who may approve', function (): void {
    $doctor = VideoFixtures::doctor();
    VideoFixtures::video($doctor, 'in_review');
    /** @return list<string> the questions to the table of the videos while this page is made */
    $asked = function (string $url): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        VideoVisits::visit($url)->assertOk();
        DB::disableQueryLog();

        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'health_videos')));
    };

    VideoFixtures::onAdmin('ML');
    $menu = 'select count(*) as "aggregate" from "health_videos" where "status" = ?';
    $first = $asked('/admin');
    // The desk reads its line in one question with an end (plan-WP-24), never one for each video.
    expect($first)->toHaveCount(2)->toContain($menu)
        ->and(array_values(array_diff($first, [$menu]))[0])->toContain('count(*) AS many')->toContain('limit ');
    VideoFixtures::onAdmin('CE');
    expect($asked('/admin'))->toBe([]);
    VideoFixtures::onConsole($doctor);
    expect($asked('/console'))->toBe([]);
});
