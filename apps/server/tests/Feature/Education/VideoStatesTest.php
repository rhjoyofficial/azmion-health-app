<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\FailCode;
use App\Modules\Education\Support\ReviewChecks;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoPromises;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\VideoFixtures;

/*
 * The states of a video, the refusals and the fixed lists as code (plan-WP-23 "States of a video", decisions 7, 12 to 16). The
 * database is the wall; these classes tell people beforehand, so they must know exactly what the database knows.
 */

/** Does the database take the move? Refused for another reason than the move itself counts as taken. */
function videoStatesDatabaseMoves(HealthVideo $video, string $to): bool
{
    try {
        DB::transaction(fn () => DB::table('health_videos')->where('id', $video->id)->update(['status' => $to]));
    } catch (QueryException $e) {
        return preg_match('/may not move from|never reviewed/', $e->getMessage()) !== 1;
    }

    return true;
}

it('knows exactly the moves the database takes', function (string $publisher, string $from): void {
    $factory = HealthVideo::factory();
    $video = ($publisher === 'company' ? $factory->company() : $factory)->at($from)->create();

    foreach (VideoStates::ALL as $to) {
        if ($to === $from) {
            continue;
        }
        DB::beginTransaction();
        $taken = videoStatesDatabaseMoves($video, $to);
        DB::rollBack();
        expect([$from, $to, VideoStates::mayMove($publisher, $from, $to)])->toBe([$from, $to, $taken]);
    }
})->with(function (): Generator {
    foreach (['draft', 'processing', 'failed', 'ready', 'in_review', 'rejected', 'published', 'unpublished'] as $from) {
        yield "a doctor's {$from}" => ['doctor', $from];
    }
    foreach (['draft', 'processing', 'failed', 'published', 'unpublished'] as $from) {
        yield "the company's {$from}" => ['company', $from];
    }
});

it('has the states of the CHECK, and a word in both languages for each', function (): void {
    $check = (string) DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'health_videos_status_check'");
    preg_match_all("/'([a-z_]+)'/", $check, $found);

    expect(VideoStates::ALL)->toEqualCanonicalizing($found[1]);
    foreach (VideoStates::ALL as $state) {
        foreach (['bn', 'en'] as $locale) {
            expect(videoCommonWord("state.{$state}", $locale))->not->toBe('');
        }
    }
});

it("refuses a change of a doctor's video while people watch or judge it, and of no company video for that reason", function (string $state, ?string $doctor, ?string $company): void {
    foreach (['doctor' => $doctor, 'company' => $company] as $publisher => $want) {
        $video = new HealthVideo(['publisher_type' => $publisher, 'status' => $state]);
        $found = null;
        try {
            VideoStates::assertChangeable($video);
        } catch (VideoProblem $problem) {
            $found = $problem->problem.' '.$problem->status;
        }
        expect([$publisher, $found])->toBe([$publisher, $want]);
    }
})->with([
    ['draft', null, null], ['processing', null, null], ['failed', null, null], ['ready', null, null], ['rejected', null, null],
    ['unpublished', null, null], ['published', 'video_is_live 409', null], ['in_review', 'video_in_review 409', 'video_in_review 409'],
]);

it('refuses a move that is not in the table with one code', function (): void {
    $video = new HealthVideo(['publisher_type' => 'doctor', 'status' => 'draft']);

    VideoStates::assertMove($video, 'processing');
    expect(fn () => VideoStates::assertMove($video, 'published'))->toThrow(VideoProblem::class, 'video_state_changed');
});

it('has the reasons of the two CHECKs, each with words for the uploader in both languages', function (): void {
    foreach (['health_videos_fail_code_list_check', 'health_video_runs_fail_code_list_check'] as $constraint) {
        $check = (string) DB::scalar('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$constraint]);
        preg_match_all("/'([a-z_]+)'/", $check, $found);
        expect(array_column(FailCode::cases(), 'value'))->toEqualCanonicalizing($found[1]);
    }
    foreach (FailCode::cases() as $code) {
        foreach (['bn', 'en'] as $locale) {
            expect(videoCommonWord("fail.{$code->value}", $locale))->not->toBe('');
        }
    }
    // Staff read more where it can be the server and not the film (decision 7).
    app()->setLocale('en');
    expect(FailCode::MemoryUp->wordsForStaff())->toContain('server')->not->toBe(FailCode::MemoryUp->words())
        ->and(FailCode::TooLong->wordsForStaff())->toBe(FailCode::TooLong->words());
});

it('has words in both languages for every refusal, and answers with its code and status', function (): void {
    foreach (VideoProblem::CODES as $code => $status) {
        foreach (['bn', 'en'] as $locale) {
            expect(videoCommonWord("problem.{$code}", $locale))->not->toBe('');
        }
        $answer = VideoProblem::of($code)->render(Request::create('/console/videos', 'POST'));
        expect([$code, $answer->getStatusCode(), json_decode((string) $answer->getContent(), true)['code'] ?? null])->toBe([$code, $status, $code]);
    }
    expect(fn () => VideoProblem::of('made_up'))->toThrow(LogicException::class);
});

it('names the field of a 422, and carries its facts', function (): void {
    $answer = VideoProblem::of('pieces_missing', facts: ['missing' => [2, 5]])->render(Request::create('/console/videos', 'POST'));
    expect(json_decode((string) $answer->getContent(), true)['missing'])->toBe([2, 5])
        ->and($answer->headers->get('Content-Type'))->toBe('application/problem+json');

    $answer = VideoProblem::of('note_missing', 'note')->render(Request::create('/admin/videos', 'POST'));
    expect(array_keys(json_decode((string) $answer->getContent(), true)['errors']))->toBe(['note']);
});

it('gives the waiting film words of its own under the same code', function (): void {
    app()->setLocale('en');
    expect(VideoProblem::storageLow()->words())->toContain('try again later')
        ->and(VideoProblem::storageLowWaits()->words())->toContain('waits')
        ->and(VideoProblem::storageLowWaits()->problem)->toBe('storage_low')
        ->and(VideoProblem::storageLowWaits()->status)->toBe(503);
});

/*
 * The row of a promise names the wording that was on the page (health_video_statements.wording_version). New words under the old
 * version would make the proof worthless: change both together, here too.
 */
it('has three promises and six ticks, and new words of a promise need a new version', function (): void {
    expect(VideoPromises::KEYS)->toBe(['rights', 'people', 'general'])
        ->and(ReviewChecks::KEYS)->toBe(['watched', 'advice', 'cure', 'advertising', 'people', 'language_topic'])
        ->and(preg_match('/^[0-9A-Za-z._-]{1,40}$/', VideoPromises::VERSION))->toBe(1);

    $words = [];
    foreach (['bn', 'en'] as $locale) {
        foreach (VideoPromises::KEYS as $key) {
            $words[] = videoCommonWord("promise.{$key}", $locale);
        }
        foreach (ReviewChecks::KEYS as $key) {
            expect(videoCommonWord("check.{$key}", $locale))->not->toBe('');
        }
    }
    expect([VideoPromises::VERSION, hash('sha256', implode("\n", $words))])->toBe([VideoPromises::VERSION, VideoPromises::WORDS_SHA256]);
});

it('takes an answer of a reviewer only with every tick, and asks for exactly the promises', function (): void {
    $all = array_fill_keys(ReviewChecks::KEYS, true);
    expect(ReviewChecks::missing($all))->toBe([])
        ->and(ReviewChecks::missing(['watched' => false] + $all))->toBe(['watched'])
        ->and(ReviewChecks::missing(['watched' => 'yes'] + $all))->toBe(['watched'])
        ->and(ReviewChecks::missing([]))->toBe(ReviewChecks::KEYS)
        ->and(VideoPromises::missing(['rights' => true, 'people' => true, 'general' => 1]))->toBe(['general']);
});

it('promises that no patient is in the film, and the reviewer ticks the same (decision 33)', function (): void {
    foreach (['promise.people', 'check.people'] as $key) {
        expect(videoCommonWord($key, 'en'))->toStartWith('No patient is seen, heard or named')
            ->and(videoCommonWord($key, 'bn'))->toContain('কোনো রোগী');
    }
    // Who ticked the old words did not say this: they count no more.
    expect(VideoFixtures::refusal(fn () => VideoPromises::assertGiven(array_fill_keys(VideoPromises::KEYS, true), '2026-12-1')))->toBe('wording_changed');
});

it('has the words of the corrections 31 and 34 in both languages, and none about a disk', function (): void {
    foreach (['bn', 'en'] as $locale) {
        foreach (['person_shown', 'doctor_reads', 'may_be_checked', 'gone.person_shown', 'gone.unused'] as $key) {
            expect(videoCommonWord($key, $locale))->not->toBe('');
        }
    }
    foreach (['problem.storage_low', 'problem.storage_low_waits'] as $key) {
        expect(videoCommonWord($key, 'en'))->not->toMatch('/room|disk|space|full/i')
            ->and(videoCommonWord($key, 'bn'))->not->toContain('জায়গা');
    }
});

it('promises in Bangla too that no name of a patient is spoken or shown, and warns the staff about both', function (): void {
    expect(videoCommonWord('promise.people', 'bn'))->toContain('নামও বলা বা দেখানো হয়নি')
        ->and(VideoFixtures::refusal(fn () => VideoPromises::assertGiven(array_fill_keys(VideoPromises::KEYS, true), '2026-12-2')))->toBe('wording_changed')
        ->and(videoCommonWord('doctor_reads', 'en'))->toContain('that somebody complained')->toContain('name nobody')
        ->and(videoCommonWord('doctor_reads', 'bn'))->toContain('অভিযোগ')->toContain('নাম');
});

it('has the words of the upload field, with the same numbers in both languages', function (): void {
    foreach (['choose', 'choose_same', 'hint', 'go_on', 'keep_open', 'checking', 'no_line', 'signed_out'] as $key) {
        $holes = array_map(function (string $locale) use ($key): array {
            preg_match_all('/\{(\w+)\}/', videoCommonWord("upload.{$key}", $locale), $found);
            sort($found[1]);

            return $found[1];
        }, ['bn', 'en']);
        expect($holes[0])->toBe($holes[1]);
    }
});

/** The word of videos_common in one language; the test fails with its key when it is not there. */
function videoCommonWord(string $key, string $locale): string
{
    /** @var array<string, string> $words */
    static $words = [];
    $words[$locale] ??= json_decode((string) file_get_contents(lang_path("json/videos_common/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

    return $words[$locale]["videos_common.{$key}"] ?? throw new RuntimeException("no word videos_common.{$key} in {$locale}");
}
