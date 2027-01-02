<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\VaultItemKind;
use Illuminate\Http\Request;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\PagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;

/*
 * plan-WP-18 decision 60: `types/vault-pages.d.ts` is the props contract of the WP-18 pages, and the schemas below of
 * openapi/openapi.yaml are the field lists of the API answers. Both files are read by a fresh reviewer for privacy before a
 * controller or a page is built, and this test holds them to what was reviewed. The tables repeat every field WITH its type
 * on purpose: a new field, a null that was not there, or a plain value that became an object needs a change here.
 */

/** The 9 pages of WP-18a and the 5 of 18b, with their types. */
const VPC_PAGES = [
    'patient/vault/index' => 'VaultIndexPageProps',
    'patient/vault/item' => 'VaultItemPageProps',
    'patient/vault/add' => 'VaultAddPageProps',
    'patient/vault/timeline' => 'VaultTimelinePageProps',
    'patient/vault/shares' => 'VaultSharesPageProps',
    'patient/vault/share-new' => 'VaultShareNewPageProps',
    'patient/vault/values' => 'VaultValuesPageProps',
    'patient/vault/value-history' => 'VaultValueHistoryPageProps',
    'patient/vault/alert' => 'VaultAlertPageProps',
    'console/shared-records/index' => 'SharedRecordsIndexPageProps',
    'console/shared-records/person' => 'SharedPersonPageProps',
    'console/shared-records/item' => 'SharedItemPageProps',
    'console/critical-alerts/index' => 'DutyAlertsPageProps',
    'console/critical-alerts/show' => 'DutyAlertPageProps',
];

/** The JSON answers the pages read. */
const VPC_ANSWERS = ['UploadOpened', 'UploadPageKept', 'UploadOriginalKept', 'ShareableDoctors', 'DoctorReads', 'DutyAlertNumber'];

/** Every type of the file: field (`?` = absent for a reader who may not have it) => type. */
const VPC_FIELDS = [
    'VaultListLinks' => ['next' => 'string | null'],
    'VaultList' => ['data' => 'T[]', 'meta' => 'CursorMeta', 'links' => 'VaultListLinks'],
    'SignedPage' => ['page' => 'number', 'width' => 'number', 'height' => 'number', 'url' => 'string'],
    'VaultItemRow' => ['kind' => 'VaultItemKind', 'title' => 'string', 'occurredOn' => 'string', 'pageCount' => 'number', 'url' => 'string'],
    'VaultShareLine' => ['doctorsNow' => 'number', 'lastSharedAt' => 'string | null'],
    'VaultIndexOwnSide' => ['shareLine' => 'VaultShareLine | null', 'sharesUrl' => 'string', 'withdrawn' => 'WithdrawnPaper[]'],
    // Reports that a lab took back after a doctor had read them (plan-WP-22 decision 17).
    'WithdrawnPaper' => ['title' => 'string', 'lab' => 'string | null', 'withdrawnAt' => 'string'],
    'WithdrawnFromDoctor' => ['title' => 'string', 'lab' => 'string', 'withdrawnAt' => 'string', 'person' => 'string'],
    'VaultIndexPageProps' => [
        'personName' => 'string', 'barName' => 'string | null', 'items' => 'VaultList<VaultItemRow>', 'addUrl' => 'string | null', 'timelineUrl' => 'string',
        'valuesUrl' => 'string', 'alertUrl' => 'string | null', 'familyUrl' => 'string | null', 'own?' => 'VaultIndexOwnSide',
    ],
    'ItemOriginal' => ['url' => 'string | null', 'check?' => "'waiting' | 'refused' | 'unchecked'"],
    'ItemDuplicate' => ['title' => 'string', 'url' => 'string'],
    'ItemChange' => ['version' => 'string', 'updateUrl' => 'string', 'deleteUrl' => 'string'],
    'ItemHide' => ['itemId' => 'string', 'hideUrl' => 'string | null', 'showAgainUrl' => 'string | null'],
    'VaultItemOwnSide' => [
        'uploadedByName' => 'string | null', 'original' => 'ItemOriginal | null', 'duplicateOf' => 'ItemDuplicate | null',
        'change' => 'ItemChange | null', 'hide' => 'ItemHide', 'valuesUrl' => 'string', 'shareUrl' => 'string | null', 'stepUp' => 'AccountStepUp',
        'problem' => 'AuthProblem | null',
    ],
    'VaultItemPageProps' => [
        'personName' => 'string', 'barName' => 'string | null', 'kind' => 'VaultItemKind', 'title' => 'string', 'occurredOn' => 'string', 'pages' => 'SignedPage[]',
        'linkMinutes' => 'number', 'mayDownload' => 'boolean', 'values' => 'ValueRow[]', 'backUrl' => 'string', 'own?' => 'VaultItemOwnSide',
    ],
    'UploadRules' => [
        'accept' => "('application/pdf' | 'image/jpeg' | 'image/png')[]", 'originalMb' => 'number', 'targetBytes' => 'number',
        'minEdgePx' => 'number', 'maxPages' => 'number', 'pdfOriginalMb' => 'number',
    ],
    'VaultAddPageProps' => ['personName' => 'string', 'barName' => 'string | null', 'rules' => 'UploadRules', 'openUrl' => 'string', 'saveUrl' => 'string', 'backUrl' => 'string'],
    'UploadOpened' => ['uploadId' => 'string', 'pagesUrl' => 'string', 'originalUrl' => 'string | null', 'abandonUrl' => 'string'],
    'UploadPageKept' => ['page' => 'number'],
    'UploadOriginalKept' => ['kept' => 'true'],
    'TimelineRow' => ['kind' => 'TimelineKind', 'title' => 'string', 'occurredOn' => 'string', 'url' => 'string | null'],
    'VaultTimelinePageProps' => ['personName' => 'string', 'barName' => 'string | null', 'entries' => 'VaultList<TimelineRow>', 'backUrl' => 'string'],
    'ShareWindow' => ['presetHours' => 'number[]', 'maxHours' => 'number'],
    'LiveSharePaper' => ['title' => 'string | null', 'sharedByName' => 'string | null', 'startedAt' => 'string', 'stopUrl' => 'string', 'extendUrl' => 'string'],
    'LiveShareRow' => ['doctorName' => 'string | null', 'doctorNumber' => 'string | null', 'endsAt' => 'string', 'papers' => 'LiveSharePaper[]', 'stopAllUrl' => 'string'],
    'EndedShareRow' => [
        'doctorName' => 'string | null', 'doctorNumber' => 'string | null', 'titles' => '(string | null)[]', 'sharedByName' => 'string | null',
        'startedAt' => 'string', 'endedAt' => 'string',
    ],
    'VaultSharesPageProps' => [
        'personName' => 'string', 'barName' => 'string | null', 'live' => 'LiveShareRow[]', 'ended' => 'EndedShareRow[]', 'shareWindow' => 'ShareWindow', 'now' => 'string',
        'newUrl' => 'string', 'backUrl' => 'string', 'justShared?' => 'JustShared',
    ],
    'JustShared' => ['given' => 'number', 'kept' => 'KeptEnd[]'],
    'KeptEnd' => ['count' => 'number', 'endsAt' => 'string'],
    'ShareableItemRow' => ['id' => 'string', 'kind' => 'VaultItemKind', 'title' => 'string', 'occurredOn' => 'string'],
    'ShareableDoctorRow' => ['id' => 'string', 'name' => 'string', 'bmdcNumber' => 'string', 'readsUrl' => 'string'],
    'DoctorReadsRow' => ['itemId' => 'string', 'endsAt' => 'string'],
    'DoctorReads' => ['data' => 'DoctorReadsRow[]'],
    'ShareableDoctors' => ['data' => 'ShareableDoctorRow[]'],
    'VaultShareNewPageProps' => [
        'personName' => 'string', 'barName' => 'string | null', 'chosen' => 'ShareableItemRow | null', 'items' => 'VaultList<ShareableItemRow>', 'maxItems' => 'number',
        'shareWindow' => 'ShareWindow', 'now' => 'string', 'searchUrl' => 'string', 'shareUrl' => 'string', 'backUrl' => 'string',
    ],
    'SharedPersonRow' => ['name' => 'string', 'itemCount' => 'number', 'endsAt' => 'string', 'url' => 'string'],
    'SharedRecordsIndexPageProps' => ['people' => 'VaultList<SharedPersonRow>', 'mayRead' => 'boolean', 'withdrawn' => 'WithdrawnFromDoctor[]'],
    'SharedItemRow' => ['kind' => 'VaultItemKind', 'title' => 'string', 'occurredOn' => 'string', 'pageCount' => 'number', 'url' => 'string'],
    'SharedPersonPageProps' => ['personName' => 'string', 'items' => 'VaultList<SharedItemRow>', 'backUrl' => 'string'],
    'SharedItemPageProps' => [
        'personName' => 'string', 'kind' => 'VaultItemKind', 'title' => 'string', 'occurredOn' => 'string', 'pages' => 'SignedPage[]', 'values' => 'SharedValueRow[]',
        'linkMinutes' => 'number', 'secondsLeft' => 'number', 'backUrl' => 'string',
    ],
    'ValueRange' => ['low' => 'string | null', 'high' => 'string | null'],
    'ValueRow' => ['name' => 'string', 'number' => 'string', 'unit' => 'string', 'range' => 'ValueRange | null', 'isOutsideRange' => 'boolean', 'isDangerous' => 'boolean', 'warning' => 'string | null', 'observedAt' => 'string', 'source' => 'ValueOrigin', 'isReportWithdrawn' => 'boolean', 'historyUrl' => 'string | null', 'paperUrl' => 'string | null', 'deleteUrl' => 'string | null'],
    'SharedValueRow' => ['name' => 'string', 'number' => 'string', 'unit' => 'string', 'range' => 'ValueRange | null', 'isOutsideRange' => 'boolean', 'isDangerous' => 'boolean', 'warning' => 'string | null', 'observedAt' => 'string'],
    'ValueKind' => ['id' => 'string', 'name' => 'string', 'unit' => 'string', 'otherUnit' => 'string | null'],
    'ValuesPaper' => ['id' => 'string', 'title' => 'string', 'occurredOn' => 'string'],
    'ValuesForm' => ['isOpen' => 'boolean', 'source' => "'report' | 'wellness'", 'paper' => 'ValuesPaper | null', 'kinds' => 'ValueKind[]', 'maxValues' => 'number', 'now' => 'string', 'saveUrl' => 'string'],
    'PatientAlert' => ['message' => 'string | null', 'isAnswered' => 'boolean', 'answeredAt' => 'string | null', 'value' => 'ValueRow', 'help' => 'HelpNow'],
    'ValuesSaved' => ['count' => 'number', 'alert' => "'none' | 'asked' | 'escalated'", 'warnings' => 'string[]', 'emergency' => 'PatientAlert | null'],
    'VaultValuesPageProps' => ['personName' => 'string', 'barName' => 'string | null', 'values' => 'ValueRow[]', 'form' => 'ValuesForm | null', 'saved' => 'ValuesSaved | null', 'alertUrl' => 'string | null', 'backUrl' => 'string'],
    'VaultValueHistoryPageProps' => ['personName' => 'string', 'barName' => 'string | null', 'name' => 'string', 'values' => 'VaultList<ValueRow>', 'alertUrl' => 'string | null', 'backUrl' => 'string'],
    'VaultAlertPageProps' => ['personName' => 'string', 'barName' => 'string | null', 'alert' => 'PatientAlert', 'valuesUrl' => 'string'],
    'DutyAlertRow' => ['name' => 'string', 'raisedAt' => 'string', 'state' => 'AlertState', 'secondsLeft' => 'number | null', 'isNobodyTold' => 'boolean', 'url' => 'string'],
    'DutyAlertsPageProps' => ['tab' => "'open' | 'closed'", 'alerts' => 'DutyAlertRow[]', 'nextUrl' => 'string | null', 'isOnDuty' => 'boolean'],
    'DutyAlertPerson' => ['name' => 'string | null', 'age' => 'number | null', 'sex' => 'string | null'],
    'DutyAlertValue' => ['name' => 'string', 'number' => 'string', 'unit' => 'string', 'range' => 'ValueRange | null', 'observedAt' => 'string', 'isFromReport' => 'boolean', 'isReportWithdrawn' => 'boolean'],
    'DutyAlertTaken' => ['at' => 'string', 'by' => 'string | null'],
    'DutyAlertHolder' => ['id' => 'string | null', 'name' => 'string | null', 'isYou' => 'boolean'],
    'DutyAlertOutcome' => ['outcome' => 'AlertOutcomeWord', 'note' => 'string | null', 'at' => 'string', 'by' => 'string | null'],
    'DutyAlertPageProps' => ['state' => 'AlertState', 'secondsLeft' => 'number | null', 'raisedAt' => 'string', 'escalatedAt' => 'string | null', 'escalation' => "'no_shift' | 'not_acknowledged' | 'no_outcome' | 'not_reached' | null", 'isNobodyTold' => 'boolean', 'person' => 'DutyAlertPerson', 'value' => 'DutyAlertValue', 'latest' => 'DutyAlertValue | null', 'limits' => 'ValueRange', 'taken' => 'DutyAlertTaken | null', 'holder' => 'DutyAlertHolder | null', 'outcomes' => 'DutyAlertOutcome[]', 'acknowledgeUrl' => 'string | null', 'takeOverUrl' => 'string | null', 'outcomeUrl' => 'string | null', 'numberUrl' => 'string | null', 'callUrl' => 'string | null', 'emergencyUrl' => 'string | null', 'backUrl' => 'string'],
    'CallNumber' => ['number' => 'string | null', 'whose' => 'string | null', 'isOwn' => 'boolean'],
    'DutyAlertNumber' => ['data' => 'CallNumber'],
];

/** The types of 18b: a measured value stands in these and in no other. */
const VPC_VALUE_TYPES = ['ValueRange', 'ValueRow', 'SharedValueRow', 'ValueKind', 'ValuesPaper', 'ValuesForm', 'PatientAlert', 'ValuesSaved', 'VaultValuesPageProps', 'VaultValueHistoryPageProps', 'VaultAlertPageProps', 'DutyAlertRow', 'DutyAlertsPageProps', 'DutyAlertPerson', 'DutyAlertValue', 'DutyAlertTaken', 'DutyAlertHolder', 'DutyAlertOutcome', 'DutyAlertPageProps', 'CallNumber', 'DutyAlertNumber'];

/** The types the file takes from others: a field added there would stand on these pages too. */
const VPC_IMPORTED = [
    'CursorMeta' => ['limit' => 'number', 'has_more' => 'boolean', 'next_cursor' => 'string | null'],
    'AccountStepUp' => ['url' => 'string', 'method' => 'SecondStepMethod', 'minutes' => 'number'],
    'HelpNow' => ['number' => 'string', 'helplines' => 'HelpLine[]', 'hospitals' => 'HelpHospital[]'],
    'HelpLine' => ['id' => 'string', 'nameBn' => 'string', 'nameEn' => 'string', 'number' => 'string', 'available' => 'string | null'],
    'HelpHospital' => [
        'id' => 'string', 'nameBn' => 'string', 'nameEn' => 'string', 'kind' => 'string', 'phone' => 'string | null', 'address' => 'string | null',
        'hasEmergency' => 'boolean', 'lat' => 'string | null', 'lng' => 'string | null',
    ],
    'AuthProblem' => ['code' => 'string', 'minutes?' => 'number | null', 'triesLeft?' => 'number | null'],
];

const VPC_KINDS = 'report/image/prescription/consult_note/lab_result/discharge/other';

/** The fields of a paper that every reader of the patient app gets. */
const VPC_API_ITEM = ['id' => 'string uuid', 'kind' => 'string '.VPC_KINDS, 'title' => 'string', 'occurred_on' => 'string date', 'page_count' => 'integer'];

/** The answers of GET /doctor/shared-with-me, .../{person}/items and .../{person}/items/{item}, as VPC_SCHEMAS writes them. */
const VPC_DOCTOR_SCHEMAS = [
    'SharedPerson' => ['id' => 'string uuid', 'name' => 'string', 'item_count' => 'integer', 'ends_at' => 'string date-time'],
    'SharedItem' => VPC_API_ITEM,
    'OpenSharedItem' => [
        'id' => 'string uuid', 'kind' => 'string '.VPC_KINDS, 'title' => 'string', 'occurred_on' => 'string date',
        'pages' => 'array of VaultItemPage',
    ],
];

/** The fields of a measured value, for every reader of the patient app (FHIR Observation). */
const VPC_API_VALUE = [
    'id' => 'string uuid', 'type_id' => 'string|null uuid', 'code' => 'string', 'name_bn' => 'string', 'name_en' => 'string', 'number' => 'string', 'unit' => 'string', 'ref_low' => 'string|null',
    'ref_high' => 'string|null', 'is_outside_range' => 'boolean', 'is_dangerous' => 'boolean', 'warning' => 'string|null', 'observed_at' => 'string date-time',
    'source' => 'string report/wellness/partner_lab/doctor/ocr', 'vault_item_id' => 'string|null uuid', 'is_report_withdrawn' => 'boolean',
];

const VPC_ALERT_STATES = 'waiting/escalated/taken/taken_late/not_reached/closed';

/** The answers of the values and of the alerts (18b), as VPC_SCHEMAS writes them. */
const VPC_VALUE_SCHEMAS = [
    'Observation' => VPC_API_VALUE,
    'ObservationSaved' => [...VPC_API_VALUE, 'alert' => 'string none/asked/escalated'],
    'ObservationType' => [
        'id' => 'string uuid', 'sources' => 'array of string report/wellness', 'code' => 'string', 'name_bn' => 'string', 'name_en' => 'string', 'unit' => 'string', 'other_unit' => 'string|null',
    ],
    'DutyAlertRow' => [
        'id' => 'string uuid', 'name_bn' => 'string', 'name_en' => 'string', 'raised_at' => 'string date-time', 'state' => 'string '.VPC_ALERT_STATES, 'seconds_left' => 'integer|null',
        'is_nobody_told' => 'boolean',
    ],
    'DutyAlert' => [
        'id' => 'string uuid', 'state' => 'string '.VPC_ALERT_STATES, 'seconds_left' => 'integer|null', 'raised_at' => 'string date-time', 'escalated_at' => 'string|null date-time',
        'escalation' => 'string|null', 'is_nobody_told' => 'boolean', 'person' => 'object', 'person.name' => 'string|null', 'person.age' => 'integer|null', 'person.sex' => 'string|null',
        'value' => 'DutyAlertValue', 'latest' => 'DutyAlertValue|null', 'limits' => 'object', 'limits.low' => 'string|null', 'limits.high' => 'string|null', 'taken' => 'object|null', 'taken.at' => 'string date-time',
        'taken.by' => 'string|null', 'holder' => 'object|null', 'holder.id' => 'string|null uuid', 'holder.name' => 'string|null', 'holder.is_you' => 'boolean', 'outcomes' => 'array of object',
        'outcomes.outcome' => 'string contacted_patient/called_in_app/advised_emergency/not_reached/false_alarm/other', 'outcomes.note' => 'string|null', 'outcomes.at' => 'string date-time',
        'outcomes.by' => 'string|null', 'may_acknowledge' => 'boolean', 'may_take_over' => 'boolean', 'may_write_outcome' => 'boolean', 'may_see_number' => 'boolean',
    ],
    // No id: the doctor on duty has no way to the value and none to the report.
    'DutyAlertValue' => [
        'name_bn' => 'string', 'name_en' => 'string', 'number' => 'string', 'unit' => 'string', 'ref_low' => 'string|null', 'ref_high' => 'string|null', 'observed_at' => 'string date-time',
        'source' => 'string report/wellness/partner_lab/doctor/ocr', 'is_report_withdrawn' => 'boolean',
    ],
    'DutyAlertState' => ['id' => 'string uuid', 'state' => 'string '.VPC_ALERT_STATES],
    'DutyAlertPhone' => ['number' => 'string|null', 'whose' => 'string|null', 'is_own' => 'boolean'],
];

/** The API answers: field path (`?` = not required; after a dot, a field of the object before it) => type, format, words. */
const VPC_SCHEMAS = [
    'VaultItem' => [...VPC_API_ITEM, 'pages?' => 'array of VaultItemPage', 'may_download?' => 'boolean'],
    'VaultItemOwn' => [
        ...VPC_API_ITEM, 'pages' => 'array of VaultItemPage', 'may_download' => 'boolean',
        'source' => 'string upload/consult/system/partner_lab/ocr', 'uploaded_by' => 'string|null',
        'original' => 'object|null', 'original.url' => 'string|null', 'original.check?' => 'string waiting/refused/unchecked',
        'duplicate_of' => 'object|null', 'duplicate_of.id' => 'string uuid', 'duplicate_of.title' => 'string',
        'hidden_rule_id' => 'string|null uuid',
    ],
    'VaultItemPage' => ['page' => 'integer', 'width' => 'integer', 'height' => 'integer', 'url' => 'string'],
    'VaultShare' => [
        'id' => 'string uuid', 'doctor_name' => 'string|null', 'doctor_number' => 'string|null', 'item_title' => 'string|null',
        'shared_by' => 'string|null', 'started_at' => 'string date-time', 'ends_at' => 'string date-time', 'ended_at?' => 'string date-time',
    ],
    'TimelineEntry' => [
        'kind' => 'string consult/prescription/report/lab_order/observation/vaccination/note', 'title' => 'string',
        'occurred_on' => 'string date', 'item_id' => 'string|null uuid',
    ],
    'UploadOpened' => ['id' => 'string uuid', 'target_bytes' => 'integer'],
    'UploadPageKept' => ['page' => 'integer'],
    'UploadOriginalKept' => ['kept' => 'boolean true'],
    ...VPC_DOCTOR_SCHEMAS,
    ...VPC_VALUE_SCHEMAS,
];

/** What each vault row answers with a body: `page of` = data, meta and links by cursor, `list of` = data alone. */
const VPC_ROWS = [
    'get /me/vault-items' => 'page of VaultItem',
    'post /me/vault-items' => 'one of VaultItem, VaultItemOwn',
    'get /me/timeline' => 'page of TimelineEntry',
    'get /me/shares' => 'list of VaultShare',
    'post /me/shares' => 'list of VaultShare',
    'get /profiles/{id}/vault-items' => 'page of VaultItem',
    'post /profiles/{id}/vault-items' => 'one of VaultItem, VaultItemOwn',
    'get /profiles/{id}/timeline' => 'page of TimelineEntry',
    'get /profiles/{id}/shares' => 'list of VaultShare',
    'post /profiles/{id}/shares' => 'list of VaultShare',
    'get /profiles/{id}/vault-items/{itemId}' => 'one of VaultItem, VaultItemOwn',
    'patch /profiles/{id}/vault-items/{itemId}' => 'VaultItemOwn',
    'get /profiles/{id}/vault-items/{itemId}/pages' => 'list of VaultItemPage',
    'post /profiles/{id}/uploads' => 'UploadOpened',
    'post /profiles/{id}/uploads/{uploadId}/pages' => 'UploadPageKept',
    'post /profiles/{id}/uploads/{uploadId}/original' => 'UploadOriginalKept',
    'post /profiles/{id}/shares/{shareId}/extend' => 'VaultShare',
    'get /me/observations' => 'page of Observation',
    'post /me/observations' => 'list of ObservationSaved',
    'get /profiles/{id}/observations' => 'page of Observation',
    'post /profiles/{id}/observations' => 'list of ObservationSaved',
    'get /observation-types' => 'list of ObservationType',
    'get /duty/critical-alerts' => 'page of DutyAlertRow',
    'get /duty/critical-alerts/{id}' => 'data of DutyAlert',
    'post /duty/critical-alerts/{id}/acknowledge' => 'data of DutyAlert',
    'post /duty/critical-alerts/{id}/take-over' => 'data of DutyAlert',
    'post /duty/critical-alerts/{id}/outcome' => 'data of DutyAlertState',
    'post /duty/critical-alerts/{id}/phone' => 'data of DutyAlertPhone',
    'get /doctor/shared-with-me' => 'page of SharedPerson',
    'get /doctor/shared-with-me/{id}/items' => 'page of SharedItem',
    'get /doctor/shared-with-me/{id}/items/{itemId}' => 'OpenSharedItem',
];

/** Parts of a field name that no page and no answer may have, on either side; a measured value stands only in VPC_VALUE_TYPES. */
const VPC_NEVER = ['phone', 'mobile', 'file', 'hash', 'storage', 'personid', 'person_id', 'userid', 'user_id', 'grantid', 'email', 'nid', 'total'];

/** The fields of 18a that lead to the values. */
const VPC_VALUE_FIELDS = ['VaultIndexPageProps.valuesUrl', 'VaultItemPageProps.values', 'VaultItemOwnSide.valuesUrl', 'SharedItemPageProps.values'];

/** What a doctor is never told: that something is hidden, that an original PDF exists, who else is involved, that a picture can be saved. */
const VPC_NEVER_CONSOLE = ['own', 'hid', 'original', 'duplicate', 'upload', 'sharedby', 'shared_by', 'download', 'source', 'version', 'timeline', 'change', 'delete'];

/** @return list<string> every type name that $typeName reaches in the page file and the imported types, itself first */
function vpcReached(string $typeName): array
{
    $known = [...VaultPagesContract::types(), ...array_keys(VPC_IMPORTED)];
    $reached = [];
    $queue = [$typeName];
    while ($queue !== []) {
        $owner = (string) array_shift($queue);
        if (in_array($owner, $reached, true)) {
            continue;
        }
        $reached[] = $owner;
        foreach (VaultPagesContract::fields($owner) as $type) {
            array_push($queue, ...array_values(array_intersect(vpcNames($type), $known)));
        }
    }

    return $reached;
}

/** @return list<string> the type names in a type text, without the parameter of a list */
function vpcNames(string $type): array
{
    preg_match_all('/\b[A-Z]\w+\b/', (string) preg_replace("/'[^']*'/", '', $type), $names);

    return $names[0];
}

/** @return array<string, mixed> the parsed openapi/openapi.yaml */
function vpcApi(): array
{
    static $file = null;

    return $file ??= (array) Yaml::parseFile(base_path('openapi/openapi.yaml'));
}

/** @return array<string, mixed> one schema of openapi/openapi.yaml */
function vpcSchema(string $name): array
{
    return vpcApi()['components']['schemas'][$name] ?? throw new RuntimeException("openapi.yaml has no schema {$name}");
}

/** The 200 or 201 answer of a row, a shared answer looked up. @param array<string, mixed> $row @return array<string, mixed> */
function vpcAnswer(array $row): array
{
    $answer = $row['responses']['200'] ?? $row['responses']['201'] ?? [];

    return isset($answer['$ref']) ? vpcApi()['components']['responses'][basename((string) $answer['$ref'])] ?? [] : $answer;
}

/** The body of an answer in the words of VPC_ROWS; a body that names no reviewed schema says so. @param array<string, mixed> $schema */
function vpcBodyText(array $schema): string
{
    if (isset($schema['oneOf'])) {
        return 'one of '.implode(', ', array_map(vpcBodyText(...), $schema['oneOf']));
    }
    if (isset($schema['properties']['data']['items'])) {
        $parts = array_map(vpcSchemaText(...), array_diff_key($schema['properties'], ['data' => 1]));
        $closed = ($schema['additionalProperties'] ?? null) === false && ($schema['required'] ?? []) === array_keys($schema['properties']);
        $kind = match (true) {
            ! $closed => 'open list of ',
            $parts === [] => 'list of ',
            $parts === ['meta' => 'CursorMeta', 'links' => 'CursorLinks'] => 'page of ',
            default => 'unknown list of ',
        };

        return $kind.vpcBodyText($schema['properties']['data']['items']);
    }

    if (array_keys($schema['properties'] ?? []) === ['data'] && ($schema['additionalProperties'] ?? null) === false && ($schema['required'] ?? []) === ['data']) {
        return 'data of '.vpcBodyText($schema['properties']['data']);
    }

    return isset($schema['$ref']) && isset(VPC_SCHEMAS[basename((string) $schema['$ref'])]) ? basename((string) $schema['$ref']) : 'no reviewed schema';
}

/** What a field of a schema is, in the words of VPC_SCHEMAS. @param array<string, mixed> $field */
function vpcSchemaText(array $field): string
{
    if (isset($field['$ref'])) {
        return basename((string) $field['$ref']);
    }
    if (isset($field['anyOf'])) {
        return implode('|', array_map(vpcSchemaText(...), $field['anyOf']));
    }
    $type = implode('|', (array) ($field['type'] ?? ['anything']));
    if ($type === 'array') {
        return 'array of '.vpcSchemaText($field['items'] ?? []);
    }
    $words = array_map(fn (mixed $word): string => is_string($word) ? $word : (string) json_encode($word), $field['enum'] ?? []);

    return trim($type.' '.($field['format'] ?? '').implode('/', $words));
}

/**
 * Every field of a schema, also inside the items of a list and the parts of allOf, oneOf and anyOf.
 *
 * @param  array<string, mixed>  $schema
 * @return array<string, array<string, mixed>> field path (`?` = not required) => its schema
 */
function vpcSchemaFields(array $schema, string $prefix = ''): array
{
    $fields = [];
    foreach (['allOf', 'oneOf', 'anyOf'] as $join) {
        foreach ($schema[$join] ?? [] as $part) {
            $fields += vpcSchemaFields($part, $prefix);
        }
    }
    if (isset($schema['items'])) {
        $fields += vpcSchemaFields($schema['items'], $prefix);
    }
    foreach ($schema['properties'] ?? [] as $name => $field) {
        $fields[$prefix.$name.(in_array($name, $schema['required'] ?? [], true) ? '' : '?')] = $field;
        $fields += vpcSchemaFields($field, "{$prefix}{$name}.");
    }

    return $fields;
}

/** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>, links: array<string, null>} one short page of a list */
function vpcList(array ...$rows): array
{
    return ['data' => array_values($rows), 'meta' => ['limit' => 20, 'has_more' => false, 'next_cursor' => null], 'links' => ['next' => null]];
}

/** @return array<string, mixed> the props of an item page that every reader gets */
function vpcItemProps(): array
{
    return ['personName' => 'Rahima Begum', 'barName' => null, 'kind' => 'report', 'title' => 'Blood test', 'occurredOn' => '2026-12-01',
        'pages' => [['page' => 1, 'width' => 1400, 'height' => 2000, 'url' => '/app/vault/files/f1?expires=1&signature=s']],
        'linkMinutes' => 5, 'mayDownload' => true, 'values' => [], 'backUrl' => '/app/people/p1/vault'];
}

/** @return array<string, mixed> the group `own` of an item page */
function vpcItemOwn(): array
{
    return ['uploadedByName' => null, 'original' => ['url' => null], 'duplicateOf' => null,
        'change' => ['version' => '1', 'updateUrl' => '/u', 'deleteUrl' => '/d'],
        'hide' => ['itemId' => 'i1', 'hideUrl' => '/h', 'showAgainUrl' => null], 'valuesUrl' => '/v', 'shareUrl' => '/s',
        'stepUp' => ['url' => '/step-up', 'method' => 'pin', 'minutes' => 10], 'problem' => null];
}

/** @return array<string, mixed> the props of a list page that every reader gets */
function vpcIndexProps(): array
{
    return ['personName' => 'Rahima Begum', 'barName' => null, 'addUrl' => null, 'timelineUrl' => '/t', 'valuesUrl' => '/v', 'alertUrl' => null, 'familyUrl' => null, 'items' => vpcList(
        ['kind' => 'report', 'title' => 'Blood test', 'occurredOn' => '2026-12-01', 'pageCount' => 3, 'url' => '/i'],
    )];
}

it('lists exactly the 14 pages of WP-18', function (): void {
    expect(VaultPagesContract::components())->toEqualCanonicalizing(VPC_PAGES)
        ->and(array_keys(VaultPagesContract::components()))->toEqualCanonicalizing(array_keys(VPC_PAGES));
});

it('has exactly the fields that were reviewed, each with the type that was reviewed', function (): void {
    $found = [];
    foreach (VaultPagesContract::types() as $type) {
        $found[$type] = VaultPagesContract::fields($type);
    }
    ksort($found);
    $reviewed = VPC_FIELDS;
    ksort($reviewed);

    expect($found)->toBe($reviewed);
    foreach (VPC_IMPORTED as $type => $fields) {
        expect(VaultPagesContract::fields($type))->toBe($fields);
    }
});

it('exports only objects and lists of words, because the fields of anything else are never read', function (): void {
    $bad = <<<'TS'
        /** A comment may say export type Something = A | B; */
        export type Words = 'a' | 'b';
        export type Row = {
            url: PageLink;
        };
        export type PageLink = { fileId: string; sha256: string } | string;
        export type Both = Row & { fileId: string };
        export type Alias = Row;
        export interface Open {
            fileId: string;
        }
        TS;

    expect(VaultPagesContract::unreadableTypes($bad))->toEqualCanonicalizing(['PageLink', 'Both', 'Alias', 'interface Open'])
        ->and(VaultPagesContract::unreadableTypes(VaultPagesContract::source()))->toBe([]);
});

it('uses no type that is not in the tables above, and has none that no page or answer uses', function (): void {
    preg_match_all('/^export type (\w+) =\s*(?:\|\s*)?\'/m', VaultPagesContract::source(), $words);
    $known = [...array_keys(VPC_FIELDS), ...array_keys(VPC_IMPORTED), ...$words[1], 'SecondStepMethod'];
    $unknown = [];
    foreach ([...VaultPagesContract::types(), ...array_keys(VPC_IMPORTED)] as $owner) {
        foreach (VaultPagesContract::fields($owner) as $field => $type) {
            foreach (array_diff(vpcNames($type), $known) as $name) {
                $unknown[] = "{$owner}.{$field}: {$name}";
            }
        }
    }
    $used = array_merge(...array_map(vpcReached(...), [...array_values(VPC_PAGES), ...VPC_ANSWERS]));

    expect($unknown)->toBe([])
        ->and(array_values(array_diff(VaultPagesContract::types(), $used)))->toBe([]);
});

it('says for every field why the page needs it, who sees it, and on what basis', function (): void {
    $silent = [];
    foreach (VaultPagesContract::types() as $type) {
        preg_match('/^export type '.$type.'(?:<\w+>)? = \{(.*?)^\};/ms', VaultPagesContract::source(), $body);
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

it('names no phone, no file, no person, login or grant id and no total, and a measured value only where one belongs', function (): void {
    $wrong = [];
    foreach (VaultPagesContract::types() as $type) {
        foreach (VaultPagesContract::fields($type) as $field => $text) {
            $mayHoldValues = in_array($type, VPC_VALUE_TYPES, true) || in_array("{$type}.{$field}", VPC_VALUE_FIELDS, true);
            foreach ($mayHoldValues ? VPC_NEVER : [...VPC_NEVER, 'value', 'danger'] as $part) {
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
    foreach (array_filter(VPC_PAGES, fn (string $page): bool => str_starts_with($page, 'console/shared-records/'), ARRAY_FILTER_USE_KEY) as $page) {
        foreach (vpcReached($page) as $type) {
            foreach (VaultPagesContract::fields($type) as $field => $text) {
                // A field that may be absent or null would itself be the hint. The cursor of a last page is one null, and what a report does not
                // print of a value, or what need not be said about it, the others.
                if (str_ends_with($field, '?') || (str_contains($text, 'null') && ! in_array("{$type}.{$field}", ['CursorMeta.next_cursor', 'VaultListLinks.next', 'SharedValueRow.range', 'SharedValueRow.warning', 'ValueRange.low', 'ValueRange.high'], true))) {
                    $wrong[] = "{$type}.{$field} may be absent or null";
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

it('gives the group `own` to the own side, and not even its key to another reader', function (): void {
    $item = vpcItemProps();
    $own = ['own' => vpcItemOwn()];
    $index = vpcIndexProps();
    $indexOwn = ['own' => ['shareLine' => null, 'sharesUrl' => '/s', 'withdrawn' => []]];
    $check = VaultPagesContract::mismatchesFor(...);

    expect($check('patient/vault/item', $item, false))->toBe([])
        ->and($check('patient/vault/item', [...$item, ...$own], true))->toBe([])
        ->and($check('patient/vault/index', $index, false))->toBe([])
        ->and($check('patient/vault/index', [...$index, ...$indexOwn], true))->toBe([])
        // The bad props of the privacy review of 24 Dec (M1).
        ->and($check('patient/vault/index', [...$index, 'own' => null], false))->toContain('VaultIndexPageProps: own must be absent for this viewer')
        ->and($check('patient/vault/index', [...$index, ...$indexOwn], false))->toBe(['VaultIndexPageProps: own must be absent for this viewer'])
        ->and($check('patient/vault/item', $item, true))->toBe(['VaultItemPageProps: the own side misses own'])
        ->and($check('patient/vault/item', [...$item, 'own' => null], true))->toBe(['VaultItemPageProps.own: null'])
        ->and($check('patient/vault/item', [...$item, 'original' => ['url' => '/o']], false))->toBe(['VaultItemPageProps: extra original'])
        ->and($check('patient/vault/item', [...$item, 'own' => array_diff_key(vpcItemOwn(), ['hide' => 1])], true))->toBe(['VaultItemPageProps.own: missing hide']);
});

it('has no own side on the console, and no other reader on "My shares" and the share form', function (): void {
    $people = ['people' => vpcList(), 'mayRead' => true, 'withdrawn' => []];
    $shares = ['personName' => 'Rahima Begum', 'barName' => null, 'live' => [], 'ended' => [], 'shareWindow' => ['presetHours' => [24], 'maxHours' => 720], 'now' => '2027-01-15T06:00:00+00:00', 'newUrl' => '/n', 'backUrl' => '/b'];

    expect(VaultPagesContract::mismatchesFor('console/shared-records/index', $people, false))->toBe([])
        ->and(VaultPagesContract::mismatchesFor('console/shared-records/index', $people, true))->toBe(['SharedRecordsIndexPageProps: a page of the console has no own side'])
        ->and(VaultPagesContract::mismatchesFor('patient/vault/shares', $shares, true))->toBe([])
        ->and(VaultPagesContract::mismatchesFor('patient/vault/shares', $shares, false))->toBe(['VaultSharesPageProps: this page is a 404 for everybody but the own side']);
});

it('sees what hides in a list, in its meta and links, and in a plain value', function (): void {
    $index = vpcIndexProps();
    $index['items']['meta'] += ['hidden_count' => 3, 'total' => 9];
    $index['items']['links'] += ['hidden' => '/x'];
    $page = vpcItemProps()['pages'][0];
    $doctor = [...array_diff_key(vpcItemProps(), ['mayDownload' => 1, 'barName' => 1]), 'secondsLeft' => 86400, 'pages' => [[...$page, 'url' => ['fileId' => 'f1', 'sha256' => 'x']]]];

    expect(VaultPagesContract::mismatchesFor('patient/vault/index', $index, false))->toBe([
        'VaultIndexPageProps.items.meta: extra hidden_count', 'VaultIndexPageProps.items.meta: extra total', 'VaultIndexPageProps.items.links: extra hidden',
    ])
        ->and(VaultPagesContract::mismatchesFor('console/shared-records/item', $doctor, false))->toBe(['SharedItemPageProps.pages[0].url: not string'])
        ->and(VaultPagesContract::mismatchesFor('patient/vault/item', [...vpcItemProps(), 'pages' => [[...$page, 'fileId' => 'f1']]], false))
        ->toBe(['VaultItemPageProps.pages[0]: extra fileId'])
        ->and(VaultPagesContract::mismatchesFor('patient/vault/item', [...vpcItemProps(), 'title' => null], false))->toBe(['VaultItemPageProps.title: null'])
        ->and(VaultPagesContract::mismatchesFor('patient/vault/index', ['personName' => 'Rahima Begum'], false))->toContain('VaultIndexPageProps: missing items');
});

it('leaves the reader of the older contracts as it was: a null and an object in a plain value pass there', function (): void {
    $loose = new PagesContract(VaultPagesContract::FILES);

    expect($loose->mismatches('ItemDuplicate', ['title' => null, 'url' => ['fileId' => 'f1']]))->toBe([])
        ->and((new PagesContract(VaultPagesContract::FILES, strict: true))->mismatches('ItemDuplicate', ['title' => null, 'url' => ['fileId' => 'f1']]))
        ->toBe(['ItemDuplicate.title: null', 'ItemDuplicate.url: not string']);
});

it('refuses a phone number, masked or not, where a name belongs', function (): void {
    foreach (['*******678', '01712345678', '+8801712345678'] as $phone) {
        expect(VaultPagesContract::mismatchesFor('patient/vault/item', [...vpcItemProps(), 'own' => [...vpcItemOwn(), 'uploadedByName' => $phone]], true))
            ->toBe(['VaultItemPageProps: uploadedByName holds a phone number']);
    }

    // A signed link and a time hold long numbers too.
    expect(VaultPagesContract::typeMismatches('SignedPage', ['page' => 1, 'width' => 1, 'height' => 1, 'url' => '/app/vault/files/0197f3c2-0171-7000-8000-017123456780?expires=1797508800&signature=0a']))->toBe([]);
});

it('answers a page and an original PDF of an upload with one word each, and no more', function (): void {
    expect(VaultPagesContract::typeMismatches('UploadPageKept', ['page' => 2]))->toBe([])
        ->and(VaultPagesContract::typeMismatches('UploadOriginalKept', ['kept' => true]))->toBe([])
        ->and(VaultPagesContract::typeMismatches('UploadOriginalKept', ['kept' => false]))->toBe(['UploadOriginalKept.kept: not true'])
        ->and(VaultPagesContract::typeMismatches('UploadOriginalKept', ['kept' => true, 'fileId' => 'f1']))->toBe(['UploadOriginalKept: extra fileId'])
        ->and(VaultPagesContract::typeMismatches('UploadPageKept', ['page' => 2, 'url' => '/x']))->toBe(['UploadPageKept: extra url']);
});

it('reads the order and the value of a real cursor, and refuses one that holds a name or the upload time', function (): void {
    VaultFixtures::boot();
    [, $person] = PeopleFixtures::patient();
    VaultFixtures::item($person, ['title' => 'Blood test']);
    VaultFixtures::item($person, ['title' => 'Blood test']);
    $cursor = fn (string $sort): string => (string) ListQuery::from(Request::create('/list?limit=1'))->defaultSort($sort)
        ->cursor(VaultItem::query()->where('person_id', $person->id))->meta['next_cursor'];

    expect(VaultPagesContract::cursorMismatches('patient/vault/index', $cursor('-occurred_on')))->toBe([])
        ->and(VaultPagesContract::cursorMismatches('patient/vault/index', $cursor('-created_at')))->toBe(['patient/vault/index: ordered by "-created_at", not by -occurred_on'])
        ->and(VaultPagesContract::cursorMismatches('console/shared-records/person', $cursor('title')))->toBe([
            'console/shared-records/person: ordered by "title", not by -occurred_on',
            'console/shared-records/person: the cursor holds a value that is no day and no time',
        ])
        ->and(VaultPagesContract::cursorMismatches('patient/vault/index', 'x'))->toBe(['patient/vault/index: the cursor cannot be read']);
});

it('gives an order to every list with a cursor', function (): void {
    $lists = array_filter(VPC_PAGES, fn (string $type): bool => array_filter(VaultPagesContract::fields($type), fn (string $text): bool => str_starts_with($text, 'VaultList<')) !== []);

    expect(array_keys(VaultPagesContract::ORDER))->toEqualCanonicalizing(array_keys($lists));
});

it('gives the apps the reviewed fields, each with a word on who gets it, and no others', function (): void {
    $wrong = [];
    foreach (VPC_SCHEMAS as $name => $reviewed) {
        $schema = vpcSchema($name);
        $fields = vpcSchemaFields($schema);
        $found = array_map(vpcSchemaText(...), $fields);
        ksort($found);
        ksort($reviewed);
        expect($found)->toBe($reviewed, $name)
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

it('walks into the items of a list and into joined schemas', function (): void {
    $schema = ['properties' => ['pages' => ['type' => 'array', 'items' => ['properties' => ['file_id' => ['type' => 'string'], 'sha256' => ['type' => 'string']]]]],
        'allOf' => [['properties' => ['a' => ['type' => 'string']]]], 'oneOf' => [['properties' => ['b' => ['type' => 'string']]]]];

    expect(array_keys(vpcSchemaFields($schema)))->toEqualCanonicalizing(['pages?', 'pages.file_id?', 'pages.sha256?', 'a?', 'b?']);
});

it('keeps what is for the own side out of the schema for every reader, and says who gets the version', function (): void {
    expect(array_diff_key(VPC_SCHEMAS['VaultItemOwn'], VPC_API_ITEM, ['pages' => 1, 'may_download' => 1]))->not->toBe([])
        ->and((string) vpcSchema('VaultItemOwn')['description'])->toContain('ETag')
        ->and((string) vpcSchema('VaultItem')['description'])->toContain('no ETag');
});

it('names the same kinds of paper and of event as the code, in the types and in the API', function (): void {
    $words = function (string $type): array {
        preg_match('/export type '.$type.' =(.*?);/s', VaultPagesContract::source(), $match);
        preg_match_all("/'(\w+)'/", $match[1] ?? '', $found);

        return $found[1];
    };
    $kinds = array_column(VaultItemKind::cases(), 'value');

    expect($words('VaultItemKind'))->toEqualCanonicalizing($kinds)
        ->and($words('UploadKind'))->toEqualCanonicalizing(array_column(VaultItemKind::choices(), 'value'))
        ->and(vpcSchema('VaultItem')['properties']['kind']['enum'])->toEqualCanonicalizing($kinds)
        ->and($words('TimelineKind'))->not->toBe([])
        ->and(vpcSchema('TimelineEntry')['properties']['kind']['enum'])->toEqualCanonicalizing($words('TimelineKind'));
});

it('gives the doctor app no field that may be absent or null, and none that hints at hiding or an original PDF', function (): void {
    $wrong = [];
    foreach (array_keys(VPC_DOCTOR_SCHEMAS) as $name) {
        foreach (vpcSchemaFields(vpcSchema($name)) as $path => $field) {
            if (str_ends_with($path, '?') || in_array('null', (array) ($field['type'] ?? []), true)) {
                $wrong[] = "{$name}.{$path} may be absent or null";
            }
            foreach (VPC_NEVER_CONSOLE as $part) {
                if (str_contains($path, $part)) {
                    $wrong[] = "{$name}.{$path}";
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('takes a search word in a header, never in the address', function (): void {
    $search = vpcApi()['components']['parameters']['VaultSearch'] ?? [];
    $wrong = [];
    // The rows of the lists come with the routes; from then on this holds them to the header and to filter[...] (spec/05 1.5).
    foreach (vpcApi()['paths'] as $path => $methods) {
        if (! str_ends_with((string) $path, '/vault-items') || ! isset($methods['get'])) {
            continue;
        }
        $parameters = $methods['get']['parameters'] ?? [];
        if (! in_array('#/components/parameters/VaultSearch', array_column($parameters, '$ref'), true)) {
            $wrong[] = "{$path} does not take the search header";
        }
        foreach (array_intersect(array_column($parameters, 'name'), ['q', 'search', 'filter[q]', 'filter[search]', 'filter[title]', 'kind', 'from', 'to']) as $name) {
            $wrong[] = "{$path} takes {$name} in the address";
        }
    }

    expect([$search['name'] ?? null, $search['in'] ?? null, $search['required'] ?? null])->toBe(['X-Dorodi-Search', 'header', false])
        ->and($wrong)->toBe([])
        ->and(VaultPagesContract::source())->toContain('X-Dorodi-Search')
        ->and(VaultPagesContract::source())->not->toContain('?q=');
});

it('names the reviewed schema in every vault row that answers with a body', function (): void {
    $found = [];
    foreach (vpcApi()['paths'] as $path => $methods) {
        foreach ($methods as $method => $row) {
            // The file route answers with the picture itself, and a delete with nothing.
            if (array_intersect((array) ($row['tags'] ?? []), ['Vault', 'Vault shares']) === [] || isset($row['responses']['204']) || $path === '/vault/files/{fileId}') {
                continue;
            }
            $found["{$method} {$path}"] = vpcBodyText(vpcAnswer($row)['content']['application/json']['schema'] ?? []);
        }
    }
    $reviewed = VPC_ROWS;
    ksort($found);
    ksort($reviewed);

    expect($found)->toBe($reviewed);
});

it('promises the version of a paper to the own side only, wherever one paper is the answer', function (): void {
    foreach (['get /profiles/{id}/vault-items/{itemId}', 'post /profiles/{id}/vault-items', 'post /me/vault-items'] as $row) {
        [$method, $path] = explode(' ', $row);
        $answer = vpcAnswer(vpcApi()['paths'][$path][$method]);

        expect((string) ($answer['headers']['ETag']['description'] ?? ''))->toContain('own side only')
            ->and((string) $answer['description'])->toContain('its ETag for the own side only');
    }
});

it('pages the papers a doctor sees by cursor, and the shares not at all', function (): void {
    $takes = fn (string $path): array => array_values(array_filter(array_map(fn (array $parameter): string => basename((string) ($parameter['$ref'] ?? '')), vpcApi()['paths'][$path]['get']['parameters'] ?? [])));

    expect($takes('/doctor/shared-with-me/{id}/items'))->toBe(['Id', 'Limit', 'Cursor'])
        ->and($takes('/me/shares'))->toBe([])
        ->and($takes('/profiles/{id}/shares'))->toBe(['Id']);
});

// The page says "Ended in the last 30 days"; the server is what cuts the list.
it('names on My shares the same number of days as the server keeps', function (): void {
    preg_match('/const ENDED_DAYS = (\d+);/', (string) file_get_contents(resource_path('js/pages/patient/vault/shares.tsx')), $found);

    expect((int) ($found[1] ?? 0))->toBe(DoctorShares::ENDED_DAYS);
});
