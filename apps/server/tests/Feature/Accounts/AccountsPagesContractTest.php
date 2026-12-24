<?php

declare(strict_types=1);

use Tests\Support\AccountsPagesContract;
use Tests\Support\AdminPagesContract;
use Tests\Support\PagesContract;

/*
 * plan-WP-08 Files, Web: `types/accounts-pages.d.ts` is the props contract of the WP-08 patient and website pages
 * (written by the lead in step 1; group E builds the pages against it, step 4 checks every rendered page against it),
 * and the WP-08 admin pages are declared in `types/admin-pages.d.ts` (MODIFIED, Interfaces 7) so AdminPagesContract
 * checks them. No HTTP here: the two maps list exactly the WP-08 page files on disk, and the reader reads every type
 * they name down to the last nested name. A misspelt or foreign type name would leave its keys unchecked by the
 * reader, so a name the reader's files do not declare is a contract bug.
 */

/** The 19 WP-08 patient and website pages (Files, Web). */
const APC_PATIENT_PAGES = [
    'patient/account/profile', 'patient/account/family', 'patient/account/family-member',
    'patient/account/add-dependant', 'patient/account/invite-adult', 'patient/account/invitations',
    'patient/account/caregivers', 'patient/account/caregiver-link', 'patient/account/sharing',
    'patient/account/access-log', 'patient/account/consents', 'patient/account/consent-renew-person',
    'patient/account/data-rights', 'patient/account/own-account', 'patient/account/own-account-stay', 'patient/account/preferences',
    'patient/auth/keep-account', 'patient/auth/lost-number', 'website/number-move-object',
];

/** The 9 WP-08 admin pages (Files, Web). */
const APC_ADMIN_PAGES = [
    'admin/accounts/lookup', 'admin/accounts/phone-moves', 'admin/accounts/phone-move', 'admin/data-rights/index',
    'admin/data-rights/show', 'admin/consent-texts/index', 'admin/consent-texts/edit', 'admin/consent-log',
    'admin/legal-holds',
];

/** The files AdminPagesContract reads (its reader() list), for the name walk below. */
const APC_ADMIN_FILES = ['types/admin-pages.d.ts', 'kit/data/list-query.ts', 'kit/data/audit-trail.tsx'];

/** TypeScript names a member type may use that no contract file declares (PagesContract's header names them). */
const APC_TS_BUILTINS = ['Record', 'Partial', 'Pick'];

/** @return list<string> the page components that match $pattern under resources/js/pages, tests left out */
function apcPagesOnDisk(string $pattern): array
{
    $root = resource_path('js/pages/');
    $found = [];
    foreach (glob($root.$pattern) ?: [] as $path) {
        if (! str_ends_with($path, '.test.tsx')) {
            $found[] = substr($path, strlen($root), -strlen('.tsx'));
        }
    }

    return $found;
}

/**
 * Walks $typeName and every named type it uses, as the reader over $files reads them, and lists each name that the
 * files do not declare (`export type Name =`), as "Owner.member: Name". A declared name that is not an object type
 * (a union of strings) is fine: the reader treats it as a scalar. A type parameter of the owner is fine too.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
function apcUnknownNames(array $files, string $typeName): array
{
    $reader = new PagesContract($files);
    $declared = [];
    foreach ($files as $file) {
        $source = (string) file_get_contents(resource_path('js/'.$file));
        preg_match_all('/export\s+type\s+(\w+)(?:<([\w\s,]+)>)?\s*=/', $source, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $declared[$match[1]] ??= isset($match[2]) ? array_map('trim', explode(',', $match[2])) : [];
        }
    }

    $unknown = [];
    $seen = [];
    $queue = [$typeName];
    while ($queue !== []) {
        $owner = (string) array_shift($queue);
        if (isset($seen[$owner])) {
            continue;
        }
        $seen[$owner] = true;
        try {
            $members = $reader->membersOf($owner);
        } catch (RuntimeException) {
            // A declared name that is not an object type: a scalar to the reader.
            continue;
        }
        foreach ($members as $member => [, $type]) {
            preg_match_all('/\b[A-Z]\w*\b/', (string) preg_replace("/'[^']*'/", "''", $type), $names);
            foreach ($names[0] as $name) {
                if (in_array($name, APC_TS_BUILTINS, true) || in_array($name, $declared[$owner] ?? [], true)) {
                    continue;
                }
                if (! array_key_exists($name, $declared)) {
                    $unknown[] = "{$owner}.{$member}: {$name}";

                    continue;
                }
                $queue[] = $name;
            }
        }
    }

    return $unknown;
}

it('lists exactly the 19 WP-08 patient and website pages, each a page file on disk', function (): void {
    expect(array_keys(AccountsPagesContract::components()))->toEqualCanonicalizing(APC_PATIENT_PAGES)
        ->and(apcPagesOnDisk('patient/account/*.tsx'))->toEqualCanonicalizing(
            array_values(array_filter(APC_PATIENT_PAGES, fn (string $page): bool => str_starts_with($page, 'patient/account/'))),
        );
    foreach (APC_PATIENT_PAGES as $component) {
        expect(is_file(resource_path("js/pages/{$component}.tsx")))->toBeTrue("no page file for {$component}");
    }
});

it('reads every patient and website page type, and every name they use is declared in the files the reader reads', function (): void {
    foreach (AccountsPagesContract::components() as $component => $type) {
        expect(str_ends_with($type, 'PageProps'))->toBeTrue("{$component} names {$type}")
            ->and(AccountsPagesContract::mismatches($component, []))->toBeArray();
    }

    expect(apcUnknownNames(AccountsPagesContract::FILES, 'AccountsPageComponents'))->toBe([]);
});

it('rejects a missing, an extra or a nested key through the accounts reader', function (): void {
    expect(AccountsPagesContract::typeMismatches('NumberMoveObjectPageProps', [
        'state' => 'confirm',
        'actions' => ['confirm' => null],
        'extra' => 1,
    ]))->toContain(
        'NumberMoveObjectPageProps.actions: missing home',
        'NumberMoveObjectPageProps: extra extra',
    )
        ->and(AccountsPagesContract::declares('patient/account/sharing', 'problem'))->toBeTrue();
});

it('makes the decision 48 field groups optional on a person seen by another reader, and required on the own profile', function (): void {
    $displayOnly = ['personId' => 'p-1', 'name' => 'Sample Rahim', 'age' => 70, 'sex' => 'male'];

    // A caregiver with only `profile` gets the display identity and nothing else: a whole answer, not a broken one.
    expect(AccountsPagesContract::typeMismatches('PersonView', $displayOnly))->toBe([])
        ->and(AccountsPagesContract::typeMismatches('PersonView', array_diff_key($displayOnly, ['name' => 1])))
        ->toContain('PersonView: missing name')
        ->and(AccountsPagesContract::typeMismatches('PersonView', [...$displayOnly, 'phone' => '01712345678']))
        ->toContain('PersonView: extra phone')
        // The own profile always carries every group (own reads all, decision 48).
        ->and(AccountsPagesContract::typeMismatches('OwnProfile', $displayOnly))
        ->toContain('OwnProfile: missing birthDate');
});

it('lists the 9 WP-08 admin pages in AdminPageComponents, each a page file on disk and readable', function (): void {
    $components = AdminPagesContract::components();
    $onDisk = [
        ...apcPagesOnDisk('admin/accounts/*.tsx'), ...apcPagesOnDisk('admin/consent-texts/*.tsx'),
        ...apcPagesOnDisk('admin/data-rights/*.tsx'), ...apcPagesOnDisk('admin/consent-log.tsx'),
        ...apcPagesOnDisk('admin/legal-holds.tsx'),
    ];

    expect($onDisk)->toEqualCanonicalizing(APC_ADMIN_PAGES)
        ->and(array_values(array_intersect(array_keys($components), APC_ADMIN_PAGES)))->toEqualCanonicalizing(APC_ADMIN_PAGES);
    foreach (APC_ADMIN_PAGES as $component) {
        expect(is_file(resource_path("js/pages/{$component}.tsx")))->toBeTrue("no page file for {$component}")
            ->and(str_ends_with($components[$component], 'PageProps'))->toBeTrue("{$component} names {$components[$component]}")
            ->and(AdminPagesContract::mismatches($component, []))->toBeArray()
            ->and(apcUnknownNames(APC_ADMIN_FILES, $components[$component]))->toBe([]);
    }
});

it('adds the history types data_request and account to the record history page (Interfaces 7)', function (): void {
    $source = (string) file_get_contents(resource_path('js/types/admin-pages.d.ts'));

    expect(preg_match('/export type RecordHistoryPageProps = \\{\\s*subject: \\{\\s*type:([^;]*);/s', $source, $match))->toBe(1)
        ->and($match[1] ?? '')->toContain("'data_request'")->toContain("'account'")
        ->and($match[1] ?? '')->toContain("'role'")->toContain("'cms_entry'");
});
