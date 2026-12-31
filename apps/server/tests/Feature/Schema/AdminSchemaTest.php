<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IncidentFixtures;

/*
 * M11 Admin, the rest after areas (spec/02 section 12, plan-WP-05 group B, decisions 4, 5, 12, 14, 16):
 * what the database itself refuses. areas has its own file (AreasSchemaTest, lead); the settings kit tables are
 * WP-02's. No guard here depends on a count or a lock, so no two-connection race is needed (see the file header
 * of AISchemaTest for the one race-sensitive guard of group B).
 */

/** A uuid that matches no row. */
function adminMissingId(): string
{
    return (string) Str::uuid7();
}

function adminStaff(): User
{
    return User::factory()->kind('staff')->create();
}

/** @param  array<string, mixed>  $values */
function adminMetric(array $values = []): void
{
    DB::table('daily_metrics')->insert($values + ['day' => '2026-12-14', 'metric' => 'consults_done', 'dimension' => '', 'value' => 12]);
}

it('builds a row with every factory of the group, and every named state', function (): void {
    schemaAccepts(function (): void {
        foreach ([RecordingRequest::class, QualityReview::class, CmsEntry::class, CmsEntryVersion::class,
            Incident::class, IncidentEvent::class] as $model) {
            $model::factory()->create();
        }
        RecordingRequest::factory()->approved()->create();
        RecordingRequest::factory()->delivered()->create();
        RecordingRequest::factory()->closed()->create();
        QualityReview::factory()->done()->create();
        CmsEntry::factory()->published()->create();
        IncidentFixtures::closed(User::factory()->kind('staff')->create());
    });
});

describe('recording_requests', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => RecordingRequest::factory()->create($values), $constraint);
    })->with([
        'requester_kind' => [['requester_kind' => 'police'], 'recording_requests_requester_kind_check'],
        'status' => [['status' => 'pending'], 'recording_requests_status_check'],
        'delivery_method' => [['delivery_method' => 'email'], 'recording_requests_delivery_method_check'],
        'approved without an approver' => [['status' => 'approved'], 'recording_requests_approved_check'],
        'delivered without an approver' => [['status' => 'delivered', 'delivered_at' => CarbonImmutable::now(), 'delivery_method' => 'stream_link'], 'recording_requests_approved_check'],
        'missing recording' => [['recording_id' => adminMissingId()], 'recording_requests_recording_id_foreign'],
        'missing requester' => [['requested_by' => adminMissingId()], 'recording_requests_requested_by_foreign'],
        'missing approver' => [['approved_by' => adminMissingId()], 'recording_requests_approved_by_foreign'],
    ]);

    it('refuses a delivered request without its time or method, and a closed one without its time', function (): void {
        schemaRefuses(fn () => RecordingRequest::factory()->delivered()->create(['delivered_at' => null]), 'recording_requests_delivered_check');
        schemaRefuses(fn () => RecordingRequest::factory()->delivered()->create(['delivery_method' => null]), 'recording_requests_delivered_check');
        schemaRefuses(fn () => RecordingRequest::factory()->closed()->create(['closed_at' => null]), 'recording_requests_closed_check');
        schemaRefuses(fn () => RecordingRequest::factory()->closed()->create(['approved_by' => null]), 'recording_requests_approved_check');
    });

    it('accepts a rejected request with no approver, and an approved one by another person', function (): void {
        schemaAccepts(fn () => RecordingRequest::factory()->create(['status' => 'rejected', 'decision_reason' => 'No legal basis']));
        schemaAccepts(fn () => RecordingRequest::factory()->approved()->create());
    });

    it('refuses an approver who is the requester (spec), on insert and on update', function (): void {
        $user = adminStaff();
        $request = RecordingRequest::factory()->create(['requested_by' => $user->id, 'requester_kind' => 'internal']);

        schemaRefuses(fn () => RecordingRequest::factory()->approved()->create(['requested_by' => $user->id, 'approved_by' => $user->id]), 'recording_requests_approver_check');
        schemaRefuses(fn () => $request->update(['status' => 'approved', 'approved_by' => $user->id]), 'recording_requests_approver_check');
    });

    it('takes a replay only of the same recording (composite FK), on insert and on update', function (): void {
        $request = RecordingRequest::factory()->delivered()->create();
        $own = RecordingReplay::factory()->create(['recording_id' => $request->recording_id]);
        $other = RecordingReplay::factory()->create([]);

        schemaAccepts(fn () => $request->update(['replay_id' => $own->id]));
        schemaRefuses(fn () => $request->update(['replay_id' => $other->id]), 'recording_requests_replay_recording_foreign');
        schemaRefuses(fn () => RecordingRequest::factory()->delivered()->create(['replay_id' => $other->id]), 'recording_requests_replay_recording_foreign');
        // Moving the request to another recording while it names a replay of the first is refused too.
        schemaRefuses(fn () => DB::table('recording_requests')->where('id', $request->id)->update(['recording_id' => $other->recording_id]), 'recording_requests_replay_recording_foreign');
    });

    it('keeps the request and its recording when the expired replay is removed (SET NULL on replay_id only)', function (): void {
        $request = RecordingRequest::factory()->delivered()->create();
        $replay = RecordingReplay::factory()->create(['recording_id' => $request->recording_id]);
        $request->update(['replay_id' => $replay->id]);

        $replay->delete();

        $fresh = $request->fresh();
        expect($fresh?->replay_id)->toBeNull()
            ->and($fresh?->recording_id)->toBe($request->recording_id)
            ->and($fresh?->status)->toBe('delivered');
    });

    it('keeps the recording, the requester and the approver (RESTRICT)', function (): void {
        $request = RecordingRequest::factory()->approved()->create();

        schemaRefuses(fn () => Recording::query()->whereKey($request->recording_id)->delete(), 'recording_requests_recording_id_foreign');
        schemaRefuses(fn () => User::query()->whereKey($request->requested_by)->delete(), 'recording_requests_requested_by_foreign');
        schemaRefuses(fn () => User::query()->whereKey($request->approved_by)->delete(), 'recording_requests_approved_by_foreign');
    });
});

describe('quality_reviews', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => QualityReview::factory()->create($values), $constraint);
    })->with([
        'status' => [['status' => 'open'], 'quality_reviews_status_check'],
        'score above 100' => [['total_score' => 101, 'scores' => ['history' => 'yes'], 'status' => 'done', 'done_at' => CarbonImmutable::now()], 'quality_reviews_total_score_check'],
        'negative score' => [['total_score' => -1, 'scores' => ['history' => 'yes'], 'status' => 'done', 'done_at' => CarbonImmutable::now()], 'quality_reviews_total_score_check'],
        'done without points' => [['status' => 'done', 'done_at' => CarbonImmutable::now()], 'quality_reviews_done_check'],
        'scores not an object' => [['scores' => [4, 5], 'total_score' => 90, 'status' => 'done', 'done_at' => CarbonImmutable::now()], 'quality_reviews_scores_check'],
        'missing consult' => [['consult_id' => adminMissingId()], 'quality_reviews_consult_id_foreign'],
        'missing reviewer' => [['reviewer_id' => adminMissingId()], 'quality_reviews_reviewer_id_foreign'],
    ]);

    it('accepts the score edges 0 and 100', function (): void {
        schemaAccepts(fn () => QualityReview::factory()->done()->create(['total_score' => 0]));
        schemaAccepts(fn () => QualityReview::factory()->done()->create(['total_score' => 100]));
    });

    it('reviews a consult once per reviewer', function (): void {
        $review = QualityReview::factory()->create();

        schemaRefuses(fn () => QualityReview::factory()->create(['consult_id' => $review->consult_id, 'reviewer_id' => $review->reviewer_id]), 'quality_reviews_consult_reviewer_unique');
        schemaAccepts(fn () => QualityReview::factory()->create(['consult_id' => $review->consult_id]));
    });

    it('keeps the comments encrypted', function (): void {
        $review = QualityReview::factory()->done()->create(['comments_enc' => 'Missed the allergy question']);

        expect(DB::table('quality_reviews')->where('id', $review->id)->value('comments_enc'))->not->toContain('allergy')
            ->and($review->fresh()?->comments_enc)->toBe('Missed the allergy question');
    });

    it('keeps the consult and the reviewer (RESTRICT)', function (): void {
        $review = QualityReview::factory()->create();

        schemaRefuses(fn () => Consult::query()->whereKey($review->consult_id)->delete(), 'quality_reviews_consult_id_foreign');
        schemaRefuses(fn () => User::query()->whereKey($review->reviewer_id)->delete(), 'quality_reviews_reviewer_id_foreign');
    });
});

describe('cms_entries and cms_entry_versions', function (): void {
    it('refuses entry values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CmsEntry::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'banner'], 'cms_entries_kind_check'],
        'locale' => [['locale' => 'fr'], 'cms_entries_locale_check'],
        'status' => [['status' => 'scheduled'], 'cms_entries_status_check'],
        'published without a version' => [['status' => 'published', 'published_at' => CarbonImmutable::now()], 'cms_entries_published_check'],
        'missing published version' => [['published_version_id' => adminMissingId()], 'cms_entries_published_version_foreign'],
    ]);

    it('refuses a published entry without its time', function (): void {
        $entry = CmsEntry::factory()->create();
        $version = CmsEntryVersion::factory()->create(['entry_id' => $entry->id]);

        schemaRefuses(fn () => $entry->update(['status' => 'published', 'published_version_id' => $version->id]), 'cms_entries_published_check');
        schemaAccepts(fn () => $entry->update(['status' => 'published', 'published_version_id' => $version->id, 'published_at' => CarbonImmutable::now()]));
    });

    it('keeps one entry per kind, slug and locale', function (): void {
        $entry = CmsEntry::factory()->create(['kind' => 'page', 'slug' => 'about', 'locale' => 'en']);

        schemaRefuses(fn () => CmsEntry::factory()->create(['kind' => 'page', 'slug' => 'about', 'locale' => 'en']), 'cms_entries_kind_slug_locale_unique');
        schemaAccepts(fn () => CmsEntry::factory()->create(['kind' => 'page', 'slug' => 'about', 'locale' => 'bn']));
        schemaAccepts(fn () => CmsEntry::factory()->create(['kind' => 'post', 'slug' => 'about', 'locale' => 'en']));
        expect($entry->exists)->toBeTrue();
    });

    it('publishes only a version of the same entry (composite FK), on insert and on update', function (): void {
        $entry = CmsEntry::factory()->published()->create();
        $otherVersion = CmsEntryVersion::factory()->create();

        schemaRefuses(fn () => $entry->update(['published_version_id' => $otherVersion->id]), 'cms_entries_published_version_foreign');
        schemaRefuses(fn () => CmsEntry::factory()->create([
            'status' => 'published', 'published_version_id' => $otherVersion->id, 'published_at' => CarbonImmutable::now(),
        ]), 'cms_entries_published_version_foreign');
    });

    it('refuses version values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CmsEntryVersion::factory()->create($values), $constraint);
    })->with([
        'version 0' => [['version' => 0], 'cms_entry_versions_version_check'],
        'blocks not a list' => [['blocks' => ['type' => 'paragraph']], 'cms_entry_versions_blocks_check'],
        'seo not an object' => [['seo' => ['a', 'b']], 'cms_entry_versions_seo_check'],
        'missing entry' => [['entry_id' => adminMissingId()], 'cms_entry_versions_entry_id_foreign'],
        'missing editor' => [['edited_by' => adminMissingId()], 'cms_entry_versions_edited_by_foreign'],
    ]);

    it('numbers versions once per entry', function (): void {
        $version = CmsEntryVersion::factory()->create();

        schemaRefuses(fn () => CmsEntryVersion::factory()->create(['entry_id' => $version->entry_id, 'version' => $version->version]), 'cms_entry_versions_entry_version_unique');
        schemaAccepts(fn () => CmsEntryVersion::factory()->create(['entry_id' => $version->entry_id, 'version' => $version->version + 1]));
    });

    it('keeps the published version (the retention job removes only older ones) and the editor (RESTRICT)', function (): void {
        $entry = CmsEntry::factory()->published()->create();
        $older = CmsEntryVersion::query()->whereKey($entry->published_version_id)->firstOrFail();
        $newer = CmsEntryVersion::factory()->create(['entry_id' => $entry->id, 'version' => $older->version + 1]);
        $entry->update(['published_version_id' => $newer->id]);

        // plan-WP-09 decision 40: the delete guard speaks before the foreign key (both refuse).
        schemaRefuses(fn () => $newer->delete(), 'cms_entry_versions_delete_guard');
        schemaRefuses(fn () => User::query()->whereKey($newer->edited_by)->delete(), 'cms_entry_versions_edited_by_foreign');
        schemaAccepts(fn () => $older->delete());
    });

    it('removes an entry with its versions, the published one included (CASCADE through the cycle)', function (): void {
        $entry = CmsEntry::factory()->published()->create();
        CmsEntryVersion::factory()->create(['entry_id' => $entry->id, 'version' => 2]);

        schemaAccepts(fn () => $entry->delete());

        expect(CmsEntryVersion::query()->where('entry_id', $entry->id)->count())->toBe(0);
    });
});

describe('incidents', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Incident::factory()->create($values), $constraint);
    })->with([
        'severity' => [['severity' => 'critical'], 'incidents_severity_check'],
        'status' => [['status' => 'open'], 'incidents_status_check'],
        'missing reporter' => [['reported_by' => adminMissingId()], 'incidents_reported_by_foreign'],
        'missing consult' => [['consult_id' => adminMissingId()], 'incidents_consult_id_foreign'],
        'missing person' => [['person_id' => adminMissingId()], 'incidents_person_id_foreign'],
    ]);

    it('keeps incident numbers unique', function (): void {
        $incident = Incident::factory()->create();

        schemaRefuses(fn () => Incident::factory()->create(['number' => $incident->number]), 'incidents_number_unique');
    });

    it('keeps the description, root cause and actions encrypted', function (): void {
        $lead = User::factory()->kind('staff')->create();
        $incident = IncidentFixtures::step(IncidentFixtures::taken($lead, ['description_enc' => 'Wrong dose shown']), 'action_taken', $lead, ['root_cause_enc' => 'Unit mix-up', 'actions_enc' => 'Unit label fixed']);
        $raw = DB::table('incidents')->where('id', $incident->id)->first();

        expect($raw->description_enc)->not->toContain('Wrong dose')
            ->and($raw->root_cause_enc)->not->toContain('Unit mix-up')
            ->and($raw->actions_enc)->not->toContain('Unit label')
            ->and($incident->fresh()?->root_cause_enc)->toBe('Unit mix-up');
    });

    it('keeps the reporter, consult and person (RESTRICT) and forgets a removed investigator (SET NULL)', function (): void {
        $investigator = adminStaff();
        $consult = Consult::factory()->create();
        // A person with nothing else pointing at them, so the refusal can only come from incidents.
        $person = Person::factory()->create();
        Incident::factory()->create(['person_id' => $person->id]);
        $incident = Incident::factory()->create(['consult_id' => $consult->id]);
        // Without a line, which would keep its writer.
        $incident->update(['status' => 'investigating', 'investigator_id' => $investigator->id]);

        schemaRefuses(fn () => User::query()->whereKey($incident->reported_by)->delete(), 'incidents_reported_by_foreign');
        schemaRefuses(fn () => Consult::query()->whereKey($consult->id)->delete(), 'incidents_consult_id_foreign');
        schemaRefuses(fn () => Person::query()->whereKey($person->id)->delete(), 'incidents_person_id_foreign');

        $investigator->delete();

        expect($incident->fresh()?->investigator_id)->toBeNull();
    });
});

describe('incident_events', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => IncidentEvent::factory()->create($values), $constraint);
    })->with([
        'from_status' => [['from_status' => 'open'], 'incident_events_from_status_check'],
        'to_status' => [['to_status' => 'done'], 'incident_events_to_status_check'],
        'no to_status' => [['to_status' => null], 'null value in column "to_status"'],
        'missing incident' => [['incident_id' => adminMissingId()], 'incident_events_incident_id_foreign'],
        'missing user' => [['by_user_id' => adminMissingId()], 'incident_events_by_user_id_foreign'],
    ]);

    it('accepts the first event with no from_status, and a move between two statuses', function (): void {
        schemaAccepts(fn () => IncidentEvent::factory()->create(['from_status' => null, 'to_status' => 'reported']));
        schemaAccepts(fn () => IncidentEvent::factory()->create(['from_status' => 'reported', 'to_status' => 'investigating']));
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused', function (): void {
        $event = IncidentEvent::factory()->create(['note_enc' => 'Opened']);

        schemaRefuses(fn () => DB::table('incident_events')->where('id', $event->id)->update(['to_status' => 'closed']), 'append-only table incident_events');
        schemaRefuses(fn () => DB::table('incident_events')->where('id', $event->id)->delete(), 'append-only table incident_events');
        // The check at the commit waits for this event otherwise, and PostgreSQL refuses before our rule does.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        schemaRefuses(fn () => DB::statement('TRUNCATE incident_events'), 'append-only table incident_events');
    });

    it('keeps an incident with its history, and the author (RESTRICT)', function (): void {
        $event = IncidentEvent::factory()->create();

        schemaRefuses(fn () => Incident::query()->whereKey($event->incident_id)->delete(), 'incidents: rows leave only by retention');
        schemaRefuses(fn () => User::query()->whereKey($event->by_user_id)->delete(), 'incident_events_by_user_id_foreign');
    });

    it('keeps the note encrypted', function (): void {
        $event = IncidentEvent::factory()->create(['note_enc' => 'Called the patient back']);

        expect(DB::table('incident_events')->where('id', $event->id)->value('note_enc'))->not->toContain('patient back')
            ->and($event->fresh()?->note_enc)->toBe('Called the patient back');
    });
});

describe('daily_metrics', function (): void {
    it('is keyed by (day, metric, dimension) with no id, and dimension defaults to the empty string', function (): void {
        DB::table('daily_metrics')->insert(['day' => '2026-12-14', 'metric' => 'consults_done', 'value' => 5]);

        expect(DB::table('daily_metrics')->value('dimension'))->toBe('');
        schemaRefuses(fn () => adminMetric(), 'daily_metrics_pkey');
        schemaAccepts(fn () => adminMetric(['dimension' => 'barguna-sadar']));
        schemaAccepts(fn () => adminMetric(['day' => '2026-12-15']));
        schemaAccepts(fn () => adminMetric(['metric' => 'complaints_open']));
    });

    it('takes a signed value (decision 16: a metric, not money) and upserts by its key', function (): void {
        adminMetric(['metric' => 'wallet_net_taka', 'value' => -250]);
        DB::table('daily_metrics')->upsert(
            [['day' => '2026-12-14', 'metric' => 'wallet_net_taka', 'dimension' => '', 'value' => 300]],
            ['day', 'metric', 'dimension'], ['value'],
        );

        expect(DB::table('daily_metrics')->where('metric', 'wallet_net_taka')->pluck('value')->all())->toBe([300]);
    });

    it('refuses a metric name that is not a lower-case key', function (string $metric): void {
        schemaRefuses(fn () => adminMetric(['metric' => $metric]), 'daily_metrics_metric_check');
    })->with(['', 'Consults Done', '1st_metric']);
});
