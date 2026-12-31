<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 37, the corrected twins of the cases of SupportNumberMoveTest whose fixture was wrong: a web guest
 * reads the page's own language (Bangla until they choose another), not the browser's Accept-Language; the web form types
 * DD/MM/YYYY; and only the job of the move is held back, because the code that opens the form is sent by a job too.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The web guest has proven $phone; the session holds the ticket. */
function moveWebReady(string $phone): void
{
    test()->flushSession();
    MoveFixtures::sendCode('web', $phone)->assertStatus(303);
    MoveFixtures::verifyCode('web', $phone, (string) FlowsFixtures::code($phone))->assertStatus(303);
}

/** The job a submit about $form queued, not run. */
function moveQueuedJob(array $form): OpenSupportNumberMoveJob
{
    Queue::fake([OpenSupportNumberMoveJob::class]);
    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), $form)->assertStatus(202);
    $jobs = Queue::pushed(OpenSupportNumberMoveJob::class);
    expect($jobs)->toHaveCount(1);

    return $jobs->first();
}

it('queues the same encrypted job for a known and an unknown old number, without the typed name or birth date', function (bool $known): void {
    [$user] = PeopleFixtures::patient('Rahima Begum', '1990-04-12');

    $job = moveQueuedJob(['old_phone' => $known ? (string) $user->phone_enc : FlowsFixtures::phone(), 'name' => 'Zebunnesa Typedname', 'birth_date' => '1931-03-07', 'evidence_kind' => 'nid_photo']);

    $payload = serialize($job);
    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($payload)->not->toContain('Zebunnesa')
        // The ids and the numbers are random and may hold these digits themselves; every other part of the job is looked through.
        ->and(serialize(array_diff_key((array) $job, array_flip(['evidenceId', 'userId', 'oldPhone', 'newPhone']))))->not->toContain('1931')
        ->and($job->nameMatched)->toBeFalse()
        ->and($job->birthDateMatched)->toBeFalse();
})->with(['a known old number' => [true], 'an unknown old number' => [false]]);

it('opens nothing twice and writes no second warning when the job runs again: the first is on its way or was handed over', function (): void {
    [$user] = PeopleFixtures::patient();
    $job = moveQueuedJob(MoveFixtures::form($user));

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect(PhoneChangeRequest::query()->where('method', 'support_check')->count())->toBe(1)
        ->and(AccessFixtures::texts((string) $user->phone_enc, 'accounts.phone_move_requested'))->toHaveCount(1);
});

it('opens nothing when the account moved to another number before the job ran', function (): void {
    [$user] = PeopleFixtures::patient();
    $old = (string) $user->phone_enc;
    $job = moveQueuedJob(MoveFixtures::form($user));
    $moved = FlowsFixtures::phone();
    $user->forceFill(['phone_enc' => $moved, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $moved)])->save();

    app()->call([$job, 'handle']);

    expect(PhoneChangeRequest::query()->count())->toBe(0)
        ->and(AccessFixtures::texts($moved, 'accounts.phone_move_requested'))->toBe([])
        ->and(AccessFixtures::texts($old, 'accounts.phone_move_requested'))->toBe([]);
});

it('web: refuses a new number that already holds a patient account in the words of the page, and keeps nothing', function (): void {
    [$user] = PeopleFixtures::patient();
    [$other] = PeopleFixtures::patient('Karima Khatun');
    moveWebReady((string) $other->phone_enc);

    MoveFixtures::submit('web', null, MoveFixtures::form($user))
        ->assertStatus(422)->assertJsonPath('code', 'phone_move_unavailable')->assertJsonPath('title', __('accounts_errors.phone_move_unavailable', [], 'bn'));

    expect(PhoneChangeRequest::query()->count())->toBe(0)
        ->and(DB::table('phone_change_evidence')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0);
});

it('web: refuses a picture it cannot keep with one sentence per reason, on both branches alike, and never says its name', function (Closure $bytes, string $reason): void {
    [$user] = PeopleFixtures::patient();
    $picture = $bytes();

    $seen = [];
    foreach (['match' => MoveFixtures::form($user), 'no match' => MoveFixtures::form($user, ['old_phone' => FlowsFixtures::phone()])] as $case => $form) {
        moveWebReady(FlowsFixtures::phone());
        $answer = MoveFixtures::submit('web', null, $form, MoveFixtures::photo($picture, 'my-secret-name.jpg'));
        $seen[$case] = MoveFixtures::seen($answer);
        $answer->assertStatus(422)->assertJsonPath('code', 'evidence_refused')->assertJsonPath('reason', $reason);
        expect($answer->json('errors.evidence.0'))->toBe(__("accounts_errors.evidence_refused_reason.{$reason}", [], 'bn'))
            ->and($answer->getContent())->not->toContain('my-secret-name');
    }

    expect($seen['match'])->toBe($seen['no match'])
        ->and(DB::table('phone_change_evidence')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(PhoneChangeRequest::query()->count())->toBe(0);
})->with([
    'a PDF' => [fn (): string => "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF", 'type'],
    'a JPEG cut short' => [fn (): string => substr(CmsFixtures::jpeg(800, 600), 0, 2000), 'image_unreadable'],
    'a header that declares 30000 x 30000' => [fn (): string => "\x89PNG\r\n\x1A\n".ContentFixtures::chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 6, 0, 0, 0))
        .ContentFixtures::chunk('IDAT', (string) gzcompress(str_repeat("\0", 1000), 9)).ContentFixtures::chunk('IEND'), 'image_too_large'],
    'pixel data that goes on after the picture' => [fn (): string => ContentFixtures::handPng(200, 200, extraPixels: str_repeat("\0", 50_000)), 'image_unreadable'],
    'data after the end of the stream' => [fn (): string => ContentFixtures::handPng(200, 200, afterStream: 'PK hidden archive'), 'image_unreadable'],
]);

it('web: takes the person of a refused picture back to the first step, because the ticket worked once', function (): void {
    [$user] = PeopleFixtures::patient();
    moveWebReady(FlowsFixtures::phone());
    $form = MoveFixtures::form($user);
    $form['birth_date'] = implode('/', array_reverse(explode('-', $form['birth_date'])));

    PeopleFixtures::form('post', '/app/lost-number', $form + ['evidence' => MoveFixtures::photo('%PDF-1.7 not a picture', 'x.jpg')], '/app/lost-number')
        ->assertStatus(303)->assertRedirect('/app/lost-number');

    expect(PeopleFixtures::errors(new TestResponse(response('')))['evidence'] ?? null)->toBe(__('accounts_errors.evidence_refused_reason.type', [], 'bn'));
    [, $page] = PeopleFixtures::page('/app/lost-number');
    expect($page['step'])->toBe('number');
});
