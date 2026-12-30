<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Support\Models\Review;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;
use Tests\Support\RatingFixtures;
use Tests\Support\SupportFixtures;

/*
 * What the database refuses about a review, whatever a page or a job of ours does (plan-WP-15 decisions 35 to 40, migration 015030).
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->office = SupportFixtures::staff();
});

/** The login of the doctor of $consult. */
function wp15cDoctor(Consult $consult): string
{
    return (string) DB::table('doctors')->where('id', $consult->doctor_id)->value('user_id');
}

/** Another login with the number of $userId. */
function wp15cTwin(string $userId, User $twin): User
{
    RatingFixtures::sameNumber($userId, $twin->id);

    return $twin;
}

describe('for which consult', function (): void {
    it('takes none for a consult that was not held to its end', function (Closure $consult): void {
        schemaRefuses(fn () => Review::factory()->create(['consult_id' => $consult()]), 'it was not held to its end');
    })->with([
        'not paid' => [fn () => Consult::factory()->create()->id],
        'waiting' => [fn () => Consult::factory()->waiting()->create()->id],
        'the call goes on' => [fn () => Consult::factory()->inProgress()->create()->id],
        'the call is over, nobody closed it' => [fn () => Consult::factory()->inProgress()->create(['status' => 'ended', 'ended_at' => now()])->id],
        'could not be completed' => [fn () => Consult::factory()->closed()->create(['close_kind' => 'unable_to_complete', 'service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound'])->id],
        'closed, but the call never began' => [fn () => Consult::factory()->closed()->create(['started_at' => null])->id],
        'closed, but the call never ended' => [fn () => Consult::factory()->closed()->create(['ended_at' => null])->id],
        'none at all' => [fn () => (string) Str::uuid7()],
    ]);

    it('takes the doctor from the consult, whoever is named', function (): void {
        [$one, $other] = [Consult::factory()->closed()->create(), Consult::factory()->closed()->create()];

        expect(Review::factory()->create(['consult_id' => $one->id])->refresh()->doctor_id)->toBe($one->doctor_id)
            ->and(Review::factory()->create(['consult_id' => $other->id, 'doctor_id' => $one->doctor_id])->refresh()->doctor_id)->toBe($other->doctor_id);
    });
});

describe('who gives one', function (): void {
    it('lets nobody rate themselves, also not with another login on the same number (T18)', function (): void {
        $consult = Consult::factory()->closed()->create();
        $doctor = wp15cDoctor($consult);
        $twin = wp15cTwin($doctor, SupportFixtures::patient());

        foreach ([$doctor, $twin->id] as $author) {
            schemaRefuses(fn () => Review::factory()->create(['consult_id' => $consult->id, 'author_user_id' => $author]), 'nobody rates themselves');
        }
        schemaAccepts(fn () => Review::factory()->create(['consult_id' => $consult->id]));
    });

    it('lets only the doctor of the consult write the side of the doctor', function (): void {
        $consult = Consult::factory()->closed()->create();
        $other = wp15cDoctor(Consult::factory()->closed()->create());

        schemaRefuses(fn () => Review::factory()->byDoctor()->create(['consult_id' => $consult->id, 'author_user_id' => $other]), 'only its doctor writes');
        schemaAccepts(fn () => Review::factory()->byDoctor()->create(['consult_id' => $consult->id]));
    });

    it('begins every one as waiting, with nothing decided', function (array $values): void {
        schemaRefuses(fn () => Review::factory()->create($values), 'a new one waits');
    })->with([
        'published at once' => [['status' => 'approved', 'moderated_at' => '2027-01-15 06:00+00']],
        'with public words' => [['comment' => 'Best doctor']],
        'counted already' => [['counted_at' => '2027-01-15 06:00+00']],
    ]);
});

describe('what was given stays', function (): void {
    it('never changes stars, words, author, side, doctor or consult', function (string $column, Closure $value): void {
        $review = RatingFixtures::waiting(1);
        schemaRefuses(fn () => RatingFixtures::set($review, [$column => $value()]), 'what was given never changes');
        RatingFixtures::set($review, RatingFixtures::approval($this->office));
        schemaRefuses(fn () => RatingFixtures::set($review, [$column => $value()]), 'what was given never changes');
    })->with([
        'stars' => ['rating', fn () => 5],
        'words' => ['comment_enc', fn () => Crypt::encryptString('Best doctor')],
        'author' => ['author_user_id', fn () => User::factory()->create()->id],
        'doctor' => ['doctor_id', fn () => Consult::factory()->closed()->create()->doctor_id],
        'consult' => ['consult_id', fn () => Consult::factory()->closed()->create()->id],
        'side' => ['author_side', fn () => 'doctor'],
    ]);

    it('lets the words go, and not come back', function (): void {
        $review = RatingFixtures::waiting();
        $sealed = DB::table('reviews')->where('id', $review->id)->value('comment_enc');
        expect(RatingFixtures::set($review, ['comment_enc' => null]))->toBe(1);
        schemaRefuses(fn () => RatingFixtures::set($review, ['comment_enc' => $sealed]), 'what was given never changes');
    });

    it('shows words only together with the approval, and never others afterwards', function (): void {
        $review = RatingFixtures::waiting();
        schemaRefuses(fn () => RatingFixtures::set($review, ['comment' => 'Clear advice']), 'come with the approval');

        RatingFixtures::set($review, RatingFixtures::approval($this->office, 'Clear advice and on time.'));
        schemaRefuses(fn () => RatingFixtures::set($review, ['comment' => 'Something else']), 'come with the approval');
        // Words of an approved review go only with the reason why.
        schemaRefuses(fn () => RatingFixtures::set($review, ['comment' => null]), 'reviews_words_left_out_check');
        expect(RatingFixtures::set($review, ['comment' => null, 'words_left_out' => 'health_detail']))->toBe(1);
        schemaRefuses(fn () => RatingFixtures::set($review, ['comment' => 'Clear advice and on time.', 'words_left_out' => null]), 'come with the approval');
    });

    it('holds no public words where nothing is kept, nothing is published, or a doctor wrote', function (): void {
        $none = RatingFixtures::waiting(5, null);
        schemaRefuses(fn () => RatingFixtures::set($none, RatingFixtures::approval($this->office, 'Invented')), 'reviews_public_words_check');

        $doctors = Review::factory()->byDoctor()->create();
        schemaRefuses(fn () => RatingFixtures::set($doctors, RatingFixtures::approval($this->office, 'The patient was late')), 'reviews_public_words_check');

        $shown = RatingFixtures::waiting();
        RatingFixtures::set($shown, RatingFixtures::approval($this->office, 'Clear advice and on time.'));
        schemaRefuses(fn () => RatingFixtures::set($shown, ['status' => 'withdrawn']), 'reviews_public_words_check');
        schemaAccepts(fn () => RatingFixtures::set($shown, ['status' => 'withdrawn', 'comment' => null]));
    });
});

describe('who decides', function (): void {
    it('never the author, never the doctor, never nobody, and nobody without the right', function (Closure $who): void {
        $review = RatingFixtures::waiting(1);
        $by = $who($review);
        foreach (['approved' => ['words_left_out' => 'insult'], 'rejected' => ['reject_reason' => 'advertising']] as $status => $reason) {
            schemaRefuses(fn () => RatingFixtures::set($review, ['status' => $status, 'moderated_by' => $by, 'moderated_at' => DB::raw('now()'), ...$reason]), 'a person of ours decides');
        }
    })->with([
        'nobody' => [fn (Review $review) => null],
        'the author' => [fn (Review $review) => $review->author_user_id],
        'the doctor' => [fn (Review $review) => DB::table('doctors')->where('id', $review->doctor_id)->value('user_id')],
        'a staff login with the number of the author' => [fn (Review $review) => wp15cTwin($review->author_user_id, SupportFixtures::staff())->id],
        'a staff login with the number of the doctor' => [fn (Review $review) => wp15cTwin(DB::table('doctors')->where('id', $review->doctor_id)->value('user_id'), SupportFixtures::staff(['ADM']))->id],
        'the medical lead' => [fn (Review $review) => SupportFixtures::staff(['ML'])->id],
    ]);

    it('moves only the ways there are', function (string $from, array $to): void {
        $states = [
            'pending' => ['status' => 'pending'],
            'approved' => RatingFixtures::approval($this->office),
            'rejected' => ['status' => 'rejected', 'moderated_by' => $this->office->id, 'moderated_at' => DB::raw('now()'), 'reject_reason' => 'advertising'],
            'withdrawn' => ['status' => 'withdrawn'],
        ];
        foreach (array_diff(array_keys($states), [$from]) as $next) {
            $review = RatingFixtures::waiting();
            if ($from !== 'pending') {
                RatingFixtures::set($review, $states[$from]);
            }
            in_array($next, $to, true)
                ? schemaAccepts(fn () => RatingFixtures::set($review, $states[$next]))
                : schemaRefuses(fn () => RatingFixtures::set($review, $states[$next]), 'may not move from');
        }
    })->with([['pending', ['approved', 'rejected', 'withdrawn']], ['approved', ['rejected', 'withdrawn']], ['rejected', ['approved', 'withdrawn']], ['withdrawn', []]]);

    it('counts only what is approved, and only stars of a patient', function (): void {
        $review = RatingFixtures::waiting();
        schemaRefuses(fn () => RatingFixtures::set($review, ['counted_at' => DB::raw('now()')]), 'only an approved one is counted');
        RatingFixtures::set($review, RatingFixtures::approval($this->office));
        expect(RatingFixtures::set($review, ['counted_at' => DB::raw('now()')]))->toBe(1);

        $doctors = Review::factory()->byDoctor()->create();
        RatingFixtures::set($doctors, ['status' => 'approved', 'moderated_by' => $this->office->id, 'moderated_at' => DB::raw('now()')]);
        schemaRefuses(fn () => RatingFixtures::set($doctors, ['counted_at' => DB::raw('now()')]), 'reviews_counted_check');
    });
});

describe('when one leaves', function (): void {
    $open = fn (): bool => DB::statement("SELECT set_config('dorodi.support_retention', 'on', true)");

    it('goes only by retention, after its time, and not under a legal hold', function () use ($open): void {
        $young = RatingFixtures::waiting();
        $old = Review::factory()->create(['created_at' => '2025-06-01 06:00+00']);
        schemaRefuses(fn () => DB::table('reviews')->where('id', $old->id)->delete(), 'rows leave only by retention');
        $open();
        schemaRefuses(fn () => DB::table('reviews')->where('id', $young->id)->delete(), 'less than a year ago');

        $hold = DB::table('legal_holds')->insertGetId(['consult_id' => $old->consult_id, 'reason' => str_repeat('a court asks ', 3), 'placed_by' => $this->office->id]);
        schemaRefuses(fn () => DB::table('reviews')->where('id', $old->id)->delete(), 'a legal hold stands on it');
        DB::table('legal_holds')->where('id', $hold)->update(['released_at' => DB::raw('now()'), 'released_by' => $this->office->id, 'release_reason' => 'The court is done']);
        expect(DB::table('reviews')->where('id', $old->id)->delete())->toBe(1);
    });
});

describe('there and back', function (): void {
    $migration = fn (): object => require database_path('migrations/2026_12_24_015030_guard_reviews.php');

    it('goes down and up again, and seals what stood open', function () use ($migration): void {
        $shown = RatingFixtures::waiting(4, null);
        RatingFixtures::set($shown, RatingFixtures::approval($this->office));
        $waits = RatingFixtures::waiting(2, null);
        $migration()->down();
        DB::table('reviews')->where('id', $shown->id)->update(['comment' => 'Good']);
        DB::table('reviews')->where('id', $waits->id)->update(['comment' => 'Not yet read']);
        $migration()->up();

        [$shown, $waits] = [$shown->refresh(), $waits->refresh()];
        expect([$shown->comment_enc, $shown->comment, $shown->doctor_id])->toBe(['Good', 'Good', Consult::query()->whereKey($shown->consult_id)->value('doctor_id')])
            ->and([$waits->comment_enc, $waits->comment])->toBe(['Not yet read', null])
            ->and(DB::table('reviews')->where('id', $waits->id)->value('comment_enc'))->not->toContain('Not yet read');
    });

    it('stops before it loses something, and names it', function (Closure $row, string $says) use ($migration): void {
        $row();
        expect(fn () => $migration()->down())->toThrow(RuntimeException::class, $says);
    })->with([
        'kept words' => [fn () => RatingFixtures::waiting(), 'kept words'],
        'taken back' => [fn () => RatingFixtures::set(RatingFixtures::waiting(3, null), ['status' => 'withdrawn']), 'taken back'],
    ]);

    it('does not go up over a review of a consult that was not held to its end', function () use ($migration): void {
        $migration()->down();
        $id = DB::table('reviews')->insertGetId(['consult_id' => Consult::factory()->waiting()->create()->id, 'author_user_id' => User::factory()->create()->id, 'author_side' => 'patient', 'rating' => 5, 'status' => 'pending']);
        expect(fn () => $migration()->up())->toThrow(RuntimeException::class, (string) $id);
    });
});

it('answers its questions from an index', function (string $sql, string $index): void {
    expect(IndexPlan::of($sql))->toContain($index);
})->with([
    'the public words of a doctor' => ["SELECT id FROM reviews WHERE doctor_id = '01900000-0000-7000-8000-000000000001' AND status = 'approved' AND author_side = 'patient' ORDER BY moderated_at DESC, id DESC LIMIT 21", 'reviews_doctor_public_index'],
    'what came or went' => ["SELECT id FROM reviews WHERE doctor_id = '01900000-0000-7000-8000-000000000001' AND author_side = 'patient' AND (status = 'approved') <> (counted_at IS NOT NULL)", 'reviews_uncounted_index'],
    'whom we ask' => ["SELECT id FROM consults WHERE status = 'closed' AND closed_at < now() ORDER BY closed_at LIMIT 200", 'consults_closed_at_index'],
]);
