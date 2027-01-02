<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use App\Modules\Education\Models\HealthVideoTopic;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommittedChild;
use Tests\Support\DatabaseHardening;

/*
 * Health videos of doctors (plan-WP-23 "Database first"), migrations 2026_12_25_023000, 023010 and 023020:
 * - 023000: the state `ready`, the film that may be missing, a review that counts for one film, nothing changes while a
 *   doctor's video waits or is seen, a person looks again after a staff "no", the public switch with subtitles;
 * - 023010: uploads in pieces and the runs that make the two versions, one active run in the whole table;
 * - 023020: the promises of the uploader and every round of the approval, both frozen, with a door for samples.
 * Everything by raw SQL: no Action stands in between.
 */

const WP23_MIGRATIONS = [
    '2026_12_25_023000_add_video_ready_state',
    '2026_12_25_023010_create_video_upload_tables',
    '2026_12_25_023020_create_video_review_tables',
];

const WP23_STATES = ['draft', 'processing', 'failed', 'ready', 'in_review', 'rejected', 'published', 'unpublished'];

const WP23_CHECKS = [
    'watched_to_end' => true, 'no_wrong_advice' => true, 'no_cure_promise' => true,
    'no_advertising' => true, 'nobody_shown' => true, 'topic_and_language' => true,
];

function wp23Staff(): string
{
    return User::factory()->kind('staff')->create()->id;
}

function wp23At(string $status, string $publisher = 'doctor'): HealthVideo
{
    $factory = $publisher === 'company' ? HealthVideo::factory()->company() : HealthVideo::factory();

    return $factory->at($status)->create()->refresh();
}

/** @param array<string, mixed> $values */
function wp23Set(HealthVideo $video, array $values): void
{
    DB::table('health_videos')->where('id', $video->id)->update($values);
}

/** A time of this second and later, with microseconds: the query builder would cut a Carbon value. */
function wp23Time(int $seconds = 0): string
{
    return (string) DB::scalar('SELECT clock_timestamp() + make_interval(secs => ?)', [$seconds]);
}

/** @return array<string, mixed> what the move into $to needs, so that a test varies the move only */
function wp23Into(string $to, string $from): array
{
    $noReview = ['reviewed_at' => null, 'reviewed_by' => null];

    return ['status' => $to] + match ($to) {
        'draft' => $noReview + ['source_file_id' => null, 'duration_seconds' => null, 'cover_file_id' => null, 'caption_file_id' => null],
        'processing', 'ready' => $noReview,
        'failed' => ['fail_code' => 'damaged'],
        'in_review' => ['submitted_at' => wp23Time(60)],
        'published' => ['published_at' => wp23Time()] + ($from === 'in_review' ? ['reviewed_at' => wp23Time(120), 'reviewed_by' => wp23Staff()] : []),
        'rejected' => ['review_note' => 'Please name a source', 'reviewed_at' => wp23Time(120), 'reviewed_by' => wp23Staff()],
        'unpublished' => ['unpublished_at' => wp23Time(), 'unpublished_by' => wp23Staff(), 'unpublish_reason' => 'Old advice'],
    } + ($from === 'failed' ? ['fail_code' => null] : []);
}

function wp23Move(HealthVideo $video, string $to, array $over = []): void
{
    $from = (string) DB::table('health_videos')->where('id', $video->id)->value('status');
    wp23Set($video, [...wp23Into($to, $from), ...$over]);
}

/** Runs $write and takes it back: null when the database let it pass, else its message. */
function wp23Refusal(Closure $write): ?string
{
    DB::beginTransaction();
    try {
        $write();

        return null;
    } catch (QueryException $e) {
        return $e->getMessage();
    } finally {
        DB::rollBack();
    }
}

/** A doctor's video that was approved and published, or sent back, with its row in the record of the approvals. */
function wp23Decided(HealthVideo $video, string $decision): void
{
    DB::table('health_video_reviews')->insert([
        'video_id' => $video->id, 'row_version' => (string) ETag::of('health_videos', $video->id),
        'source_file_id' => DB::table('health_videos')->where('id', $video->id)->value('source_file_id'),
        'reviewer_id' => wp23Staff(), 'decision' => $decision,
        'checks' => json_encode(WP23_CHECKS, JSON_THROW_ON_ERROR), 'note' => $decision === 'sent_back' ? 'Please name a source' : null,
        'decided_at' => wp23Time(),
    ]);
    wp23Move($video, $decision === 'approved' ? 'published' : 'rejected');
}

function wp23Migration(int $number): object
{
    return require database_path('migrations/'.WP23_MIGRATIONS[$number].'.php');
}

/** @return array<string, list<string>> everything a migration may leave behind or forget */
function wp23World(): array
{
    $names = fn (string $sql): array => array_column(DB::select($sql), 'name');

    return [
        'columns' => $names("SELECT table_name || '.' || column_name || ' ' || is_nullable || ' ' || coalesce(column_default, '') AS name FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name LIKE 'health_video%' ORDER BY 1"),
        'constraints' => $names("SELECT conrelid::regclass || '.' || conname || ' ' || pg_get_constraintdef(oid) AS name FROM pg_constraint
            WHERE conrelid::regclass::text LIKE 'health_video%' ORDER BY 1"),
        'indexes' => $names("SELECT indexdef AS name FROM pg_indexes WHERE schemaname = 'public' AND tablename LIKE 'health_video%' ORDER BY 1"),
        'triggers' => $names("SELECT pg_get_triggerdef(oid) AS name FROM pg_trigger WHERE tgrelid::regclass::text LIKE 'health_video%' AND NOT tgisinternal ORDER BY 1"),
        'functions' => $names("SELECT md5(prosrc) || ' ' || proname AS name FROM pg_proc WHERE proname LIKE 'health_video%' ORDER BY proname"),
    ];
}

describe('the states', function (): void {
    it('lets a video of a doctor go exactly these ways', function (string $from, array $allowed): void {
        $video = wp23At($from);
        HealthVideoFactory::readyRenditions($video);

        foreach (array_diff(WP23_STATES, [$from]) as $to) {
            $refusal = wp23Refusal(fn () => wp23Move($video, $to));
            if (in_array($to, $allowed, true)) {
                expect($refusal)->toBeNull("{$from} to {$to}: {$refusal}");
            } else {
                expect($refusal)->toContain("health video {$video->id} may not move from {$from} to {$to}");
            }
        }
    })->with([
        'draft' => ['draft', ['processing']],
        'processing' => ['processing', ['ready', 'failed']],
        'failed' => ['failed', ['processing', 'draft']],
        'ready' => ['ready', ['in_review', 'published', 'draft']],
        'in review' => ['in_review', ['published', 'rejected', 'ready']],
        'sent back' => ['rejected', ['ready', 'draft']],
        'published' => ['published', ['unpublished']],
        // Taken off by staff: ready, but see the rules about a second look below.
        'taken off' => ['unpublished', ['ready', 'draft']],
    ]);

    it('lets a video of the company go exactly these ways, never through a review', function (string $from, array $allowed): void {
        $video = wp23At($from, 'company');
        HealthVideoFactory::readyRenditions($video);

        foreach (array_diff(WP23_STATES, [$from]) as $to) {
            $refusal = wp23Refusal(fn () => wp23Move($video, $to));
            if (in_array($to, $allowed, true)) {
                expect($refusal)->toBeNull("{$from} to {$to}: {$refusal}");
            } else {
                expect($refusal)->toMatch('/may not move from|a company video is never reviewed/');
            }
        }
    })->with([
        'draft' => ['draft', ['processing']],
        'processing' => ['processing', ['published', 'failed']],
        'failed' => ['failed', ['processing', 'draft']],
        'published' => ['published', ['unpublished']],
        'taken off' => ['unpublished', ['published', 'draft']],
    ]);

    it('is not born ready', function (): void {
        schemaRefuses(fn () => HealthVideo::factory()->create(['status' => 'ready']), 'a health video is created draft, not ready');
    });

    it('is ready only when both versions exist', function (): void {
        $video = wp23At('processing');
        HealthVideoRendition::factory()->ready()->create(['video_id' => $video->id]);

        schemaRefuses(fn () => wp23Move($video, 'ready'), 'both renditions (standard and low_data) must be ready');
        HealthVideoRendition::factory()->lowData()->ready()->create(['video_id' => $video->id]);
        schemaAccepts(fn () => wp23Move($video, 'ready'));
    });

    it('needs a new time of sending for every round', function (): void {
        $video = wp23At('in_review');
        $sent = DB::table('health_videos')->where('id', $video->id)->value('submitted_at');
        wp23Move($video, 'ready');

        schemaRefuses(fn () => wp23Move($video, 'in_review', ['submitted_at' => $sent]), 'entering review needs a new submitted_at');
        schemaAccepts(fn () => wp23Move($video, 'in_review'));
    });

    it('names why it failed, from the fixed list, exactly while it failed', function (): void {
        $video = wp23At('processing');

        schemaRefuses(fn () => wp23Move($video, 'failed', ['fail_code' => null]), 'health_videos_fail_code_check');
        schemaRefuses(fn () => wp23Move($video, 'failed', ['fail_code' => 'exit 137']), 'health_videos_fail_code_list_check');
        schemaRefuses(fn () => wp23Set($video, ['fail_code' => 'damaged']), 'health_videos_fail_code_check');
        wp23Move($video, 'failed');
        schemaRefuses(fn () => wp23Set($video, ['status' => 'processing']), 'health_videos_fail_code_check');
        schemaAccepts(fn () => wp23Move($video, 'processing'));
        schemaAccepts(fn () => wp23Move(wp23At('processing'), 'failed', ['fail_code' => 'film_closed']));
        schemaAccepts(fn () => wp23Run(wp23At('processing'), 'failed', ['fail_code' => 'film_closed']));
    });

    it('is not published with a film that shows a person who may not be shown, under no title and from no state', function (string $from, string $publisher): void {
        $marked = wp23At('unpublished');
        $video = wp23At($from, $publisher);
        // Two files, one film: the same SHA-256.
        DB::statement('UPDATE files SET sha256 = (SELECT f.sha256 FROM files f WHERE f.id = ?::uuid) WHERE id = ?::uuid', [$marked->source_file_id, $video->source_file_id]);
        if ($from === 'processing') {
            HealthVideoFactory::readyRenditions($video);
        }
        expect(wp23Refusal(fn () => wp23Move($video, 'published')))->toBeNull();
        wp23Set($marked, ['person_shown_at' => wp23Time()]);

        schemaRefuses(fn () => wp23Move($video, 'published'), "health video {$video->id}: its film shows a person who may not be shown, it is never published again");
    })->with([['ready', 'doctor'], ['in_review', 'doctor'], ['processing', 'company'], ['unpublished', 'company']]);
});

describe('the film', function (): void {
    it('may be missing before it has arrived, and never in a state that shows one', function (): void {
        $video = HealthVideo::factory()->create(['source_file_id' => null]);
        schemaAccepts(fn () => wp23Move($video, 'processing'));
        schemaAccepts(fn () => wp23Move($video, 'failed'));
        wp23Move($video, 'processing');
        HealthVideoFactory::readyRenditions($video);

        schemaRefuses(fn () => wp23Move($video, 'ready'), 'health_videos_source_check');
    });

    it('arrives once, while the video is prepared, and never in another state', function (): void {
        $film = HealthVideoFactory::sampleFileId();
        $never = 'health_videos: the film arrives once, in processing, and goes only when another film is chosen';
        $video = HealthVideo::factory()->create(['source_file_id' => null]);

        schemaRefuses(fn () => wp23Set($video, ['source_file_id' => $film]), $never);
        wp23Move($video, 'processing');
        schemaAccepts(fn () => wp23Set($video, ['source_file_id' => $film]));
        schemaRefuses(fn () => wp23Set($video, ['source_file_id' => HealthVideoFactory::sampleFileId()]), $never);
        schemaRefuses(fn () => wp23Set($video, ['source_file_id' => null]), $never);
        foreach (['failed', 'ready', 'in_review', 'rejected', 'published', 'unpublished'] as $status) {
            $other = wp23At($status);
            schemaRefuses(fn () => wp23Set($other, ['source_file_id' => $film]), $never);
            schemaRefuses(fn () => wp23Set($other, ['source_file_id' => null]), $never);
        }
    });

    it('is set free by "another film" from all four states: old film, picture, subtitles and versions go', function (string $from): void {
        $video = wp23At($from);
        HealthVideoFactory::readyRenditions($video);
        $old = [
            'source_file_id' => $video->source_file_id, 'duration_seconds' => 180,
            'cover_file_id' => HealthVideoFactory::sampleFileId(), 'caption_file_id' => HealthVideoFactory::sampleFileId(),
        ];
        wp23Set($video, ['cover_file_id' => $old['cover_file_id'], 'caption_file_id' => $old['caption_file_id']]);

        foreach (array_keys($old) as $column) {
            // Each of the four alone holds the door shut.
            schemaRefuses(fn () => wp23Move($video, 'draft', [$column => $old[$column]]), 'another film: source_file_id, duration_seconds, cover_file_id and caption_file_id must be empty');
        }
        schemaAccepts(function () use ($video): void {
            wp23Move($video, 'draft');
            expect(HealthVideoRendition::query()->where('video_id', $video->id)->delete())->toBe(2);
        });

        // The new film goes the whole way.
        wp23Move($video, 'processing');
        wp23Set($video, ['source_file_id' => HealthVideoFactory::sampleFileId(), 'duration_seconds' => 60]);
        schemaRefuses(fn () => wp23Move($video, 'ready'), 'both renditions (standard and low_data) must be ready');
        HealthVideoFactory::readyRenditions($video);
        schemaAccepts(fn () => wp23Move($video, 'ready'));
        expect($video->refresh()->cover_file_id)->toBeNull()->and($video->caption_file_id)->toBeNull();
    })->with(['ready', 'rejected', 'unpublished', 'failed']);

    it('says when the original went, and cannot say so without one', function (): void {
        schemaAccepts(fn () => wp23Set(wp23At('published'), ['source_removed_at' => wp23Time()]));
        schemaRefuses(fn () => wp23Set(HealthVideo::factory()->create(['source_file_id' => null]), ['source_removed_at' => wp23Time()]), 'health_videos_source_removed_check');
    });

    it('stays for good where it is once its files are gone', function (string $status): void {
        $video = wp23At($status);
        schemaAccepts(fn () => wp23Set($video, ['files_removed_at' => wp23Time()]));
        schemaRefuses(fn () => wp23Set($video, ['files_removed_at' => wp23Time()]), 'its files are gone, it stays '.$status);

        foreach (['ready', 'draft'] as $to) {
            expect(wp23Refusal(fn () => wp23Move($video, $to)))->toContain('its files are gone, it stays '.$status);
            expect(wp23Refusal(fn () => wp23Move($video, $to, ['files_removed_at' => null])))->toContain('its files are gone, it stays '.$status);
        }
        schemaRefuses(fn () => wp23Set($video, ['files_removed_at' => null]), 'its files are gone, it stays '.$status);
    })->with(['rejected', 'unpublished']);

    it('never loses the files of a video in another state', function (string $status): void {
        schemaRefuses(fn () => wp23Set(wp23At($status), ['files_removed_at' => wp23Time()]), 'health_videos_files_removed_check');
    })->with(['draft', 'processing', 'failed', 'ready', 'in_review', 'published']);
});

describe('a person who may not be shown', function (): void {
    it('is marked only where staff said no, once and for good', function (string $status): void {
        $video = wp23At($status);
        schemaAccepts(fn () => wp23Set($video, ['person_shown_at' => wp23Time()]));

        schemaRefuses(fn () => wp23Set($video, ['person_shown_at' => null]), "health video {$video->id}: the mark that a person is shown stays");
        schemaRefuses(fn () => wp23Set($video, ['person_shown_at' => wp23Time(9)]), "health video {$video->id}: the mark that a person is shown stays");
        foreach (['ready', 'draft'] as $to) {
            expect(wp23Refusal(fn () => wp23Move($video, $to)))->toContain('its film is closed, it stays '.$status)
                ->and(wp23Refusal(fn () => wp23Move($video, $to, ['person_shown_at' => null])))->toContain('the mark that a person is shown stays');
        }
        // The clean-up empties the cover and the subtitles, takes the versions and says when.
        schemaAccepts(function () use ($video): void {
            DB::table('health_video_renditions')->where('video_id', $video->id)->delete();
            wp23Set($video, ['cover_file_id' => null, 'caption_file_id' => null, 'source_removed_at' => wp23Time(), 'files_removed_at' => wp23Time()]);
        });
    })->with(['rejected', 'unpublished']);

    it('may be marked in the statement that takes the video off', function (): void {
        $video = wp23At('published', 'company');
        schemaAccepts(fn () => wp23Move($video, 'unpublished', ['person_shown_at' => wp23Time()]));
        expect(wp23Refusal(fn () => wp23Move($video, 'published')))->toContain('its film is closed, it stays unpublished');
    });

    it('keeps a reason only with the mark, and never another one', function (): void {
        $video = wp23At('unpublished');
        schemaRefuses(fn () => wp23Set($video, ['person_shown_reason' => 'A patient is seen']), 'health_videos_person_shown_reason_check');
        foreach (['abcd', '  ab  ', str_repeat('a', 501)] as $reason) {
            schemaRefuses(fn () => wp23Set($video, ['person_shown_at' => wp23Time(), 'person_shown_reason' => $reason]), 'health_videos_person_shown_reason_check');
        }
        schemaAccepts(fn () => wp23Set($video, ['person_shown_at' => wp23Time(), 'person_shown_reason' => 'A patient is seen']));
        schemaRefuses(fn () => wp23Set($video, ['person_shown_reason' => 'Something else']), 'the mark that a person is shown stays');
    });

    it('takes a video its doctor has back to "sent back", only with the mark and only for a film that was sent', function (): void {
        $video = wp23At('ready');
        $marked = ['status' => 'rejected', 'person_shown_at' => wp23Time()];
        $sent = fn (string $film): bool => DB::table('health_video_statements')->insert(['video_id' => $video->id, 'user_id' => $video->uploaded_by,
            'source_file_id' => $film, 'wording_version' => 'v1', 'accepted_at' => wp23Time()]);

        schemaRefuses(fn () => wp23Set($video, $marked), "health video {$video->id} may not move from ready to rejected");
        $sent(HealthVideoFactory::sampleFileId());
        schemaRefuses(fn () => wp23Set($video, $marked), "health video {$video->id} may not move from ready to rejected");

        $sent($video->source_file_id);
        schemaRefuses(fn () => wp23Set($video, ['status' => 'rejected', 'review_note' => 'Please name a source']), "health video {$video->id} may not move from ready to rejected");
        schemaAccepts(fn () => wp23Set($video, $marked));
        expect(wp23Refusal(fn () => wp23Move($video, 'ready')))->toContain('its film is closed, it stays rejected');
    });

    it('still asks for a note when a reviewer sends a video back', function (): void {
        schemaRefuses(fn () => wp23Move(wp23At('in_review'), 'rejected', ['review_note' => null]), 'health_videos_review_note_check');
    });

    it('is never marked in another state', function (string $status): void {
        schemaRefuses(fn () => wp23Set(wp23At($status), ['person_shown_at' => wp23Time()]), 'health_videos_person_shown_check');
    })->with(['draft', 'processing', 'failed', 'ready', 'in_review', 'published']);
});

describe('what somebody approves or watches does not move', function (): void {
    it('refuses every change of a doctor\'s video that waits or can be seen', function (string $status): void {
        $video = wp23At($status);
        $changes = [
            'title' => 'Another title', 'description' => 'Other words', 'topic_id' => HealthVideoTopic::factory()->create()->id, 'language' => 'en',
            'cover_file_id' => HealthVideoFactory::sampleFileId(), 'caption_file_id' => HealthVideoFactory::sampleFileId(), 'has_speech' => false,
        ];

        foreach ($changes as $column => $value) {
            schemaRefuses(fn () => wp23Set($video, [$column => $value]), "health video {$video->id} is {$status}: nothing in it changes");
        }
        // Not in the statement that takes it out either.
        $out = $status === 'in_review' ? 'ready' : 'unpublished';
        schemaRefuses(fn () => wp23Move($video, $out, ['title' => 'Another title']), "health video {$video->id} is {$status}: nothing in it changes");
        // Counting, the yes to the website and the clean-up of the original are no change of the video.
        schemaAccepts(fn () => wp23Set($video, ['play_count' => 5, 'public_allowed' => true]));
    })->with(['in_review', 'published']);

    it('lets a doctor change everything while nobody watches it', function (string $status): void {
        schemaAccepts(fn () => wp23Set(wp23At($status), [
            'title' => 'Another title', 'description' => 'Other words', 'topic_id' => HealthVideoTopic::factory()->create()->id, 'language' => 'en',
            'cover_file_id' => HealthVideoFactory::sampleFileId(), 'caption_file_id' => HealthVideoFactory::sampleFileId(), 'has_speech' => false,
        ]));
    })->with(['draft', 'processing', 'failed', 'ready', 'rejected', 'unpublished']);

    it('lets the company change a published video at once', function (): void {
        schemaAccepts(fn () => wp23Set(wp23At('published', 'company'), ['title' => 'Another title', 'caption_file_id' => HealthVideoFactory::sampleFileId()]));
    });

    it('keeps both versions of a video that is ready, waits or is seen', function (string $status, string $kind): void {
        $video = wp23At($status);
        $version = fn () => DB::table('health_video_renditions')->where('video_id', $video->id)->where('kind', $kind);

        schemaRefuses(fn () => $version()->update(['file_id' => HealthVideoFactory::sampleFileId()]), "the playlist file of a {$status} video never changes");
        schemaRefuses(fn () => $version()->update(['status' => 'processing']), "a ready rendition of a {$status} video cannot leave ready");
        schemaRefuses(fn () => $version()->delete(), "of {$status} video {$video->id} cannot be deleted");
    })->with(['ready', 'in_review', 'published'])->with(['standard', 'low_data']);

    it('frees the versions in the other states', function (string $status): void {
        $video = wp23At($status);
        HealthVideoFactory::readyRenditions($video);

        schemaAccepts(fn () => DB::table('health_video_renditions')->where('video_id', $video->id)->update(['file_id' => HealthVideoFactory::sampleFileId()]));
        schemaAccepts(fn () => DB::table('health_video_renditions')->where('video_id', $video->id)->delete());
    })->with(['processing', 'failed', 'rejected', 'unpublished']);
});

describe('a review counts for one film and one round', function (): void {
    it('is written only when a review ends', function (string $status): void {
        $video = wp23At($status);

        schemaRefuses(fn () => wp23Set($video, ['reviewed_at' => wp23Time()]), 'the review fields are written only when a review ends');
        schemaRefuses(fn () => wp23Set($video, ['reviewed_by' => wp23Staff()]), 'the review fields are written only when a review ends');
    })->with(['draft', 'processing', 'failed', 'ready', 'in_review', 'published', 'unpublished']);

    it('is emptied on the way back, or the way is shut', function (string $from, string $to, string $field): void {
        $video = wp23At('in_review');
        wp23Move($video, $from === 'rejected' ? 'rejected' : 'published');
        if ($from === 'unpublished') {
            wp23Move($video, 'unpublished', ['unpublished_by' => $video->uploaded_by]);
        }
        $old = (array) DB::table('health_videos')->where('id', $video->id)->first(['reviewed_at', 'reviewed_by']);

        schemaRefuses(fn () => wp23Move($video, $to, [$field => $old[$field]]), "health video {$video->id}: an old review must not count, reviewed_at and reviewed_by are emptied on the way to {$to}");
        schemaAccepts(fn () => wp23Move($video, $to));
    })->with(['rejected', 'unpublished'])->with(['ready', 'draft'])->with(['reviewed_at', 'reviewed_by']);

    it('is not asked for when the doctor takes the video back', function (): void {
        $video = wp23At('in_review');

        schemaAccepts(fn () => wp23Set($video, ['status' => 'ready']));
    });

    it('is asked for on the way to published and rejected', function (string $to, string $field): void {
        schemaRefuses(fn () => wp23Move(wp23At('in_review'), $to, [$field => null]), 'leaving review needs reviewed_by and a reviewed_at not before submitted_at');
    })->with(['published', 'rejected'])->with(['reviewed_at', 'reviewed_by']);
});

describe('taken off or sent back means a person looks again', function (): void {
    beforeEach(function (): void {
        $this->refused = 'staff took it off or sent it back: a person has to approve it';
    });

    it('refuses the short way when staff took it off, also when it never had a review', function (): void {
        $video = wp23At('published');
        expect(DB::table('health_video_reviews')->count())->toBe(0);
        wp23Move($video, 'unpublished');
        wp23Move($video, 'ready');

        schemaRefuses(fn () => wp23Move($video, 'published'), $this->refused);
        // Emptying the names in the same statement does not help.
        schemaRefuses(fn () => wp23Move($video, 'published', ['unpublished_at' => null, 'unpublished_by' => null]), $this->refused);
        schemaAccepts(fn () => wp23Move($video, 'in_review'));
    });

    it('lets the doctor\'s own withdrawal come back the short way', function (): void {
        $video = wp23At('published');
        wp23Move($video, 'unpublished', ['unpublished_by' => $video->uploaded_by]);
        wp23Move($video, 'ready');

        schemaAccepts(fn () => wp23Move($video, 'published'));
    });

    it('refuses the short way when the newest answer is "sent back", also for another film', function (): void {
        $video = wp23At('in_review');
        wp23Decided($video, 'sent_back');
        wp23Move($video, 'draft');
        HealthVideoRendition::query()->where('video_id', $video->id)->delete();
        wp23Move($video, 'processing');
        wp23Set($video, ['source_file_id' => HealthVideoFactory::sampleFileId()]);
        HealthVideoFactory::readyRenditions($video);
        wp23Move($video, 'ready');

        schemaRefuses(fn () => wp23Move($video, 'published'), $this->refused);
    });

    it('opens the short way again after an approval that came later', function (): void {
        $video = wp23At('published');
        wp23Move($video, 'unpublished');
        wp23Move($video, 'ready');
        wp23Move($video, 'in_review');
        wp23Decided($video, 'approved');
        wp23Move($video, 'unpublished', ['unpublished_by' => $video->uploaded_by]);
        wp23Move($video, 'ready');

        schemaAccepts(fn () => wp23Move($video, 'published'));
    });

    it('does not count an approval from before it was taken off', function (): void {
        $video = wp23At('in_review');
        wp23Decided($video, 'approved');
        wp23Move($video, 'unpublished');
        wp23Move($video, 'ready');

        schemaRefuses(fn () => wp23Move($video, 'published'), $this->refused);
    });

    it('keeps who took it off until the next publication', function (): void {
        $video = wp23At('unpublished');
        $kept = 'unpublished_at and unpublished_by change only when the video is taken off or published again';

        schemaRefuses(fn () => wp23Set($video, ['unpublished_by' => $video->uploaded_by]), $kept);
        schemaRefuses(fn () => wp23Move($video, 'ready', ['unpublished_at' => null, 'unpublished_by' => null]), $kept);
        wp23Move($video, 'ready');
        schemaRefuses(fn () => wp23Set($video, ['unpublished_at' => wp23Time(-3600)]), $kept);
        schemaRefuses(fn () => wp23Set($video, ['unpublished_at' => null]), $kept);
    });
});

describe('the public switch', function (): void {
    it('needs subtitles as soon as somebody speaks', function (): void {
        $video = wp23At('published', 'company');
        expect($video->has_speech)->toBeTrue();

        schemaRefuses(fn () => wp23Set($video, ['is_public' => true]), 'health_videos_switch_captions_check');
        schemaAccepts(fn () => wp23Set($video, ['has_speech' => false, 'is_public' => true]));
        schemaAccepts(fn () => wp23Set($video, ['caption_file_id' => HealthVideoFactory::sampleFileId(), 'has_speech' => true, 'is_public' => true]));
        schemaRefuses(fn () => wp23Set($video, ['caption_file_id' => null]), 'health_videos_switch_captions_check');
    });

    it('needs the yes of the doctor, who can take it back at any time', function (): void {
        $video = HealthVideo::factory()->at('in_review')->create(['has_speech' => false]);
        wp23Decided($video, 'approved');

        schemaRefuses(fn () => wp23Set($video, ['is_public' => true]), 'health_videos_switch_doctor_yes_check');
        schemaAccepts(fn () => wp23Set($video, ['public_allowed' => true]));
        schemaAccepts(fn () => wp23Set($video, ['is_public' => true]));
        schemaRefuses(fn () => wp23Set($video, ['public_allowed' => false]), 'health_videos_switch_doctor_yes_check');
        schemaAccepts(fn () => wp23Set($video, ['public_allowed' => false, 'is_public' => false]));
    });
});

describe('the version of the row', function (): void {
    it('moves with what a reviewer watches, and not with a count or a yes to the website', function (): void {
        $video = HealthVideo::factory()->at('in_review')->create(['has_speech' => false]);
        wp23Decided($video, 'approved');
        $page = ETag::of('health_videos', $video->id);

        wp23Set($video, ['play_count' => 7]);
        wp23Set($video, ['public_allowed' => true]);
        wp23Set($video, ['is_public' => true]);
        expect(ETag::of('health_videos', $video->id))->toBe($page);

        wp23Move($video, 'unpublished', ['is_public' => false]);
        expect(ETag::of('health_videos', $video->id))->not->toBe($page);
    });

    it('moves when a draft or a topic changes', function (string $table): void {
        $video = wp23At('draft');
        $id = match ($table) {
            'health_videos' => $video->id,
            'health_video_topics' => $video->topic_id,
        };
        $page = ETag::of($table, $id);
        DB::table($table)->where('id', $id)->update($table === 'health_videos' ? ['title' => 'Another title'] : ['name_en' => 'Another name']);

        expect(ETag::of($table, $id))->not->toBe($page);
    })->with(['health_videos', 'health_video_topics']);
});

/** @param array<string, mixed> $over */
function wp23Upload(HealthVideo $video, array $over = []): string
{
    $id = (string) Str::uuid7();
    DB::table('health_video_uploads')->insert([
        'id' => $id, 'video_id' => $video->id, 'user_id' => $video->uploaded_by, 'size_bytes' => 20_000_000, 'piece_bytes' => 8_388_608,
        'pieces' => 3, 'status' => 'open', 'expires_at' => wp23Time(3600), ...$over,
    ]);

    return $id;
}

/** @param array<string, mixed> $over */
function wp23Run(HealthVideo $video, string $status = 'waiting', array $over = []): string
{
    $id = (string) Str::uuid7();
    $ended = in_array($status, ['done', 'failed'], true);
    DB::table('health_video_runs')->insert([
        'id' => $id, 'video_id' => $video->id, 'status' => $status, 'tries' => $status === 'waiting' ? 0 : 1,
        'started_at' => $status === 'waiting' ? null : wp23Time(), 'ended_at' => $ended ? wp23Time(5) : null,
        'fail_code' => $status === 'failed' ? 'damaged' : null, ...$over,
    ]);

    return $id;
}

describe('uploads and their pieces', function (): void {
    it('refuses numbers that do not fit together', function (array $over, string $constraint): void {
        schemaRefuses(fn () => wp23Upload(wp23At('draft'), $over), $constraint);
    })->with([
        'too few pieces' => [['pieces' => 2], 'health_video_uploads_pieces_check'],
        'too many pieces' => [['pieces' => 4], 'health_video_uploads_pieces_check'],
        'an empty film' => [['size_bytes' => 0, 'pieces' => 0], 'health_video_uploads_size_bytes_check'],
        'an unknown status' => [['status' => 'paused'], 'health_video_uploads_status_check'],
        'half a promise' => [['wording_version' => '2026-12'], 'health_video_uploads_promise_check'],
    ]);

    it('counts the pieces exactly, also when the film ends with a whole one', function (): void {
        schemaAccepts(fn () => wp23Upload(wp23At('draft'), ['size_bytes' => 16_777_216, 'pieces' => 2]));
        schemaAccepts(fn () => wp23Upload(wp23At('draft'), ['size_bytes' => 16_777_217, 'pieces' => 3]));
        schemaAccepts(fn () => wp23Upload(wp23At('draft'), ['size_bytes' => 1, 'pieces' => 1]));
        schemaAccepts(fn () => wp23Upload(wp23At('draft'), ['size_bytes' => 5_000_000_000, 'pieces' => 597]));
    });

    it('has one upload under way for each video; one that ended frees the place', function (string $first): void {
        $video = wp23At('draft');
        $id = wp23Upload($video, ['status' => $first]);

        schemaRefuses(fn () => wp23Upload($video), 'health_video_uploads_one_under_way_unique');
        DB::table('health_video_uploads')->where('id', $id)->update(['status' => $first === 'open' ? 'ended' : 'used']);
        schemaAccepts(fn () => wp23Upload($video));
    })->with(['open', 'complete']);

    it('outlives its video when it has ended, and holds the video before', function (string $status, bool $mayGo): void {
        $video = wp23At('draft');
        $id = wp23Upload($video, ['status' => $status]);
        $delete = fn () => DB::table('health_videos')->where('id', $video->id)->delete();
        if (! $mayGo) {
            schemaRefuses($delete, 'health_video_uploads_without_video_check');

            return;
        }

        $delete();
        $left = DB::table('health_video_uploads')->where('id', $id)->sole(['video_id', 'user_id']);
        expect($left->video_id)->toBeNull()->and($left->user_id)->toBe($video->uploaded_by);
    })->with([['open', false], ['complete', false], ['used', true], ['ended', true]]);

    it('keeps a piece once, however often it is sent', function (): void {
        $upload = wp23Upload(wp23At('draft'));
        $piece = fn (int $number, ?string $file = null, array $over = []): bool => DB::table('health_video_upload_pieces')->insert([
            'upload_id' => $upload, 'number' => $number, 'file_id' => $file ?? HealthVideoFactory::sampleFileId(), 'size_bytes' => 8_388_608,
            'sha256' => Bytea::literal(random_bytes(32)), ...$over,
        ]);
        $file = HealthVideoFactory::sampleFileId();
        $piece(1, $file);

        schemaRefuses(fn () => $piece(1), 'health_video_upload_pieces_pkey');
        schemaRefuses(fn () => $piece(2, $file), 'health_video_upload_pieces_file_id_unique');
        schemaRefuses(fn () => $piece(0), 'health_video_upload_pieces_number_check');
        schemaRefuses(fn () => $piece(2, null, ['size_bytes' => 0]), 'health_video_upload_pieces_size_bytes_check');
        schemaRefuses(fn () => $piece(2, null, ['sha256' => Bytea::literal('short')]), 'health_video_upload_pieces_sha256_check');
        schemaAccepts(fn () => $piece(2));
        schemaRefuses(fn () => DB::table('files')->where('id', $file)->delete(), 'health_video_upload_pieces_file_id_foreign');
    });

    it('loses its runs with its video', function (): void {
        $video = wp23At('draft');
        wp23Run($video);

        DB::table('health_videos')->where('id', $video->id)->delete();
        expect(DB::table('health_video_runs')->count())->toBe(0);
    });
});

describe('runs of the cutter', function (): void {
    it('refuses rows that do not tell the truth', function (string $status, array $over, string $constraint): void {
        schemaRefuses(fn () => wp23Run(wp23At('processing'), $status, $over), $constraint);
    })->with([
        'an unknown status' => ['paused', [], 'health_video_runs_status_check'],
        'done without an end' => ['done', ['ended_at' => null], 'health_video_runs_ended_check'],
        'an end while it is cut' => ['cutting', ['ended_at' => '2027-01-01'], 'health_video_runs_ended_check'],
        'failed without a reason' => ['failed', ['fail_code' => null], 'health_video_runs_fail_code_check'],
        'a reason while it waits' => ['waiting', ['fail_code' => 'damaged'], 'health_video_runs_fail_code_check'],
        'a reason of a machine' => ['failed', ['fail_code' => 'exit 1'], 'health_video_runs_fail_code_list_check'],
        'a fourth try' => ['cutting', ['tries' => 4], 'health_video_runs_tries_check'],
        'started, and no try counted' => ['fetching', ['tries' => 0], 'health_video_runs_tries_check'],
    ]);

    it('names a member of staff only when the run was given up', function (): void {
        $staff = wp23Staff();

        schemaRefuses(fn () => wp23Run(wp23At('processing'), 'failed', ['ended_by' => $staff]), 'health_video_runs_ended_by_check');
        schemaRefuses(fn () => wp23Run(wp23At('processing'), 'done', ['ended_by' => $staff]), 'health_video_runs_ended_by_check');
        schemaAccepts(fn () => wp23Run(wp23At('processing'), 'failed', ['fail_code' => 'given_up', 'ended_by' => $staff]));
    });

    it('has one unfinished run for each video, and keeps the finished ones', function (): void {
        $video = wp23At('processing');
        wp23Run($video, 'failed');
        wp23Run($video, 'done');
        wp23Run($video);

        schemaRefuses(fn () => wp23Run($video), 'health_video_runs_one_unfinished_unique');
        schemaRefuses(fn () => wp23Run($video, 'cutting'), 'health_video_runs_one_unfinished_unique');
    });

    it('has one active run in the whole table, whatever the video', function (string $active, string $second): void {
        wp23Run(wp23At('processing'), $active);
        $waiting = wp23Run(wp23At('processing'));

        schemaRefuses(fn () => wp23Run(wp23At('processing'), $second), 'health_video_runs_one_active_unique');
        schemaRefuses(fn () => DB::table('health_video_runs')->where('id', $waiting)->update(['status' => $second, 'tries' => 1, 'started_at' => wp23Time()]), 'health_video_runs_one_active_unique');
    })->with(['fetching', 'cutting', 'checking'])->with(['fetching', 'cutting', 'checking']);
});

describe('promises and reviews', function (): void {
    /** One row for each table on a doctor's video in review: the id of the row. */
    function wp23Paper(string $table, HealthVideo $video, array $over = []): string
    {
        $id = (string) Str::uuid7();
        $row = $table === 'health_video_statements'
            ? ['user_id' => $video->uploaded_by, 'wording_version' => '2026-12', 'accepted_at' => wp23Time()]
            : ['row_version' => 'W/"0123456789abcdef0123456789abcdef"', 'reviewer_id' => wp23Staff(), 'decision' => 'approved',
                'checks' => json_encode(WP23_CHECKS, JSON_THROW_ON_ERROR), 'note' => null, 'decided_at' => wp23Time()];
        DB::table($table)->insert(['id' => $id, 'video_id' => $video->id, 'source_file_id' => $video->source_file_id, ...$row, ...$over]);

        return $id;
    }

    it('keeps one promise for each film and wording', function (): void {
        $video = wp23At('ready');
        wp23Paper('health_video_statements', $video);

        schemaRefuses(fn () => wp23Paper('health_video_statements', $video), 'health_video_statements_video_film_wording_unique');
        schemaAccepts(fn () => wp23Paper('health_video_statements', $video, ['wording_version' => '2027-01']));
        schemaAccepts(fn () => wp23Paper('health_video_statements', $video, ['source_file_id' => HealthVideoFactory::sampleFileId()]));
    });

    it('approves only with every tick, and sends back only with a note', function (array $over, ?string $constraint): void {
        $write = fn () => wp23Paper('health_video_reviews', wp23At('in_review'), $over);

        $constraint === null ? schemaAccepts($write) : schemaRefuses($write, $constraint);
    })->with([
        'every tick' => [[], null],
        'one tick missing' => [['checks' => json_encode(['no_advertising' => false] + WP23_CHECKS)], 'health_video_reviews_checks_check'],
        'a tick that is a word' => [['checks' => json_encode(['no_advertising' => 'yes'] + WP23_CHECKS)], 'health_video_reviews_checks_check'],
        'a tick that is nothing' => [['checks' => json_encode(['no_advertising' => null] + WP23_CHECKS)], 'health_video_reviews_checks_check'],
        'no ticks at all' => [['checks' => '{}'], 'health_video_reviews_checks_check'],
        'a list of ticks' => [['checks' => '[true]'], 'health_video_reviews_checks_check'],
        'sent back without a note' => [['decision' => 'sent_back'], 'health_video_reviews_note_check'],
        'sent back with an empty note' => [['decision' => 'sent_back', 'note' => '   '], 'health_video_reviews_note_check'],
        'sent back, with open ticks and a note' => [['decision' => 'sent_back', 'note' => 'Please name a source', 'checks' => json_encode(['no_advertising' => false])], null],
        'an unknown answer' => [['decision' => 'maybe'], 'health_video_reviews_decision_check'],
        'no version of the page' => [['row_version' => ''], 'health_video_reviews_row_version_check'],
    ]);

    it('is frozen: no change, no delete, no truncate, and the video stays with it', function (string $table): void {
        $video = wp23At('in_review');
        $id = wp23Paper($table, $video);
        $column = $table === 'health_video_statements' ? 'accepted_at' : 'decided_at';

        schemaRefuses(fn () => DB::table($table)->where('id', $id)->update([$column => wp23Time(60)]), "append-only table {$table}: UPDATE refused");
        schemaRefuses(fn () => DB::table($table)->where('id', $id)->delete(), "append-only table {$table}: DELETE refused");
        schemaRefuses(fn () => DB::statement("TRUNCATE {$table}"), "append-only table {$table}: TRUNCATE refused");
        schemaRefuses(fn () => DB::table('health_videos')->where('id', $video->id)->delete(), "{$table}_video_id_foreign");
    })->with(['health_video_statements', 'health_video_reviews']);

    it('notes once that staff took the film off, and changes nothing else', function (): void {
        $id = wp23Paper('health_video_statements', wp23At('published'));
        $set = fn (array $values): Closure => fn () => DB::table('health_video_statements')->where('id', $id)->update($values);

        schemaRefuses($set(['taken_off_at' => null]), 'UPDATE refused');
        schemaRefuses($set(['taken_off_at' => wp23Time(), 'wording_version' => '2027-01']), 'UPDATE refused');
        $set(['taken_off_at' => wp23Time()])();
        schemaRefuses($set(['taken_off_at' => null]), 'UPDATE refused');
        schemaRefuses($set(['taken_off_at' => wp23Time(60)]), 'UPDATE refused');
    });

    it('opens for samples only, and only while the sample reset holds the door', function (string $table): void {
        $sample = wp23Paper($table, wp23At('in_review'));
        $real = wp23Paper($table, HealthVideo::factory()->at('in_review')->create(['is_sample' => false])->refresh());
        $door = function (string $value, Closure $work): void {
            // A refusal rolls back to the savepoint, and the door with it.
            DB::statement("SELECT set_config('dorodi.sample_reset', ?, true)", [$value]);
            $work();
            DB::statement("SELECT set_config('dorodi.sample_reset', '', true)");
        };

        schemaRefuses(fn () => $door('yes', fn () => DB::table($table)->where('id', $sample)->delete()), 'DELETE refused');
        schemaRefuses(fn () => $door('on', fn () => DB::table($table)->where('id', $real)->delete()), 'DELETE refused');
        schemaRefuses(fn () => $door('on', fn () => DB::table($table)->where('id', $sample)->update(['source_file_id' => HealthVideoFactory::sampleFileId()])), 'UPDATE refused');
        schemaAccepts(fn () => $door('on', fn () => expect(DB::table($table)->where('id', $sample)->delete())->toBe(1)));
    })->with(['health_video_statements', 'health_video_reviews']);
});

describe('an answer leaves its row', function (): void {
    /** Asks what the end of the transaction asks. */
    function wp23AtTheEnd(Closure $writes): Closure
    {
        return function () use ($writes): void {
            $writes();
            DB::statement('SET CONSTRAINTS health_videos_answer_has_row IMMEDIATE');
        };
    }

    beforeEach(function (): void {
        $this->video = wp23At('in_review');
        $this->answer = ['reviewed_at' => wp23Time(120), 'reviewed_by' => wp23Staff()];
        $this->paper = fn (string $decision, array $over = []): string => wp23Paper('health_video_reviews', $this->video, [
            'reviewer_id' => $this->answer['reviewed_by'], 'decided_at' => $this->answer['reviewed_at'], 'decision' => $decision, 'note' => 'Please name a source', ...$over,
        ]);
        $this->refused = "health video {$this->video->id}: its answer needs a row in health_video_reviews";
    });

    it('refuses an answer that left no row', function (string $to): void {
        schemaRefuses(wp23AtTheEnd(fn () => wp23Move($this->video, $to, $this->answer)), $this->refused);
    })->with(['published', 'rejected']);

    it('takes the row before the move or after it', function (string $to, string $decision, bool $isRowFirst): void {
        $writes = [fn () => ($this->paper)($decision), fn () => wp23Move($this->video, $to, $this->answer)];

        schemaAccepts(wp23AtTheEnd(function () use ($writes, $isRowFirst): void {
            foreach ($isRowFirst ? $writes : array_reverse($writes) as $write) {
                $write();
            }
        }));
    })->with([['published', 'approved'], ['rejected', 'sent_back']])->with(['the row first' => [true], 'the move first' => [false]]);

    it('takes no row that says something else', function (Closure $other): void {
        schemaRefuses(wp23AtTheEnd(function () use ($other): void {
            ($this->paper)('approved', $other());
            wp23Move($this->video, 'published', $this->answer);
        }), $this->refused);
    })->with([
        'the other answer' => [fn (): array => ['decision' => 'sent_back']],
        'another person' => [fn (): array => ['reviewer_id' => wp23Staff()]],
        'another time' => [fn (): array => ['decided_at' => wp23Time(121)]],
        'another film' => [fn (): array => ['source_file_id' => HealthVideoFactory::sampleFileId()]],
        'another video' => [fn (): array => ['video_id' => wp23At('in_review')->id]],
    ]);

    it('asks nothing of a video that nobody answered', function (): void {
        schemaAccepts(wp23AtTheEnd(fn () => wp23Move($this->video, 'ready')));
        schemaAccepts(wp23AtTheEnd(fn () => wp23Move(wp23At('ready'), 'published')));
        schemaAccepts(wp23AtTheEnd(fn () => wp23At('rejected')));
    });

    it('asks nothing about a video that is gone before the end', function (): void {
        // sample:reset may answer a sample video and delete it, with its row, in one transaction.
        schemaAccepts(wp23AtTheEnd(function (): void {
            $row = ($this->paper)('sent_back');
            wp23Move($this->video, 'rejected', $this->answer);
            DB::statement("SELECT set_config('dorodi.sample_reset', 'on', true)");
            DB::table('health_video_reviews')->where('id', $row)->delete();
            expect(DB::table('health_videos')->where('id', $this->video->id)->delete())->toBe(1);
            DB::statement("SELECT set_config('dorodi.sample_reset', '', true)");
        }));
    });

    it('still asks while only the row is gone', function (): void {
        schemaRefuses(wp23AtTheEnd(function (): void {
            $row = ($this->paper)('sent_back');
            wp23Move($this->video, 'rejected', $this->answer);
            DB::statement("SELECT set_config('dorodi.sample_reset', 'on', true)");
            DB::table('health_video_reviews')->where('id', $row)->delete();
        }), $this->refused);
    });

    it('is asked at the end of the transaction by itself', function (): void {
        expect((array) DB::selectOne("SELECT tgdeferrable, tginitdeferred FROM pg_trigger WHERE tgname = 'health_videos_answer_has_row'"))
            ->toBe(['tgdeferrable' => true, 'tginitdeferred' => true]);
    });
});

describe('the lists of a full table', function (): void {
    it('reads the videos of one doctor and of one topic by their own index, not along the list of all', function (): void {
        $mine = HealthVideo::factory()->create();
        HealthVideoTopic::factory()->create();
        DB::statement('ALTER TABLE health_videos DISABLE TRIGGER USER');
        DB::statement(<<<'SQL'
            INSERT INTO health_videos (publisher_type, uploaded_by, topic_id, language, title, source_file_id, duration_seconds, status, published_at, created_at, has_speech)
            SELECT 'company', v.uploaded_by, t.id, 'bn', 'Sample: crowd ' || n, v.source_file_id, 180, 'published', now() - n * interval '1 hour', now() - n * interval '1 hour', false
              FROM health_videos v CROSS JOIN generate_series(1, 4000) n
              JOIN LATERAL (SELECT id FROM health_video_topics WHERE id <> v.topic_id ORDER BY id LIMIT 1) t ON true WHERE v.id = ?
            SQL, [$mine->id]);
        DB::statement('ALTER TABLE health_videos ENABLE TRIGGER USER');
        DB::statement('ANALYZE health_videos');
        $plan = fn (string $sql, string $id): string => implode("\n", array_column(DB::select("EXPLAIN {$sql}", [$id]), 'QUERY PLAN'));

        expect($plan('SELECT * FROM health_videos WHERE doctor_id = ? ORDER BY created_at DESC LIMIT 20', $mine->doctor_id))->toContain('health_videos_doctor_created_index')
            ->and($plan("SELECT * FROM health_videos WHERE status = 'published' AND topic_id = ? AND language = 'bn' ORDER BY published_at DESC LIMIT 20", $mine->topic_id))
            ->toContain('health_videos_status_topic_language_published_index')
            // The unfinished videos of one person: by the person, or by the short list of what is not published.
            ->and($plan("SELECT count(*) FROM health_videos WHERE uploaded_by = ? AND status IN ('draft','processing','ready','failed')", $mine->uploaded_by))
            ->toMatch('/health_videos_(uploaded_by|unused)_index/');
    });
});

describe('the way there and back, with rows in the tables', function (): void {
    beforeEach(function (): void {
        // What WP-23b built on these tables goes first, as in a real rollback.
        foreach (['023120_keep_video_film_cover', '023110_add_video_numbers', '023100_widen_video_reports'] as $later) {
            (require database_path("migrations/2026_12_31_{$later}.php"))->down();
        }
    });

    it('goes back step by step to what stood before, and forward again to the same', function (): void {
        $with = wp23World();
        DatabaseHardening::off();
        foreach ([2, 1, 0] as $number) {
            wp23Migration($number)->down();
        }
        $before = wp23World();
        foreach ([0, 1, 2] as $number) {
            wp23Migration($number)->up();
        }
        DatabaseHardening::on();
        expect(wp23World())->toBe($with);
        DatabaseHardening::off();
        foreach ([2, 1, 0] as $number) {
            wp23Migration($number)->down();
        }
        expect(wp23World())->toBe($before)
            ->and(implode("\n", $before['columns']))->toContain('health_videos.source_file_id NO')->not->toContain('has_speech')
            ->and(implode("\n", $before['functions']))->not->toContain('health_video_waits_for_person')->not->toContain('health_video_film_was_sent')->not->toContain('health_video_film_is_closed');
    });

    it('takes the rows of the old table over: a sample has no speech, every other video has', function (): void {
        $video = HealthVideo::factory()->company()->create(['is_sample' => false]);
        $sample = wp23At('unpublished', 'company');
        $failed = wp23At('failed');
        foreach ([2, 1, 0] as $number) {
            wp23Migration($number)->down();
        }
        DB::table('health_videos')->where('id', $video->id)->update(['title' => 'A row of the old table']);
        foreach ([0, 1, 2] as $number) {
            wp23Migration($number)->up();
        }

        expect(DB::table('health_videos')->where('id', $video->id)->value('has_speech'))->toBeTrue()
            ->and(DB::table('health_videos')->where('id', $sample->id)->value('has_speech'))->toBeFalse()
            ->and(DB::table('health_videos')->where('id', $sample->id)->value('public_allowed'))->toBeFalse()
            ->and(DB::table('health_videos')->where('id', $failed->id)->value('fail_code'))->toBe('damaged');
    });

    it('puts a ready video back to draft and keeps its film and its versions', function (): void {
        $ready = wp23At('ready');
        $waiting = wp23At('in_review');
        wp23Run(wp23At('processing'), 'cutting');
        wp23Upload(wp23At('draft'));
        foreach ([2, 1, 0] as $number) {
            wp23Migration($number)->down();
        }

        expect(DB::table('health_videos')->where('id', $ready->id)->value('status'))->toBe('draft')
            ->and(DB::table('health_videos')->where('id', $ready->id)->value('source_file_id'))->toBe($ready->source_file_id)
            ->and(DB::table('health_video_renditions')->where('video_id', $ready->id)->count())->toBe(2)
            ->and(DB::table('health_videos')->where('id', $waiting->id)->value('status'))->toBe('in_review');
        // The old order of the states is on duty again.
        schemaRefuses(fn () => DB::table('health_videos')->where('id', $ready->id)->update(['status' => 'published', 'published_at' => wp23Time()]), 'may not move from draft to published');
    });

    it('keeps the reason of the mark as the note the old table asks for', function (): void {
        $video = wp23At('ready');
        DB::table('health_video_statements')->insert(['video_id' => $video->id, 'user_id' => $video->uploaded_by, 'source_file_id' => $video->source_file_id,
            'wording_version' => 'v1', 'accepted_at' => wp23Time()]);
        wp23Set($video, ['status' => 'rejected', 'person_shown_at' => wp23Time(), 'person_shown_reason' => 'A patient is seen']);
        wp23Set($video, ['files_removed_at' => wp23Time()]);
        foreach ([2, 1, 0] as $number) {
            wp23Migration($number)->down();
        }

        expect(DB::table('health_videos')->where('id', $video->id)->value('review_note'))->toBe('A patient is seen');
    });

    it('refuses the way back while a film that is marked still has its files, and says what to do', function (): void {
        $video = wp23At('unpublished');
        wp23Set($video, ['person_shown_at' => wp23Time()]);
        foreach ([2, 1] as $number) {
            wp23Migration($number)->down();
        }

        expect(wp23Refusal(fn () => wp23Migration(0)->down()))->toContain('1 health video(s) that show a person')->toContain($video->id)
            ->toContain('RemoveShownFilmsJob')->toContain('legal hold');
        expect(DB::table('health_videos')->where('id', $video->id)->value('person_shown_at'))->not->toBeNull();

        // Without its files nobody can watch it, so the mark may go.
        wp23Set($video, ['files_removed_at' => wp23Time()]);
        expect(wp23Refusal(fn () => wp23Migration(0)->down()))->toBeNull();
    });

    it('refuses the way back while a video has no film, and changes nothing', function (): void {
        $video = HealthVideo::factory()->create(['source_file_id' => null]);
        wp23Migration(2)->down();
        wp23Migration(1)->down();

        expect(wp23Refusal(fn () => wp23Migration(0)->down()))->toContain('1 health video(s) without a film')->toContain($video->id);
        expect(DB::table('health_videos')->where('id', $video->id)->value('status'))->toBe('draft');
    });
});

/*
 * Two connections that really commit, at both levels of isolation. The rows are made by a child that commits and removed
 * at the end.
 */
describe('two at the same moment', function (): void {
    beforeEach(function (): void {
        $this->folder = sys_get_temp_dir().'/wp23-schema-'.bin2hex(random_bytes(6));
        $this->marker = CommittedChild::marker();
        // One transaction: a child that fails half way leaves nothing behind for the next case.
        $this->ids = CommittedChild::run($this->folder, fn (): array => DB::transaction(function (): array {
            $ready = HealthVideo::factory()->at('ready')->create();
            $made = HealthVideo::factory()->at('processing')->create();
            HealthVideoFactory::readyRenditions($made);
            $runs = [];
            foreach ([1, 2] as $number) {
                $runs[] = DB::table('health_video_runs')->insertGetId(['video_id' => HealthVideo::factory()->at('processing')->create()->id, 'status' => 'waiting', 'tries' => 0]);
            }

            return ['ready' => $ready->id, 'made' => $made->id, 'runs' => $runs, 'videos' => HealthVideo::query()->pluck('id')->all(), 'doctors' => DB::table('doctors')->pluck('id')->all()];
        }));
        foreach (['wp23_a', 'wp23_b'] as $name) {
            config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
            DB::purge($name);
        }
        $this->a = DB::connection('wp23_a');
        $this->b = DB::connection('wp23_b');
        $this->b->statement("SET lock_timeout = '300ms'");
        $this->try = function (Connection $side, string $sql, array $bindings = []): ?string {
            try {
                $side->update($sql, $bindings);

                return null;
            } catch (QueryException $e) {
                return $e->getMessage();
            }
        };
    });

    afterEach(function (): void {
        foreach (['a', 'b'] as $side) {
            $this->{$side}->rollBack(0);
        }
        // The public ids are random, so the marker does not find them.
        foreach ($this->ids['videos'] as $id) {
            CommittedChild::rawChange('DELETE FROM health_video_renditions WHERE video_id = ?', [$id]);
            CommittedChild::rawChange('DELETE FROM health_video_runs WHERE video_id = ?', [$id]);
            CommittedChild::rawChange('DELETE FROM health_videos WHERE id = ?', [$id]);
        }
        foreach ($this->ids['doctors'] as $id) {
            CommittedChild::rawChange('DELETE FROM doctors WHERE id = ?', [$id]);
        }
        CommittedChild::cleanUp($this->marker, $this->folder);
        DB::purge('wp23_a');
        DB::purge('wp23_b');
    });

    /** B looks first, A writes and commits, then B writes with what it saw. */
    function wp23Late(object $test, string $level, string $first, array $firstBindings, string $second, array $secondBindings): ?string
    {
        $test->b->statement("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$level}");
        $test->b->beginTransaction();
        $test->b->select('SELECT count(*) FROM health_videos');
        $test->a->beginTransaction();
        $test->a->update($first, $firstBindings);
        $test->a->commit();

        return ($test->try)($test->b, $second, $secondBindings);
    }

    it('starts one run, never two', function (string $level, string $loser): void {
        $start = "UPDATE health_video_runs SET status = 'fetching', tries = 1, started_at = now() WHERE id = ?";

        expect(wp23Late($this, $level, $start, [$this->ids['runs'][0]], $start, [$this->ids['runs'][1]]))->toContain($loser);
    })->with([
        ['READ COMMITTED', 'health_video_runs_one_active_unique'],
        ['REPEATABLE READ', 'health_video_runs_one_active_unique'],
    ]);

    it('makes the second start wait for the first', function (): void {
        $start = "UPDATE health_video_runs SET status = 'fetching', tries = 1, started_at = now() WHERE id = ?";
        $this->a->beginTransaction();
        $this->a->update($start, [$this->ids['runs'][0]]);

        expect(($this->try)($this->b, $start, [$this->ids['runs'][1]]))->toContain('lock timeout');
    });

    it('refuses a change that meets the sending of the video', function (string $level, string $loser): void {
        expect(wp23Late($this, $level,
            "UPDATE health_videos SET status = 'in_review', submitted_at = now() WHERE id = ?", [$this->ids['ready']],
            "UPDATE health_videos SET title = 'Another title' WHERE id = ?", [$this->ids['ready']],
        ))->toContain($loser);
    })->with([
        ['READ COMMITTED', 'is in_review: nothing in it changes'],
        ['REPEATABLE READ', 'could not serialize access'],
    ]);

    it('refuses a version that changes while the video becomes ready', function (string $level, string $loser): void {
        expect(wp23Late($this, $level,
            "UPDATE health_videos SET status = 'ready' WHERE id = ?", [$this->ids['made']],
            "UPDATE health_video_renditions SET status = 'processing' WHERE video_id = ? AND kind = 'low_data'", [$this->ids['made']],
        ))->toContain($loser);
    })->with([
        ['READ COMMITTED', 'a ready rendition of a ready video cannot leave ready'],
        ['REPEATABLE READ', 'could not serialize access'],
    ]);

    it('refuses "ready" when a version just left', function (string $level, string $loser): void {
        expect(wp23Late($this, $level,
            "UPDATE health_video_renditions SET status = 'processing' WHERE video_id = ? AND kind = 'low_data'", [$this->ids['made']],
            "UPDATE health_videos SET status = 'ready' WHERE id = ?", [$this->ids['made']],
        ))->toContain($loser);
    })->with([
        ['READ COMMITTED', 'both renditions (standard and low_data) must be ready'],
        ['REPEATABLE READ', 'could not serialize access'],
    ]);
});
