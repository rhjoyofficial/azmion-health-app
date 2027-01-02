<?php

declare(strict_types=1);

use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Support\AdminNavRules;
use Tests\Support\AdminNavTree;

/*
 * The admin menu registry against the routes and the permissions (shared base of WP-08 and WP-09, piece 4;
 * plan-WP-09 decision 46, review R24, CR-15).
 *
 * `resources/js/kit/navigation/admin-nav.ts` is the ONE menu tree of the admin panel: every item with its words,
 * its route and the permission key(s) that show it. The sidebar only hides; the server authorises every route.
 * This test walks the tree, so an item never points at a page that is not there, and never shows itself to a
 * person the page would then refuse (an item's key must be what its route asks for).
 *
 * A work package that adds a page adds its item to the registry and its line to ADMIN_NAV_LEAVES below.
 * Nothing else here changes.
 */

const ADMIN_NAV_FILE = AdminNavTree::FILE;

/**
 * Every item that opens a page, in menu order: key => [path from the top, href, permission keys].
 * The shared base ports the two items of the WP-07 menu. WP-08 and WP-09 each add their own lines.
 */
const ADMIN_NAV_LEAVES = [
    'home' => ['home', '/admin', ['foundation.menus.read_own']],
    // WP-22: the orders of the own partner (AD-62).
    'partner-orders' => ['operations > partner-orders', '/admin/partner/orders', ['services.partner_orders.manage']],
    // WP-22: the partners themselves (AD-47).
    'partners' => ['operations > partners', '/admin/partners', ['services.partners.manage']],
    // WP-22b: all orders at the partners (AD-49).
    'service-orders' => ['operations > service-orders', '/admin/service-orders', ['services.orders.track']],
    // WP-12: the bookings (AD-15).
    'bookings' => ['operations > bookings', '/admin/bookings', ['booking.bookings.read_office']],
    // WP-24c: a health worker beside a patient (AD-64).
    'help-patients' => ['operations > help-patients', '/hw', ['accounts.assist.lookup_phone']],
    // WP-16: the calls of a day, and what waits for the office.
    'consults' => ['operations > consults', '/admin/consults', ['calls.quality.read']],
    'consults-waiting' => ['operations > consults-waiting', '/admin/consults/waiting', ['booking.no_shows.override']],
    // WP-15b: the support desk (AD-17, AD-18).
    'support' => ['operations > support', '/admin/support', ['support.chat.answer']],
    'complaints' => ['operations > complaints', '/admin/complaints', ['support.complaints.handle']],
    // WP-15c: reviews before they are public (AD-19), and the notes of the doctors.
    'reviews' => ['operations > reviews', '/admin/reviews', ['support.reviews.moderate']],
    'consult-notes' => ['operations > consult-notes', '/admin/consult-notes', ['support.complaints.handle']],
    'contact' => ['operations > contact', '/admin/support/contact', ['support.chat.answer', 'support.complaints.handle']],
    'support-tasks' => ['operations > support-tasks', '/admin/support/tasks', ['support.call_tasks.work']],
    // WP-08 (plan-WP-08, Files, Web): the patient side of operations, the consent texts and the consent log.
    'patient-lookup' => ['operations > patient-lookup', '/admin/accounts', ['accounts.patient_lookup']],
    'phone-moves' => ['operations > phone-moves', '/admin/phone-moves', ['accounts.phone_move.approve']],
    'data-requests' => ['operations > data-requests', '/admin/data-requests', ['accounts.data_rights.process']],
    'legal-holds' => ['operations > legal-holds', '/admin/legal-holds', ['foundation.legal_holds.manage']],
    // WP-16b: how calls are recorded, who asked to see one again, and the quality reviews.
    'recording-rules' => ['operations > recording-rules', '/admin/recording-rules', ['calls.recording_mode.change']],
    'recording-requests' => ['operations > recording-requests', '/admin/recording-requests', ['calls.recording_requests.approve', 'calls.recording_requests.deliver']],
    'quality-reviews' => ['operations > quality-reviews', '/admin/quality-reviews', ['admin.quality_review.run']],
    // WP-19 (plan-WP-19 decision 23).
    'emergency-access' => ['operations > emergency-access', '/admin/emergency-access', ['foundation.emergency_access.review']],
    'incidents' => ['operations > incidents', '/admin/incidents', ['admin.incidents.investigate']],
    'incident' => ['operations > incident', '/admin/incidents/new', ['admin.incidents.report']],
    'doctor-applications' => ['operations > doctor-applications', '/admin/doctor-applications', ['doctors.applications.decide']],
    'doctors' => ['operations > doctors', '/admin/doctors', [
        'doctors.applications.decide', 'doctors.doctors.suspend', 'doctors.credentials.approve', 'doctors.schedules.edit_any',
        'doctors.roster.manage', 'payments.settings.change', 'foundation.roles.manage',
    ]],
    'specialities' => ['operations > specialities', '/admin/specialities', ['doctors.specialities.manage', 'payments.settings.change']],
    // WP-11: the duty roster.
    'duty-roster' => ['operations > duty-roster', '/admin/roster', ['doctors.roster.manage']],
    // WP-17: what a medicine holds.
    'medicine-contents' => ['clinical > medicine-contents', '/admin/contents', ['prescriptions.medicine_rules.edit']],
    // WP-09 (decision 46): rule data under clinical, the website under content, the rest under settings (AD-35 shows
    // Settings, so helplines and hospitals sit there).
    'medicine-rules' => ['clinical > medicine-rules', '/admin/rule-data/medicine-rules', ['admin.clinical_rules.read']],
    'danger-signs' => ['clinical > danger-signs', '/admin/rule-data/danger-signs', ['admin.clinical_rules.read']],
    'critical-values' => ['clinical > critical-values', '/admin/rule-data/critical-values', ['admin.clinical_rules.read']],
    // WP-21: the approved texts of the patient helper.
    'helper-topics' => ['clinical > helper-topics', '/admin/rule-data/helper-topics', ['admin.clinical_rules.read']],
    'medicine-explanations' => ['clinical > medicine-explanations', '/admin/rule-data/medicine-explanations', ['admin.clinical_rules.read']],
    // WP-13: money, for finance.
    'money' => ['finance > money', '/admin/money', ['payments.ledger.read']],
    // WP-13a: the receipts, invoices and credit notes.
    'money-papers' => ['finance > money-papers', '/admin/money/papers', ['payments.ledger.read']],
    // WP-14a: what we give away.
    'perks' => ['services > perks', '/admin/perks/coupons', ['perks.settings.manage']],
    'pages' => ['content > pages', '/admin/cms/pages', ['admin.web_pages.edit']],
    'blog' => ['content > blog', '/admin/cms/posts', ['admin.web_pages.edit']],
    // WP-10 (decision 22a): the topics of the blog.
    'blog-topics' => ['content > blog-topics', '/admin/cms/topics', ['admin.web_pages.edit']],
    // WP-23: the health videos (AD-67) and the approval (AD-69); the topics are reached from the first one.
    'videos' => ['content > videos', '/admin/videos', ['education.reports.read']],
    'video-reviews' => ['content > video-reviews', '/admin/videos/review', ['education.doctor_videos.decide']],
    'video-reports' => ['content > video-reports', '/admin/videos/reports', ['education.reports.read']],
    'consent-texts' => ['content > consent-texts', '/admin/consent-texts', ['accounts.consent_texts.publish']],
    // WP-15: the texts of our messages, and which message went (below, with the reports).
    'message-texts' => ['content > message-texts', '/admin/message-texts', ['support.templates.edit']],
    'settings-all' => ['settings > settings-all', '/admin/settings', [
        'settings.edit', 'settings.edit_clinical', 'settings.edit_medical_lead', 'settings.edit_content',
        'admin.settings.read_money', 'admin.settings.read_history',
    ]],
    // WP-20a: the AI (AD-31).
    'ai' => ['settings > ai', '/admin/ai', ['ai.switches.change', 'ai.usage.read']],
    'roles' => ['settings > roles', '/admin/roles', ['foundation.roles.manage']],
    'staff' => ['settings > staff', '/admin/staff', ['foundation.users.lock']],
    'staff-approvals' => ['settings > staff-approvals', '/admin/staff-approvals', ['foundation.roles.manage']],
    'areas' => ['settings > areas', '/admin/areas', ['admin.areas.manage']],
    // WP-15b: who is woken by a danger word.
    'alarm-phones' => ['settings > alarm-phones', '/admin/support/alarm-phones', ['settings.edit']],
    'helplines' => ['settings > helplines', '/admin/rule-data/helplines', ['admin.clinical_rules.read']],
    'hospitals' => ['settings > hospitals', '/admin/rule-data/hospitals', ['admin.clinical_rules.read']],
    'brand' => ['settings > brand', '/admin/brand', ['admin.brand.set']],
    // WP-24: the reports, and each of them as a file.
    'reports-run' => ['reports > reports-run', '/admin/reports', ['admin.reports.run']],
    'report-files' => ['reports > report-files', '/admin/exports', ['admin.reports.export']],
    'consent-log' => ['reports > consent-log', '/admin/consent-log', ['accounts.consent_log.read']],
    'message-log' => ['reports > message-log', '/admin/message-log', ['support.message_log.read']],
    // WP-26: the services and the backups (AD-59).
    'system' => ['reports > system', '/admin/system', ['foundation.service_status.read']],
    // WP-25: what was deleted after its time (AD-58).
    'deletions' => ['reports > deletions', '/admin/deletions', ['foundation.backups.read_status']],
    // WP-25: the list of misuse (AD-24).
    'fraud' => ['reports > fraud', '/admin/fraud', ['foundation.fraud.work']],
    // WP-24b: the audit log (AD-56), and who of the office looked at recordings.
    'audit-log' => ['reports > audit-log', '/admin/audit', ['foundation.audit.read']],
    'recording-views' => ['reports > recording-views', '/admin/recording-views', ['foundation.audit.read']],
    'security' => ['security', '/admin/settings/security', ['accounts.security.manage_own']],
];

/** The groups of the first level, in menu order (CR-15, Figma 163:3225). Items hang under them; an empty group is not shown. */
const ADMIN_NAV_GROUPS = ['operations', 'clinical', 'finance', 'services', 'content', 'settings', 'reports'];

/*
 * The tree is read by Tests\Support\AdminNavTree (moved there unchanged in plan-WP-09 step 4, so the sample data test
 * reads the same tree); these three names keep the test below as it was.
 */
function adminNavParse(string $source): mixed
{
    return AdminNavTree::parse($source);
}

/** @return list<array<string, mixed>> the tree of `export const adminNav` */
function adminNavTree(): array
{
    return AdminNavTree::tree();
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return list<array{node: array<string, mixed>, path: list<string>}> every node, parents before children
 */
function adminNavWalk(array $nodes, array $path = []): array
{
    return AdminNavTree::walk($nodes, $path);
}

/** @return array<string, string> the admin_nav words of one language */
function adminNavWords(string $locale): array
{
    return json_decode((string) file_get_contents(base_path("lang/json/admin_nav/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/** The GET route of the admin panel behind $href, or null. */
function adminNavRoute(string $href): ?RoutingRoute
{
    foreach (Route::getRoutes() as $route) {
        if (in_array('GET', $route->methods(), true) && '/'.ltrim($route->uri(), '/') === $href) {
            return $route;
        }
    }

    return null;
}

/*
 * How a route guards a page, and whether an item asks exactly that, live in Tests\Support\AdminNavRules
 * (plan-WP-09 decision 46). Two forms are read: `can:<key>` (every one must be held) and `can_any:<k1>,<k2>,...`
 * (one of them is enough, the route middleware App\Core\Http\Middleware\CanAny). The rule: an item with ONE key
 * needs a route with `can:` and exactly that key; an item with more than one key (an any-of item) needs a route
 * with `can_any:` and exactly the same set of keys. Any other pairing fails. A page guarded another way (a policy
 * in the controller) is taught to AdminNavRules::routeGuard(); until then it fails here instead of passing unseen.
 */

/** A GET route under /admin/_nav-test for the guard cases below (registered in this test process only). */
function adminNavTestRoute(string $path, array $middleware): RoutingRoute
{
    return Route::get('/admin/_nav-test/'.$path, fn (): string => 'ok')->middleware($middleware);
}

it('is plain data: strings, numbers, icon names, lists and objects', function (): void {
    $tree = adminNavTree();

    expect($tree)->not->toBe([])
        ->and(adminNavParse("[{ key: 'a', icon: House, count: 3, children: [], }, // note\n]"))
        ->toBe([['key' => 'a', 'icon' => ['@name' => 'House'], 'count' => 3, 'children' => []]]);
});

it('refuses a registry that is code', function (string $source): void {
    expect(fn () => adminNavParse($source))->toThrow(RuntimeException::class, 'admin-nav.ts must stay plain data');
})->with([
    'a call' => ["[{ key: 'a', href: route('admin.home') }]"],
    'a member' => ["[{ key: 'a', href: routes.home }]"],
    'a spread' => ['[...other]'],
    'a template string' => ['[{ key: `a` }]'],
    'a double-quoted string' => ['[{ key: "a" }]'],
    'a condition' => ["[{ key: flag ? 'a' : 'b' }]"],
    'a shorthand field' => ['[{ key }]'],
    'a field twice' => ["[{ key: 'a', key: 'b' }]"],
    'an escape in a string' => ["[{ key: 'a\\'b' }]"],
    'something after the tree' => ["[{ key: 'a' }] as const"],
]);

it('gives every node a key of its own, a word in both languages, and at most three levels (CR-15)', function (): void {
    $nodes = adminNavWalk(adminNavTree());
    $keys = array_map(fn (array $entry): string => (string) $entry['node']['key'], $nodes);
    $english = adminNavWords('en');
    $bangla = adminNavWords('bn');

    expect($keys)->toBe(array_values(array_unique($keys)));

    foreach ($nodes as ['node' => $node, 'path' => $path]) {
        $where = implode(' > ', $path);
        expect(array_diff(array_keys($node), ['key', 'labelKey', 'icon', 'href', 'permissions', 'count', 'children']))->toBe([], "{$where}: unknown field")
            ->and($node['key'] ?? null)->toMatch('/\A[a-z][a-z0-9-]*\z/', "{$where}: key")
            ->and($node['labelKey'] ?? '')->toStartWith('admin_nav.', "{$where}: the words of the admin menu live in admin_nav")
            ->and($english[$node['labelKey']] ?? '')->not->toBe('', "{$where}: English word")
            ->and($bangla[$node['labelKey']] ?? '')->not->toBe('', "{$where}: Bangla word")
            ->and(count($path))->toBeLessThanOrEqual(3, "{$where}: deeper than group > item > sub-item");
        if (count($path) === 1) {
            expect($node['icon']['@name'] ?? '')->toMatch('/\A[A-Z][A-Za-z0-9]*\z/', "{$where}: a first-level node has an icon (the folded rail shows it)");
        }
    }
});

it('has the same words in both languages, and no em dash', function (): void {
    $english = adminNavWords('en');
    $bangla = adminNavWords('bn');

    expect(array_keys($bangla))->toBe(array_keys($english));
    foreach ([...$english, ...$bangla] as $text) {
        // The dash is written as an escape, so this file holds none itself (repo rule: no em dash anywhere).
        expect($text)->toBeString()->not->toBe('')->not->toContain("\u{2014}");
    }
    foreach (array_keys($english) as $key) {
        expect($key)->toStartWith('admin_nav.');
    }
});

it('keeps the old nav.admin words out of the nav namespace: they moved', function (): void {
    foreach (['en', 'bn'] as $locale) {
        $nav = json_decode((string) file_get_contents(base_path("lang/json/nav/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

        expect(array_values(array_filter(array_keys($nav), fn (string $key): bool => str_starts_with($key, 'nav.admin.'))))->toBe([]);
    }
});

it('is a page with a route and keys, or a group with children: never both, never neither', function (): void {
    foreach (adminNavWalk(adminNavTree()) as ['node' => $node, 'path' => $path]) {
        $where = implode(' > ', $path);
        if (array_key_exists('children', $node)) {
            expect(array_key_exists('href', $node))->toBeFalse("{$where}: a group opens and folds, it is not a page")
                ->and(array_key_exists('permissions', $node))->toBeFalse("{$where}: a group shows when one of its items shows");
        } else {
            expect($node['href'] ?? '')->toMatch('#\A/(admin(/[a-z0-9-]+)*|hw)\z#', "{$where}: an item opens an admin page")
                ->and($node['permissions'] ?? [])->not->toBe([], "{$where}: an item with no permission key would show to everyone");
        }
    }
});

it('points every item at a page of the admin panel that exists, and asks exactly what that page asks', function (): void {
    $catalogue = array_column(PermissionCatalogueSeeder::matrix(), 'key');

    foreach (adminNavWalk(adminNavTree()) as ['node' => $node, 'path' => $path]) {
        if (array_key_exists('children', $node)) {
            continue;
        }
        $where = implode(' > ', $path);
        $route = adminNavRoute($node['href']);
        expect($route)->not->toBeNull("{$where}: no GET route for {$node['href']}");

        $middleware = $route->gatherMiddleware();
        expect(in_array('auth', $middleware, true))->toBeTrue("{$where}: the page is not behind sign-in")
            ->and(in_array('surface:admin', $middleware, true))->toBeTrue("{$where}: the page is not on the admin surface");

        foreach ($node['permissions'] as $key) {
            expect(in_array($key, $catalogue, true))->toBeTrue("{$where}: {$key} is not in the permission catalogue");
        }
        // A person who holds only one of the item's keys sees the item. The page must then let that person in.
        expect(AdminNavRules::guardProblem($node['permissions'], AdminNavRules::routeGuard($route)))->toBeNull($where);
    }
});

it('reads both route guards and says which form it read', function (): void {
    expect(AdminNavRules::routeGuard(adminNavTestRoute('one', ['auth', 'can:admin.areas.manage'])))
        ->toBe(['form' => 'can', 'keys' => ['admin.areas.manage']])
        ->and(AdminNavRules::routeGuard(adminNavTestRoute('any', ['auth', 'can_any:settings.edit,admin.settings.read_money'])))
        ->toBe(['form' => 'can_any', 'keys' => ['settings.edit', 'admin.settings.read_money']])
        ->and(AdminNavRules::routeGuard(adminNavTestRoute('both', ['can:settings.edit', 'can_any:settings.edit,settings.edit_content'])))
        ->toBe(['form' => 'mixed', 'keys' => ['settings.edit', 'settings.edit', 'settings.edit_content']])
        ->and(AdminNavRules::routeGuard(adminNavTestRoute('none', ['auth'])))
        ->toBe(['form' => null, 'keys' => []]);
});

it('lets an item ask what its route asks: one key with can:, an any-of list with can_any: of the same set', function (array $itemKeys, array $guard): void {
    expect(AdminNavRules::guardProblem($itemKeys, $guard))->toBeNull();
})->with([
    'one key, can: with that key' => [['admin.areas.manage'], ['form' => 'can', 'keys' => ['admin.areas.manage']]],
    'two keys, can_any: with the same two' => [['settings.edit', 'settings.edit_content'], ['form' => 'can_any', 'keys' => ['settings.edit', 'settings.edit_content']]],
    'three keys, can_any: with the same three in another order' => [['a.b.c', 'd.e.f', 'g.h.i'], ['form' => 'can_any', 'keys' => ['g.h.i', 'a.b.c', 'd.e.f']]],
]);

it('refuses an item that asks other than its route asks (decision 46: the two failing shapes and their neighbours)', function (array $itemKeys, array $guard): void {
    expect(AdminNavRules::guardProblem($itemKeys, $guard))->toBeString()->not->toBe('');
})->with([
    'an item with two keys on a route with a plain can:' => [['settings.edit', 'settings.edit_content'], ['form' => 'can', 'keys' => ['settings.edit']]],
    'an item with two keys on a route that asks for both with can:' => [['settings.edit', 'settings.edit_content'], ['form' => 'can', 'keys' => ['settings.edit', 'settings.edit_content']]],
    'an item with one key on a route with can_any:' => [['settings.edit'], ['form' => 'can_any', 'keys' => ['settings.edit', 'settings.edit_content']]],
    'an item with one key on a route with can_any: of that key alone' => [['settings.edit'], ['form' => 'can_any', 'keys' => ['settings.edit']]],
    'an any-of item on a can_any: route with one key more' => [['settings.edit', 'settings.edit_content'], ['form' => 'can_any', 'keys' => ['settings.edit', 'settings.edit_content', 'settings.edit_clinical']]],
    'an any-of item on a can_any: route with one key less' => [['settings.edit', 'settings.edit_content', 'settings.edit_clinical'], ['form' => 'can_any', 'keys' => ['settings.edit', 'settings.edit_content']]],
    'an any-of item that names one key twice' => [['settings.edit', 'settings.edit'], ['form' => 'can_any', 'keys' => ['settings.edit']]],
    'a single-key item on a route with can: of another key' => [['settings.edit'], ['form' => 'can', 'keys' => ['admin.brand.set']]],
    'a route with both forms' => [['settings.edit'], ['form' => 'mixed', 'keys' => ['settings.edit', 'settings.edit']]],
    'a route with no guard this test can read' => [['settings.edit'], ['form' => null, 'keys' => []]],
]);

it('has nothing after the list and no second use of the name adminNav (finding E-1)', function (): void {
    expect(AdminNavRules::trailProblems((string) file_get_contents(base_path(ADMIN_NAV_FILE))))->toBe([]);
});

it('refuses code after the list or a second use of the name adminNav (finding E-1)', function (string $tail, string $head): void {
    $source = (string) file_get_contents(base_path(ADMIN_NAV_FILE));
    $planted = str_replace("import {\n", $head."import {\n", $source).$tail;

    expect($planted)->not->toBe($source)
        ->and(AdminNavRules::trailProblems($planted))->not->toBe([]);
})->with([
    'an item pushed after the list' => ["adminNav.push({ key: 'roles', labelKey: 'admin_nav.home', href: '/admin', permissions: ['foundation.menus.read_own'] });\n", ''],
    'an item pushed by index after the list' => ["adminNav[9] = { key: 'x', labelKey: 'admin_nav.home', href: '/admin', permissions: ['foundation.menus.read_own'] };\n", ''],
    'a statement after the list that does not name it' => ["export const other = 1;\n", ''],
    'a block comment after the list' => ["/* note */\n", ''],
    'the name used before the list' => ['', "// adminNav is changed below\n"],
    'a default export of the list' => ["export default adminNav;\n", ''],
]);

it('allows white space and line comments after the list', function (): void {
    $source = (string) file_get_contents(base_path(ADMIN_NAV_FILE));

    expect(AdminNavRules::trailProblems($source."\n// the end of the menu\n\n"))->toBe([]);
});

it('lists exactly the pages of the work packages built so far, in menu order', function (): void {
    $leaves = [];
    foreach (adminNavWalk(adminNavTree()) as ['node' => $node, 'path' => $path]) {
        if (! array_key_exists('children', $node)) {
            $leaves[$node['key']] = [implode(' > ', $path), $node['href'], $node['permissions']];
        }
    }

    expect($leaves)->toBe(ADMIN_NAV_LEAVES);
});

it('has the first-level groups of CR-15, each ready for items', function (): void {
    $groups = array_values(array_filter(adminNavTree(), fn (array $node): bool => array_key_exists('children', $node)));

    expect(array_column($groups, 'key'))->toBe(ADMIN_NAV_GROUPS)
        ->and(array_column(adminNavTree(), 'key'))->toBe(['home', ...ADMIN_NAV_GROUPS, 'security']);
});

it('has the words of the two ported items in both languages, loaded like every other namespace', function (): void {
    app()->setLocale('en');
    expect(__('admin_nav.home'))->toBe('Home')
        ->and(__('admin_nav.security'))->toBe('Security');
    app()->setLocale('bn');
    expect(__('admin_nav.home'))->toBe('হোম')
        ->and(__('admin_nav.security'))->toBe('নিরাপত্তা');
});

it('calls each WP-08 item by the title of its page (plan-WP-08, Files, Web)', function (): void {
    $titles = [
        'admin_nav.patient_lookup' => 'accounts.admin.lookup.title', 'admin_nav.data_requests' => 'accounts.admin.requests.title',
        'admin_nav.legal_holds' => 'accounts.admin.holds.title', 'admin_nav.consent_texts' => 'accounts.admin.texts.title',
        'admin_nav.consent_log' => 'accounts.admin.log.title', 'admin_nav.phone_moves' => 'accounts.admin.moves.title',
    ];
    foreach (['en', 'bn'] as $locale) {
        foreach ($titles as $item => $title) {
            expect(trans($item, [], $locale))->toBe(trans($title, [], $locale), "{$item} {$locale}");
        }
    }
});

it('has the words of the WP-09 items in both languages, with the glossary words (plan-WP-09 glossary)', function (): void {
    $words = [
        'admin_nav.roles' => ['Roles', 'দায়িত্ব'],
        'admin_nav.settings_all' => ['All settings', 'সব সেটিংস'],
        'admin_nav.staff_approvals' => ['Waiting approvals', 'অনুমোদনের অপেক্ষায়'],
    ];
    foreach ($words as $key => [$english, $bangla]) {
        app()->setLocale('en');
        expect(__($key))->toBe($english);
        app()->setLocale('bn');
        expect(__($key))->toBe($bangla);
    }
});
