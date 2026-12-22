<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\MessageLog;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 37: the support number move. Step 1 builds the PhoneChangeEvidence model and factory and the
 * casts of the new phone_change_requests columns; the guest submit, the check, approve and refuse add their cases here.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('casts the new columns of a support request: the new number encrypted, times, the two matches', function (): void {
    $request = PhoneChangeRequest::factory()->create();
    $request->forceFill([
        'new_phone_enc' => '+8801711000456', 'approved_at' => CarbonImmutable::now(), 'objected_at' => CarbonImmutable::now(),
        'name_matched' => true, 'birth_date_matched' => false,
    ])->save();
    $fresh = $request->refresh();

    expect($fresh->new_phone_enc)->toBe('+8801711000456')
        ->and(DB::table('phone_change_requests')->where('id', $request->id)->value('new_phone_enc'))->not->toContain('1711000456')
        ->and($fresh->approved_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->objected_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->name_matched)->toBeTrue()
        ->and($fresh->birth_date_matched)->toBeFalse();
});

it('makes evidence with no request first (the guest branch), and evidence tied to a request', function (): void {
    $orphan = PhoneChangeEvidence::factory()->create();
    $tied = PhoneChangeEvidence::factory()->forRequest(PhoneChangeRequest::factory()->create()->id)->create();

    expect($orphan->refresh()->request_id)->toBeNull()
        ->and($orphan->kind)->toBe('nid_photo')
        ->and(DB::table('files')->where('id', $orphan->file_id)->exists())->toBeTrue()
        ->and($tied->refresh()->request_id)->not->toBeNull();
});

/*
 * The guest's submit (decision 37): POST /app/lost-number with the ticket of the session, POST /api/v1/phone-change-requests
 * with the ticket in the body. One answer for every old number; the photo is re-encoded and always kept; the request row
 * and the warnings to the owner are the queued job's.
 */

/** @return list<object> the support requests, oldest first */
function supportMoveRequests(): array
{
    return DB::table('phone_change_requests')->where('method', 'support_check')->orderBy('created_at')->orderBy('id')->get()->all();
}

/** The web guest has proven $phone; the session holds the ticket. */
function supportMoveWebReady(string $phone): void
{
    MoveFixtures::sendCode('web', $phone)->assertStatus(303);
    MoveFixtures::verifyCode('web', $phone, (string) FlowsFixtures::code($phone))->assertStatus(303);
}

/** A submit of a fresh number about $form, on one side. */
function supportMoveSubmit(string $side, array $form, ?string $new = null, mixed $evidence = null): TestResponse
{
    $new ??= FlowsFixtures::phone();
    if ($side === 'web') {
        test()->flushSession();
        supportMoveWebReady($new);

        return MoveFixtures::submit('web', null, $form, $evidence);
    }

    return MoveFixtures::submit('api', MoveFixtures::ticket($new), $form, $evidence);
}

it('opens a request for the account of the old number: pending, the new number encrypted, the two matches, the photo linked', function (string $side): void {
    [$user] = PeopleFixtures::patient('Rahima Begum', '1990-04-12');
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();

    supportMoveSubmit($side, MoveFixtures::form($user), $new)->assertStatus($side === 'web' ? 303 : 202);

    $request = PhoneChangeRequest::query()->where('method', 'support_check')->sole();
    expect($request->user_id)->toBe($user->id)
        ->and($request->status)->toBe('pending')
        ->and($request->new_phone_enc)->toBe($new)
        ->and($request->name_matched)->toBeTrue()
        ->and($request->birth_date_matched)->toBeTrue()
        ->and($request->checked_by)->toBeNull()
        ->and($request->approved_by)->toBeNull()
        ->and(PhoneChangeEvidence::query()->sole()->request_id)->toBe($request->id)
        ->and($user->refresh()->phone_enc)->toBe($old)
        ->and(DB::table('auth_tickets')->where('kind', 'phone_move')->whereNull('consumed_at')->count())->toBe(0)
        ->and(AccessFixtures::audits('phone_move.requested'))->toHaveCount(1);
})->with(['web', 'api']);

it('ends the web page on its last step, and lets go of the ticket and the number', function (): void {
    [$user] = PeopleFixtures::patient();
    supportMoveSubmit('web', MoveFixtures::form($user))->assertRedirect('/app/lost-number');

    [$component, $page] = PeopleFixtures::page('/app/lost-number');
    expect($page['step'])->toBe('done')
        ->and(AccountsPagesContract::mismatches($component, $page))->toBe([])
        ->and(session('sign_in.ticket'))->toBeNull()
        ->and(session('sign_in.phone'))->toBeNull();
    [, $again] = PeopleFixtures::page('/app/lost-number');
    expect($again['step'])->toBe('number');
});

it('keeps the photo re-encoded in the vault under a path of its own, of no owner, with no EXIF, location or name', function (): void {
    [$user, $person] = PeopleFixtures::patient();

    supportMoveSubmit('api', MoveFixtures::form($user, ['evidence_kind' => 'birth_certificate']), evidence: MoveFixtures::photo(name: 'rahima-nid-1990.jpg'))->assertStatus(202);

    $evidence = PhoneChangeEvidence::query()->sole();
    $file = StoredFile::query()->findOrFail($evidence->file_id);
    $bytes = app(FileStore::class)->read($file);
    expect($evidence->kind)->toBe('birth_certificate')
        ->and($file->bucket->value)->toBe('vault')
        ->and($file->object_key)->toBe("identity-evidence/{$evidence->id}/{$file->id}")
        ->and($file->encryption->value)->toBe('envelope')
        ->and($file->owner_person_id)->toBeNull()
        ->and($file->uploaded_by)->toBeNull()
        ->and($file->original_name_enc)->toBeNull()
        ->and($file->mime)->toBe('image/jpeg')
        // The EXIF of the photo says "turn it": upright pixels, and no text of it left.
        ->and(getimagesizefromstring($bytes))->toMatchArray([0 => 200, 1 => 320])
        ->and($bytes)->not->toContain('Exif')
        ->and($bytes)->not->toContain('GPS 22.1500N')
        ->and(DB::table('files')->where('owner_person_id', $person->id)->count())->toBe(0);
});

it('answers every old number alike, and opens no request where no patient account holds it', function (string $side): void {
    [$match] = PeopleFixtures::patient();
    $closed = PeopleFixtures::patient()[0];
    $closed->forceFill(['status' => 'closed'])->save();
    $form = MoveFixtures::form($match);
    $olds = [
        'nobody' => FlowsFixtures::phone(),
        'staff' => (string) FlowsFixtures::login(['OPS'])->phone_enc,
        'doctor' => (string) FlowsFixtures::login(['DOC'])->phone_enc,
        'closed' => (string) $closed->phone_enc,
        'match' => (string) $match->phone_enc,
    ];

    $seen = [];
    foreach ($olds as $case => $old) {
        $seen[$case] = MoveFixtures::seen(supportMoveSubmit($side, ['old_phone' => $old] + $form));
        expect(count(supportMoveRequests()))->toBe($case === 'match' ? 1 : 0, $case);
    }

    expect(array_unique(array_map(serialize(...), $seen)))->toHaveCount(1, (string) json_encode($seen))
        ->and(DB::table('phone_change_evidence')->whereNull('request_id')->count())->toBe(4)
        ->and(DB::table('files')->count())->toBe(5)
        // Nobody but the matched owner hears anything.
        ->and(MessageLog::query()->where('template_key', 'accounts.phone_move_requested')->count())->toBe(1)
        ->and(DB::table('notifications')->where('template_key', 'accounts.phone_move_requested')->pluck('user_id')->all())->toBe([$match->id]);
})->with(['web', 'api']);

it('says one sentence to the app, with nothing about a match', function (): void {
    [$user] = PeopleFixtures::patient();

    $answer = supportMoveSubmit('api', MoveFixtures::form($user, ['name' => 'Someone Else']))->assertStatus(202)->json();

    expect($answer)->toBe(['received' => true, 'message' => __('accounts.phone_move.received', [], 'en')])
        ->and($answer['message'])->toBe('Request received. Support will contact you on the new number.');
});

it('compares the typed name and birth date once, and keeps only the two results', function (string $name, string $birth, bool $nameMatched, bool $birthMatched): void {
    [$user] = PeopleFixtures::patient("Zo\u{00E9} Begum", '1990-04-12');

    supportMoveSubmit('api', MoveFixtures::form($user, ['name' => $name, 'birth_date' => $birth]))->assertStatus(202);

    $request = supportMoveRequests()[0];
    expect([$request->name_matched, $request->birth_date_matched])->toBe([$nameMatched, $birthMatched]);
})->with([
    'as on the profile' => ["Zo\u{00E9} Begum", '1990-04-12', true, true],
    'other case, spaces and Unicode form' => ["  zoe\u{0301}   BEGUM ", '1990-04-12', true, true],
    'another name' => ['Zara Begum', '1990-04-12', false, true],
    'a part of the name' => ["Zo\u{00E9}", '1990-04-12', false, true],
    'another birth date' => ["Zo\u{00E9} Begum", '1991-04-12', true, false],
    'nothing right' => ['Karim', '1970-01-01', false, false],
]);

it('puts the typed name, birth date and numbers in no table, no log and no job payload', function (bool $known): void {
    [$user] = PeopleFixtures::patient('Rahima Begum', '1990-04-12');
    $form = ['old_phone' => $known ? (string) $user->phone_enc : FlowsFixtures::phone(), 'name' => 'Zebunnesa Typedname', 'birth_date' => '1931-03-07', 'evidence_kind' => 'nid_photo'];
    $new = FlowsFixtures::phone();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message.json_encode($line->context);
    });

    supportMoveSubmit('api', $form, $new)->assertStatus(202);

    $needles = ['Zebunnesa', '1931-03-07', substr($form['old_phone'], 4), substr($new, 4)];
    foreach (DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'") as $table) {
        foreach ($needles as $needle) {
            $found = DB::selectOne("SELECT count(*) AS n FROM \"{$table->tablename}\" AS r WHERE r::text LIKE ?", ["%{$needle}%"])->n;
            expect($found)->toBe(0, "{$table->tablename} holds {$needle}");
        }
    }
    foreach ($needles as $needle) {
        expect(implode("\n", $logged))->not->toContain($needle);
    }

    // The job itself: only the two results travel, and the queue holds it encrypted.
    Queue::fake([OpenSupportNumberMoveJob::class]);
    supportMoveSubmit('api', $form)->assertStatus(202);
    Queue::assertPushed(OpenSupportNumberMoveJob::class, function (OpenSupportNumberMoveJob $job): bool {
        $payload = serialize($job);

        return $job instanceof ShouldBeEncrypted && ! str_contains($payload, 'Zebunnesa') && ! str_contains($payload, '1931');
    });
})->with(['a known old number' => [true], 'an unknown old number' => [false]]);

it('refuses a new number that already holds a patient account, and keeps nothing', function (string $side): void {
    [$user] = PeopleFixtures::patient();
    [$other] = PeopleFixtures::patient('Karima Khatun');

    $refused = supportMoveSubmit($side, MoveFixtures::form($user), (string) $other->phone_enc);

    $refused->assertStatus(422)->assertJsonPath('code', 'phone_move_unavailable')->assertJsonPath('title', __('accounts_errors.phone_move_unavailable', [], $side === 'web' ? 'bn' : 'en'));
    expect(supportMoveRequests())->toBe([])
        ->and(DB::table('phone_change_evidence')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0);
})->with(['web', 'api']);

it('allows a new number that only a staff login holds', function (): void {
    [$user] = PeopleFixtures::patient();
    $staff = FlowsFixtures::login(['OPS']);

    supportMoveSubmit('api', MoveFixtures::form($user), (string) $staff->phone_enc)->assertStatus(202);

    expect(supportMoveRequests())->toHaveCount(1);
});

it('refuses a new number that already has an open request, pending or verified, and takes it again once that is closed', function (): void {
    [$first] = PeopleFixtures::patient();
    [$second] = PeopleFixtures::patient('Karima Khatun');
    $new = FlowsFixtures::phone();
    supportMoveSubmit('api', MoveFixtures::form($first), $new)->assertStatus(202);

    foreach (['pending', 'verified'] as $status) {
        DB::table('phone_change_requests')->where('method', 'support_check')->update(['status' => $status] + MoveFixtures::facts());
        supportMoveSubmit('api', MoveFixtures::form($second), $new)->assertStatus(422)->assertJsonPath('code', 'phone_move_unavailable');
    }
    expect(supportMoveRequests())->toHaveCount(1);

    DB::table('phone_change_requests')->where('method', 'support_check')->update(['status' => 'rejected', 'new_phone_enc' => null]);
    supportMoveSubmit('api', MoveFixtures::form($second), $new)->assertStatus(202);
    expect(supportMoveRequests())->toHaveCount(2);
});

it('keeps one open request per account: a second SIM gets the same answer, writes no request and sends no second warning', function (): void {
    [$user] = PeopleFixtures::patient();
    $first = MoveFixtures::seen(supportMoveSubmit('api', MoveFixtures::form($user)));
    $second = MoveFixtures::seen(supportMoveSubmit('api', MoveFixtures::form($user)));

    expect($second)->toBe($first)
        ->and(supportMoveRequests())->toHaveCount(1)
        ->and(DB::table('phone_change_evidence')->count())->toBe(2)
        ->and(DB::table('phone_change_evidence')->whereNull('request_id')->count())->toBe(1)
        ->and(AccessFixtures::texts((string) $user->phone_enc, 'accounts.phone_move_requested'))->toHaveCount(1)
        ->and(AccessFixtures::notices($user, 'accounts.phone_move_requested'))->toBe(1);
});

it('tells the owner at once: a notice in the app, and an SMS to the OLD number with a single-use link that lives as long as the request, and no name', function (): void {
    [$user] = PeopleFixtures::patient('Rahima Begum');
    $user->forceFill(['locale' => 'en'])->save();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();

    supportMoveSubmit('api', MoveFixtures::form($user), $new)->assertStatus(202);

    $request = supportMoveRequests()[0];
    $texts = AccessFixtures::texts($old, 'accounts.phone_move_requested');
    $ticket = DB::table('auth_tickets')->where('kind', 'move_objection')->sole();
    $notice = PeopleFixtures::notice('accounts.phone_move_requested');
    expect($texts)->toHaveCount(1)
        ->and($texts[0])->toMatch('~'.preg_quote((string) config('app.url'), '~').'/phone-move/object/[A-Za-z0-9_-]{43}\b~')
        ->and($texts[0])->not->toContain('Rahima')
        ->and($texts[0])->not->toContain(substr($new, -4))
        ->and($ticket->user_id)->toBe($user->id)
        ->and((int) $this->clock->now()->diffInHours($ticket->expires_at))->toBe(14 * 24)
        ->and($notice->user_id)->toBe($user->id)
        ->and($notice->data)->toMatchArray(['type' => 'phone_move', 'id' => $request->id])
        ->and($notice->body_enc ?? $notice->body)->not->toContain(substr($new, -4))
        // The new number has had its code and nothing else.
        ->and(MessageLog::query()->where('template_key', 'like', 'accounts.%')->count())->toBe(1);
});

it('tells operations that a request waits, with no name and no number', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $editor = AccessFixtures::staff(['CE'], 'Editor One');
    [$user] = PeopleFixtures::patient('Rahima Begum');

    supportMoveSubmit('api', MoveFixtures::form($user))->assertStatus(202);

    expect(AccessFixtures::notices($ops, 'accounts.phone_move_received'))->toBe(1)
        ->and(AccessFixtures::notices($admin, 'accounts.phone_move_received'))->toBe(1)
        ->and(AccessFixtures::notices($editor, 'accounts.phone_move_received'))->toBe(0)
        ->and(AccessFixtures::notices($user, 'accounts.phone_move_received'))->toBe(0);
});

it('sends the warning again when the job runs again after the request was written, and opens nothing twice', function (): void {
    [$user] = PeopleFixtures::patient();
    Queue::fake([OpenSupportNumberMoveJob::class]);
    supportMoveSubmit('api', MoveFixtures::form($user))->assertStatus(202);
    $job = Queue::pushed(OpenSupportNumberMoveJob::class)->first();

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect(supportMoveRequests())->toHaveCount(1)
        ->and(AccessFixtures::texts((string) $user->phone_enc, 'accounts.phone_move_requested'))->toHaveCount(2);
});

it('opens nothing when the account moved to another number before the job ran', function (): void {
    [$user] = PeopleFixtures::patient();
    Queue::fake([OpenSupportNumberMoveJob::class]);
    supportMoveSubmit('api', MoveFixtures::form($user))->assertStatus(202);
    $job = Queue::pushed(OpenSupportNumberMoveJob::class)->first();
    $moved = FlowsFixtures::phone();
    $user->forceFill(['phone_enc' => $moved, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $moved)])->save();

    app()->call([$job, 'handle']);

    expect(supportMoveRequests())->toBe([])
        ->and(AccessFixtures::texts($moved, 'accounts.phone_move_requested'))->toBe([]);
});

it('works a ticket once: a second submit is refused and writes nothing', function (): void {
    [$user] = PeopleFixtures::patient();
    $ticket = MoveFixtures::ticket(FlowsFixtures::phone());
    MoveFixtures::submit('api', $ticket, MoveFixtures::form($user))->assertStatus(202);

    MoveFixtures::submit('api', $ticket, MoveFixtures::form($user))->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    expect(DB::table('phone_change_evidence')->count())->toBe(1);

    // The web lets go of its ticket, so a second press starts over.
    supportMoveSubmit('web', MoveFixtures::form($user))->assertStatus(303);
    MoveFixtures::submit('web', null, MoveFixtures::form($user))->assertRedirect('/app/lost-number');
    expect(DB::table('phone_change_evidence')->count())->toBe(2);
});

it('refuses a ticket of another kind, an expired one, one of the web on the app, and none', function (): void {
    [$user] = PeopleFixtures::patient();
    [, $signUp] = AccountsFlowsFixtures::signUpTicket();
    $change = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, FlowsFixtures::phone(), 'bn')['ticket'];
    supportMoveWebReady(FlowsFixtures::phone());
    $web = (string) session('sign_in.ticket');
    $this->flushSession();
    $late = MoveFixtures::ticket(FlowsFixtures::phone());

    foreach (['sign_up' => $signUp, 'phone_change' => $change, 'web' => $web, 'made up' => str_repeat('a', 43), 'none' => null] as $case => $ticket) {
        expect(MoveFixtures::submit('api', $ticket, MoveFixtures::form($user))->assertStatus(422)->json('code'))->toBe('ticket_invalid', $case);
    }
    $this->clock->advance('3 hours');
    MoveFixtures::submit('api', $late, MoveFixtures::form($user))->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect(DB::table('phone_change_evidence')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(DB::table('auth_tickets')->whereIn('kind', ['sign_up', 'phone_change'])->whereNull('consumed_at')->count())->toBe(2);
});

it('checks the form before it spends the ticket, and names the wrong field', function (array $wrong, string $field): void {
    [$user] = PeopleFixtures::patient();
    $ticket = MoveFixtures::ticket(FlowsFixtures::phone());

    $refused = MoveFixtures::submit('api', $ticket, array_replace(MoveFixtures::form($user), $wrong))->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toBe([$field])
        ->and(DB::table('files')->count())->toBe(0);
    MoveFixtures::submit('api', $ticket, MoveFixtures::form($user))->assertStatus(202);
})->with([
    'no old number' => [['old_phone' => ''], 'old_phone'],
    'a foreign old number' => [['old_phone' => '+14155550100'], 'old_phone'],
    'no name' => [['name' => '  '], 'name'],
    'a very long name' => [['name' => str_repeat('a', 201)], 'name'],
    'a birth date that is no date' => [['birth_date' => '1990-13-40'], 'birth_date'],
    'a birth date to come' => [['birth_date' => '2099-01-01'], 'birth_date'],
    'an unknown kind of paper' => [['evidence_kind' => 'passport'], 'evidence_kind'],
]);

it('refuses a picture it cannot keep with one sentence per reason, on both branches alike, and never says its name', function (Closure $bytes, string $reason, string $side): void {
    [$user] = PeopleFixtures::patient();
    $picture = $bytes();

    $seen = [];
    foreach (['match' => MoveFixtures::form($user), 'no match' => MoveFixtures::form($user, ['old_phone' => FlowsFixtures::phone()])] as $case => $form) {
        $answer = supportMoveSubmit($side, $form, evidence: MoveFixtures::photo($picture, 'my-secret-name.jpg'));
        $seen[$case] = MoveFixtures::seen($answer);
        $answer->assertStatus(422)->assertJsonPath('code', 'evidence_refused')->assertJsonPath('reason', $reason);
        expect($answer->json('errors.evidence.0'))->toBe(__("accounts_errors.evidence_refused_reason.{$reason}", [], $side === 'web' ? 'bn' : 'en'))
            ->and($answer->getContent())->not->toContain('my-secret-name');
    }

    expect($seen['match'])->toBe($seen['no match'])
        ->and(DB::table('phone_change_evidence')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(supportMoveRequests())->toBe([]);
})->with([
    'a PDF' => [fn (): string => "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF", 'type'],
    'a JPEG cut short' => [fn (): string => substr(CmsFixtures::jpeg(800, 600), 0, 2000), 'image_unreadable'],
    'a header that declares 30000 x 30000' => [fn (): string => "\x89PNG\r\n\x1A\n".ContentFixtures::chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 6, 0, 0, 0))
        .ContentFixtures::chunk('IDAT', (string) gzcompress(str_repeat("\0", 1000), 9)).ContentFixtures::chunk('IEND'), 'image_too_large'],
    'pixel data that goes on after the picture' => [fn (): string => ContentFixtures::handPng(200, 200, extraPixels: str_repeat("\0", 50_000)), 'image_unreadable'],
    'data after the end of the stream' => [fn (): string => ContentFixtures::handPng(200, 200, afterStream: 'PK hidden archive'), 'image_unreadable'],
])->with(['web', 'api']);

it('takes the person of a refused picture back to the first step, because the ticket worked once', function (): void {
    [$user] = PeopleFixtures::patient();
    supportMoveWebReady(FlowsFixtures::phone());
    $form = MoveFixtures::form($user);
    $form['birth_date'] = implode('/', array_reverse(explode('-', $form['birth_date'])));

    PeopleFixtures::form('post', '/app/lost-number', $form + ['evidence' => MoveFixtures::photo('%PDF-1.7 not a picture', 'x.jpg')], '/app/lost-number')
        ->assertStatus(303)->assertRedirect('/app/lost-number');

    expect(PeopleFixtures::errors(new TestResponse(response('')))['evidence'] ?? null)->toBe(__('accounts_errors.evidence_refused_reason.type', [], 'bn'));
    [, $page] = PeopleFixtures::page('/app/lost-number');
    expect($page['step'])->toBe('number');
});

it('cleans a picture that carries a PDF and a script: only the pixels are kept', function (): void {
    [$user] = PeopleFixtures::patient();
    $payload = '%PDF-1.7 <script>alert(1)</script> /JavaScript';
    $comment = "\xFF\xFE".pack('n', strlen($payload) + 2).$payload;

    supportMoveSubmit('api', MoveFixtures::form($user), evidence: MoveFixtures::photo(CmsFixtures::jpeg(320, 200, $comment).$payload))->assertStatus(202);

    $stored = app(FileStore::class)->read(StoredFile::query()->sole());
    expect($stored)->not->toContain('%PDF')
        ->and($stored)->not->toContain('<script>')
        ->and(getimagesizefromstring($stored))->toMatchArray([0 => 320, 1 => 200]);
});

it('keeps a 24 megapixel photo with its long side at 4096', function (): void {
    [$user] = PeopleFixtures::patient();

    supportMoveSubmit('api', MoveFixtures::form($user), evidence: MoveFixtures::photo(CmsFixtures::jpeg(6000, 4000)))->assertStatus(202);

    $size = getimagesizefromstring(app(FileStore::class)->read(StoredFile::query()->sole()));
    expect($size[0] ?? null)->toBe(4096);
});

it('refuses a file over uploads.max_original_mb before the ticket is spent', function (string $side): void {
    MoveFixtures::setting('uploads.max_original_mb', 2);
    [$user] = PeopleFixtures::patient();
    $new = FlowsFixtures::phone();
    $side === 'web' ? supportMoveWebReady($new) : $ticket = MoveFixtures::ticket($new);
    $big = MoveFixtures::photo(CmsFixtures::jpeg(320, 200).random_bytes(2_200_000));

    $refused = MoveFixtures::submit($side, $ticket ?? null, MoveFixtures::form($user), $big)->assertStatus(422);

    expect(array_keys($refused->json('errors')))->toBe(['evidence'])
        ->and(DB::table('auth_tickets')->where('kind', 'phone_move')->whereNull('consumed_at')->count())->toBe(1)
        ->and(DB::table('files')->count())->toBe(0);
})->with(['web', 'api']);

it('counts submits on the limiter upload: the one after the last allowed is a 429 with Retry-After and writes nothing', function (string $side): void {
    MoveFixtures::setting('rate_limits.upload', [2, 60]);
    [$user] = PeopleFixtures::patient();
    supportMoveSubmit($side, MoveFixtures::form($user));
    supportMoveSubmit($side, MoveFixtures::form($user));
    expect(DB::table('files')->count())->toBe(2);

    $refused = supportMoveSubmit($side, MoveFixtures::form($user))->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');

    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(DB::table('files')->count())->toBe(2)
        ->and(DB::table('phone_change_evidence')->count())->toBe(2);
})->with(['web', 'api']);
