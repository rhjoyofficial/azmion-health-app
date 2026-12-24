<?php

declare(strict_types=1);

use App\Modules\Vault\Support\VaultItemKind;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\VaultPagesContract;

/*
 * plan-WP-18 decision 60: `types/vault-pages.d.ts` is the props contract of the WP-18a pages, and the schemas VaultItem,
 * VaultItemPage and VaultShare of openapi/openapi.yaml are the field lists of VaultItemResource and ShareResource. Both are
 * read by a fresh reviewer for privacy before a controller or a page is built. No HTTP here: this test holds the two files to
 * what was reviewed. The lists below repeat every field on purpose, so a new one cannot come in without a change here.
 */

/** The 9 pages of WP-18a and their types. The pages of 18b (values, one value's history, an alert) come with 18b. */
const VPC_PAGES = [
    'patient/vault/index' => 'VaultIndexPageProps',
    'patient/vault/item' => 'VaultItemPageProps',
    'patient/vault/add' => 'VaultAddPageProps',
    'patient/vault/timeline' => 'VaultTimelinePageProps',
    'patient/vault/shares' => 'VaultSharesPageProps',
    'patient/vault/share-new' => 'VaultShareNewPageProps',
    'console/shared-records/index' => 'SharedRecordsIndexPageProps',
    'console/shared-records/person' => 'SharedPersonPageProps',
    'console/shared-records/item' => 'SharedItemPageProps',
];

/** Every type of the file and its fields; `?` = absent for a reader who may not have it. */
const VPC_FIELDS = [
    'SignedPage' => ['page', 'width', 'height', 'url'],
    'VaultItemRow' => ['kind', 'title', 'occurredOn', 'pageCount', 'url'],
    'VaultShareLine' => ['doctorsNow', 'lastSharedAt'],
    'VaultIndexOwnSide' => ['shareLine', 'sharesUrl'],
    'VaultIndexPageProps' => ['personName', 'items', 'addUrl', 'timelineUrl', 'own?'],
    'ItemOriginal' => ['url'],
    'ItemDuplicate' => ['title', 'url'],
    'ItemChange' => ['version', 'updateUrl', 'deleteUrl'],
    'ItemHide' => ['itemId', 'hideUrl', 'showAgainUrl'],
    'VaultItemOwnSide' => ['uploadedByName', 'original', 'duplicateOf', 'change', 'hide', 'shareUrl', 'stepUp', 'problem'],
    'VaultItemPageProps' => ['personName', 'kind', 'title', 'occurredOn', 'pages', 'linkMinutes', 'mayDownload', 'backUrl', 'own?'],
    'UploadRules' => ['accept', 'originalMb', 'targetBytes', 'minEdgePx', 'maxPages', 'pdfOriginalMb'],
    'VaultAddPageProps' => ['personName', 'rules', 'openUrl', 'saveUrl', 'backUrl'],
    'UploadOpened' => ['uploadId', 'pagesUrl', 'originalUrl', 'abandonUrl'],
    'TimelineRow' => ['kind', 'title', 'occurredOn', 'url'],
    'VaultTimelinePageProps' => ['personName', 'entries', 'backUrl'],
    'ShareWindow' => ['presetHours', 'maxHours'],
    'LiveSharePaper' => ['title', 'stopUrl', 'extendUrl'],
    'LiveShareRow' => ['doctorName', 'endsAt', 'papers', 'stopAllUrl'],
    'EndedShareRow' => ['doctorName', 'titles', 'sharedByName', 'startedAt', 'endedAt'],
    'VaultSharesPageProps' => ['personName', 'live', 'ended', 'shareWindow', 'newUrl', 'backUrl'],
    'ShareableItemRow' => ['id', 'kind', 'title', 'occurredOn'],
    'ShareableDoctorRow' => ['id', 'name', 'bmdcNumber'],
    'VaultShareNewPageProps' => ['personName', 'chosen', 'items', 'maxItems', 'shareWindow', 'searchUrl', 'shareUrl', 'backUrl'],
    'SharedPersonRow' => ['name', 'itemCount', 'endsAt', 'url'],
    'SharedRecordsIndexPageProps' => ['people'],
    'SharedItemRow' => ['kind', 'title', 'occurredOn', 'pageCount', 'url'],
    'SharedPersonPageProps' => ['personName', 'items', 'backUrl'],
    'SharedItemPageProps' => ['personName', 'kind', 'title', 'occurredOn', 'pages', 'linkMinutes', 'backUrl'],
];

/** The API fields; `?` = not required. A name after a dot is a field of the object before it. */
const VPC_SCHEMAS = [
    'VaultItem' => [
        'id', 'kind', 'title', 'occurred_on', 'page_count', 'pages?', 'may_download?', 'source?', 'uploaded_by?',
        'original?', 'original.url', 'duplicate_of?', 'duplicate_of.id', 'duplicate_of.title', 'hidden_rule_id?',
    ],
    'VaultItemPage' => ['page', 'width', 'height', 'url'],
    'VaultShare' => ['id', 'doctor_name', 'item_title', 'ends_at', 'started_at?', 'ended_at?', 'shared_by?'],
];

/** Parts of a field name that no page and no answer of 18a may have, on either side. */
const VPC_NEVER = ['phone', 'mobile', 'file', 'hash', 'storage', 'personid', 'person_id', 'userid', 'user_id', 'grantid', 'email', 'nid', 'value', 'danger'];

/** What a doctor is never told: that something is hidden, that an original PDF exists, who else is involved, that a picture can be saved. */
const VPC_NEVER_CONSOLE = ['own', 'hid', 'original', 'duplicate', 'upload', 'sharedby', 'download', 'source', 'version', 'timeline', 'change', 'delete'];

/** @return list<string> every type name that $typeName reaches in the page file, itself first */
function vpcReached(string $typeName): array
{
    $types = VaultPagesContract::types();
    $reached = [];
    $queue = [$typeName];
    while ($queue !== []) {
        $owner = (string) array_shift($queue);
        if (in_array($owner, $reached, true)) {
            continue;
        }
        $reached[] = $owner;
        foreach (VaultPagesContract::fields($owner) as $type) {
            preg_match_all('/\b[A-Z]\w*\b/', (string) preg_replace("/'[^']*'/", '', $type), $names);
            array_push($queue, ...array_values(array_intersect($names[0], $types)));
        }
    }

    return $reached;
}

/** @return array<string, mixed> one schema of openapi/openapi.yaml */
function vpcSchema(string $name): array
{
    static $schemas = null;
    $schemas ??= Yaml::parseFile(base_path('openapi/openapi.yaml'))['components']['schemas'];

    return $schemas[$name] ?? throw new RuntimeException("openapi.yaml has no schema {$name}");
}

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, array<string, mixed>> field path (`?` = not required) => its schema
 */
function vpcSchemaFields(array $schema, string $prefix = ''): array
{
    $fields = [];
    foreach ($schema['properties'] ?? [] as $name => $field) {
        $fields[$prefix.$name.(in_array($name, $schema['required'] ?? [], true) ? '' : '?')] = $field;
        $fields += vpcSchemaFields($field, "{$prefix}{$name}.");
    }

    return $fields;
}

it('lists exactly the 9 pages of WP-18a', function (): void {
    expect(VaultPagesContract::components())->toEqualCanonicalizing(VPC_PAGES)
        ->and(array_keys(VaultPagesContract::components()))->toEqualCanonicalizing(array_keys(VPC_PAGES));
});

it('has exactly the fields that were reviewed, type by type', function (): void {
    $found = [];
    foreach (VaultPagesContract::types() as $type) {
        $found[$type] = array_keys(VaultPagesContract::fields($type));
    }
    ksort($found);
    $reviewed = VPC_FIELDS;
    ksort($reviewed);

    expect($found)->toBe($reviewed);
});

it('uses no type name that the files of the reader do not declare, and no type that no page or answer uses', function (): void {
    $source = implode("\n", array_map(fn (string $file): string => (string) file_get_contents(resource_path("js/{$file}")), VaultPagesContract::FILES));
    preg_match_all('/export\s+type\s+(\w+)/', $source, $declared);
    $unknown = [];
    foreach (VaultPagesContract::types() as $owner) {
        foreach (VaultPagesContract::fields($owner) as $field => $type) {
            preg_match_all('/\b[A-Z]\w*\b/', (string) preg_replace("/'[^']*'/", '', $type), $names);
            foreach (array_diff($names[0], $declared[1]) as $name) {
                $unknown[] = "{$owner}.{$field}: {$name}";
            }
            // An object spelled out inside a field would have no line of its own in the table above.
            if (str_contains($type, '{')) {
                $unknown[] = "{$owner}.{$field}: an unnamed object";
            }
        }
    }
    // UploadOpened and ShareableDoctorRow are the two JSON answers the pages read.
    $used = array_merge(...array_map(vpcReached(...), [...array_values(VPC_PAGES), 'UploadOpened', 'ShareableDoctorRow']));

    expect($unknown)->toBe([])
        ->and(array_values(array_diff(VaultPagesContract::types(), $used)))->toBe([]);
});

it('says for every field why the page needs it, who sees it, and on what basis', function (): void {
    $silent = [];
    foreach (VaultPagesContract::types() as $type) {
        preg_match('/^export type '.$type.' = \{(.*?)^\};/ms', VaultPagesContract::source(), $body);
        foreach (array_keys(VaultPagesContract::fields($type)) as $field) {
            $comment = preg_match('#/\*\*((?:(?!\*/).)*)\*/\s*'.preg_quote($field, '#').':#s', $body[1] ?? '', $match) === 1 ? $match[1] : '';
            foreach (['Why:', 'Who:', 'Basis:'] as $word) {
                if (! str_contains($comment, $word)) {
                    $silent[] = "{$type}.{$field} {$word}";
                }
            }
        }
    }

    expect($silent)->toBe([]);
});

it('names no phone, no file, no person, login or grant id, and no measured value', function (): void {
    $wrong = [];
    foreach (VaultPagesContract::types() as $type) {
        foreach (array_keys(VaultPagesContract::fields($type)) as $field) {
            foreach (VPC_NEVER as $part) {
                if (str_contains(strtolower($field), $part)) {
                    $wrong[] = "{$type}.{$field}";
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('tells a doctor nothing about hiding, an original PDF, other people or saving', function (): void {
    $wrong = [];
    foreach (array_filter(VPC_PAGES, fn (string $page): bool => str_starts_with($page, 'console/'), ARRAY_FILTER_USE_KEY) as $page) {
        foreach (vpcReached($page) as $type) {
            foreach (array_keys(VaultPagesContract::fields($type)) as $field) {
                // A field that may be absent would itself be the hint: its presence differs from paper to paper.
                if (str_ends_with($field, '?')) {
                    $wrong[] = "{$type}.{$field} may be absent";
                }
                foreach (VPC_NEVER_CONSOLE as $part) {
                    if (str_contains(strtolower($field), $part)) {
                        $wrong[] = "{$type}.{$field}";
                    }
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps everything for the own side in the one group `own`, which is absent for every other reader', function (): void {
    $forAll = ['personName' => 'Rahima Begum', 'kind' => 'report', 'title' => 'Blood test', 'occurredOn' => '2026-12-01',
        'pages' => [['page' => 1, 'width' => 1400, 'height' => 2000, 'url' => '/app/vault/files/f1?expires=1&signature=s']],
        'linkMinutes' => 5, 'mayDownload' => true, 'backUrl' => '/app/people/p1/vault'];
    $own = ['uploadedByName' => null, 'original' => ['url' => null], 'duplicateOf' => null,
        'change' => ['version' => '1', 'updateUrl' => '/u', 'deleteUrl' => '/d'],
        'hide' => ['itemId' => 'i1', 'hideUrl' => '/h', 'showAgainUrl' => null], 'shareUrl' => '/s',
        'stepUp' => ['url' => '/step-up', 'method' => 'pin', 'minutes' => 10], 'problem' => null];
    $page = 'patient/vault/item';

    expect(VaultPagesContract::mismatches($page, $forAll))->toBe([])
        ->and(VaultPagesContract::mismatches($page, [...$forAll, 'own' => $own]))->toBe([])
        ->and(VaultPagesContract::mismatches($page, [...$forAll, 'original' => ['url' => '/o']]))->toBe(['VaultItemPageProps: extra original'])
        ->and(VaultPagesContract::mismatches($page, [...$forAll, 'own' => array_diff_key($own, ['hide' => 1])]))->toBe(['VaultItemPageProps.own: missing hide'])
        ->and(VaultPagesContract::mismatches($page, [...$forAll, 'pages' => [[...$forAll['pages'][0], 'fileId' => 'f1']]]))->toBe(['VaultItemPageProps.pages[0]: extra fileId'])
        ->and(VaultPagesContract::mismatches('patient/vault/index', ['personName' => 'Rahima Begum']))->toContain('VaultIndexPageProps: missing items');
});

it('reads the rows of a cursor list, down to the last field', function (): void {
    $row = ['name' => 'Rahima Begum', 'itemCount' => 2, 'endsAt' => '2027-01-16T06:00:00Z', 'url' => '/console/shared-records/p1'];
    $props = fn (array $row): array => ['people' => ['data' => [$row], 'meta' => ['limit' => 20, 'has_more' => false, 'next_cursor' => null], 'links' => []]];

    expect(VaultPagesContract::mismatches('console/shared-records/index', $props($row)))->toBe([])
        ->and(VaultPagesContract::mismatches('console/shared-records/index', $props([...$row, 'hiddenCount' => 1])))
        ->toBe(['SharedRecordsIndexPageProps.people.data[0]: extra hiddenCount']);
});

it('gives the apps the reviewed fields, each with a word on who gets it, and no others', function (): void {
    $wrong = [];
    foreach (VPC_SCHEMAS as $name => $reviewed) {
        $schema = vpcSchema($name);
        $fields = vpcSchemaFields($schema);
        expect(array_keys($fields))->toEqualCanonicalizing($reviewed)
            ->and($schema['additionalProperties'] ?? null)->toBeFalse();
        foreach ($fields as $path => $field) {
            if (! str_contains((string) ($field['description'] ?? ''), 'Who:')) {
                $wrong[] = "{$name}.{$path} does not say who gets it";
            }
            if (isset($field['properties']) && ($field['additionalProperties'] ?? null) !== false) {
                $wrong[] = "{$name}.{$path} is open to other fields";
            }
            foreach (VPC_NEVER as $part) {
                if (str_contains($path, $part)) {
                    $wrong[] = "{$name}.{$path} has a forbidden name";
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('names the same kinds of paper as the code, in the types and in the API', function (): void {
    $kinds = array_column(VaultItemKind::cases(), 'value');
    preg_match('/export type VaultItemKind =(.*?);/s', VaultPagesContract::source(), $all);
    preg_match('/export type UploadKind =(.*?);/s', VaultPagesContract::source(), $choices);
    preg_match_all("/'(\w+)'/", $all[1] ?? '', $all);
    preg_match_all("/'(\w+)'/", $choices[1] ?? '', $choices);

    expect($all[1])->toEqualCanonicalizing($kinds)
        ->and($choices[1])->toEqualCanonicalizing(array_column(VaultItemKind::choices(), 'value'))
        ->and(vpcSchema('VaultItem')['properties']['kind']['enum'])->toEqualCanonicalizing($kinds);
});
