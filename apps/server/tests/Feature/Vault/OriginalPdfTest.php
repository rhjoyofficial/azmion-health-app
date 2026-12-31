<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Actions\Uploads\AddOriginalPdf;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\OneUploadAtATime;
use App\Modules\Vault\Support\RedrawFunnel;
use App\Modules\Vault\Support\UploadRefused;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPdfs;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;

/*
 * The PDF a report came as, kept beside its pictures (CR-30, plan-WP-18 decision 7): one for each upload that was opened
 * from a PDF, under a fixed name, and never in the way of the pages. A refused original costs the original, not the upload.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [$this->owner, $this->person] = PeopleFixtures::patient();
    $this->actingAs($this->owner);
    $this->session = pdfSession($this->owner, $this->person);
});

afterEach(fn () => ContentFixtures::removeObjects());

/** @param array<string, mixed> $values */
function pdfSession(User $user, Person $person, array $values = []): UploadSession
{
    return UploadSession::factory()->create($values + ['user_id' => $user->id, 'person_id' => $person->id, 'from_pdf' => true, 'status' => 'reduced']);
}

function keepPdf(User $actor, UploadSession $session, string $bytes, string $name = 'rahim-hiv-report.pdf'): StoredFile
{
    return app(AddOriginalPdf::class)->handle($actor, $session, UploadPictures::upload($bytes, $name));
}

function pdfRefusal(Closure $work): ?UploadRefused
{
    try {
        $work();
    } catch (UploadRefused $refused) {
        return $refused;
    }

    return null;
}

/** The session is written and committed, and then the connection breaks: the caller hears an error about work that is done. */
function loseTheAnswer(UploadSession $session, ?Closure $then = null): void
{
    $isLost = false;
    Event::listen(TransactionCommitted::class, function () use (&$isLost, $session, $then): void {
        if (! $isLost && UploadSession::query()->findOrFail($session->id)->original_file_id !== null) {
            $isLost = true;
            $then?->__invoke();
            throw new RuntimeException('the answer was lost');
        }
    });
}

/** @return list<string> ids of the files that still have their bytes */
function livePdfs(): array
{
    return StoredFile::query()->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->pluck('id')->all();
}

it('keeps the PDF byte for byte, a signed one too', function (string $kind): void {
    $bytes = $kind === 'signed' ? UploadPdfs::signed() : UploadPdfs::report((int) $kind);

    $file = keepPdf($this->owner, $this->session, $bytes);

    $stored = StoredFile::query()->findOrFail($file->id);
    expect(app(FileStore::class)->read($stored))->toBe($bytes)
        ->and($stored->mime)->toBe('application/pdf')
        ->and($stored->object_key)->toBe("persons/{$this->person->id}/pages/2027/01/{$file->id}")
        ->and($stored->encryption->value)->toBe('envelope')
        ->and($stored->owner_person_id)->toBe($this->person->id)
        ->and($stored->uploaded_by)->toBe($this->owner->id)
        ->and(UploadSession::query()->findOrFail($this->session->id)->original_file_id)->toBe($file->id);
})->with(['3', '25', 'signed']);

it('forgets the name the file had, in the row and in the audit log', function (): void {
    $file = keepPdf($this->owner, $this->session, UploadPdfs::report(1));

    // As text: the table has a binary column, which JSON cannot carry.
    $audits = DB::table('audit_logs')->selectRaw('audit_logs::text AS line')->pluck('line')->implode("\n");
    expect(app(FileStore::class)->originalName(StoredFile::query()->findOrFail($file->id)))->toBe('original.pdf')
        ->and($audits)->toContain('vault.upload.original_kept')
        ->and($audits)->not->toContain('rahim')
        ->and($audits)->not->toContain('hiv')
        ->and(DB::table('audit_logs')->where('action', 'vault.upload.original_kept')->where('subject_id', $this->session->id)->count())->toBe(1);
});

it('answers a second one with the PDF that is there', function (): void {
    $stale = UploadSession::query()->findOrFail($this->session->id);
    $first = keepPdf($this->owner, $this->session, UploadPdfs::report(1));

    $second = keepPdf($this->owner, $stale, UploadPdfs::report(2));

    expect($second->id)->toBe($first->id)
        ->and(livePdfs())->toBe([$first->id])
        ->and(DB::table('audit_logs')->where('action', 'vault.upload.original_kept')->count())->toBe(1);
});

it('leaves no second file when another request was faster while this one was stored', function (): void {
    // Between the store and the short transaction: the other request has just put its own file on the session.
    $other = null;
    StoredFile::created(function (StoredFile $file) use (&$other): void {
        if ($other === null) {
            $other = '';
            $other = VaultFixtures::item($this->person)->file_id;
            DB::table('upload_sessions')->where('id', $this->session->id)->update(['original_file_id' => $other]);
        }
    });

    $answer = keepPdf($this->owner, $this->session, UploadPdfs::report(1));

    $own = StoredFile::query()->where('object_key', 'like', '%/pages/%')->sole();
    expect($answer->id)->toBe($other)
        ->and($own->deleted_at)->not->toBeNull();
});

it('leaves no file when the upload was closed while it was stored', function (): void {
    StoredFile::created(fn () => DB::table('upload_sessions')->where('id', $this->session->id)->update(['status' => 'abandoned']));

    $refused = pdfRefusal(fn () => keepPdf($this->owner, $this->session, UploadPdfs::report(1)));

    expect($refused?->reason)->toBe('upload_closed')
        ->and(livePdfs())->toBe([])
        ->and(UploadSession::query()->findOrFail($this->session->id)->original_file_id)->toBeNull();
});

it('keeps the file the session names when the work was done and only the answer was lost', function (): void {
    loseTheAnswer($this->session);

    expect(fn () => keepPdf($this->owner, $this->session, UploadPdfs::report(1)))->toThrow(RuntimeException::class, 'the answer was lost');

    $named = UploadSession::query()->findOrFail($this->session->id)->original_file_id;
    expect($named)->not->toBeNull()
        ->and(livePdfs())->toBe([$named])
        // The browser sends it again and gets the one that is there.
        ->and(keepPdf($this->owner, $this->session, UploadPdfs::report(1))->id)->toBe($named);
});

it('leaves the file to the sweep when it cannot be asked whether a row names it', function (): void {
    $isCut = false;
    DB::beforeExecuting(function (string $query) use (&$isCut): void {
        if ($isCut && str_contains($query, 'upload_sessions')) {
            throw new RuntimeException('no connection');
        }
    });
    loseTheAnswer($this->session, function () use (&$isCut): void {
        $isCut = true;
    });

    expect(fn () => keepPdf($this->owner, $this->session, UploadPdfs::report(1)))->toThrow(RuntimeException::class, 'the answer was lost');

    $isCut = false;
    expect(livePdfs())->toBe([UploadSession::query()->findOrFail($this->session->id)->original_file_id]);
});

it('leaves no file when the caregiver lost the right while it was stored', function (): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    $this->actingAs($caregiver);
    $session = pdfSession($caregiver, $person);
    StoredFile::created(fn () => DB::table('access_grants')->where('person_id', $person->id)->update(['revoked_at' => '2027-01-15 06:00:00+00']));

    expect(fn () => keepPdf($caregiver, $session, UploadPdfs::report(1)))->toThrow(NotFoundHttpException::class)
        ->and(livePdfs())->toBe([])
        ->and(UploadSession::query()->findOrFail($session->id)->original_file_id)->toBeNull();
});

it('refuses the PDF and leaves the pages alone', function (Closure $bytes, string $why): void {
    $refused = pdfRefusal(fn () => keepPdf($this->owner, $this->session, $bytes()));

    $row = UploadSession::query()->findOrFail($this->session->id);
    expect([$refused?->reason, $refused?->status, $refused?->why])->toBe(['pdf_not_kept', 422, $why])
        ->and($refused->endsSession)->toBeFalse()
        ->and($row->status)->toBe('reduced')
        ->and($row->original_file_id)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('subject_id', $row->id)->pluck('reason', 'action')->all())->toBe(['vault.upload.refused' => "pdf_not_kept:{$why}"]);
})->with([
    'a script inside' => [fn (): string => UploadPdfs::withScript(), 'active_content'],
    'a password' => [fn (): string => UploadPdfs::locked(), 'pdf_encrypted'],
    'a broken file' => [fn (): string => substr(UploadPdfs::report(1), 0, 300), 'pdf_unreadable'],
    'a picture' => [fn (): string => CmsFixtures::jpeg(), 'type'],
    'a text file' => [fn (): string => 'not a PDF', 'type'],
    'the EICAR text' => [fn (): string => UploadPictures::eicar(), 'type'],
    'above the limit' => [fn (): string => UploadPdfs::report(1, [70 => '('.str_repeat('x', 11 * 1048576).')']), 'size'],
]);

it('follows the size the office set', function (): void {
    FactorsFixtures::allowSettings();
    app(SettingsService::class)->set('vault.pdf_original_max_mb', 1, SettingScope::global(), 'Small pilot limit');
    $large = UploadPdfs::report(1, [70 => '('.str_repeat('x', 1048576).')']);

    expect(pdfRefusal(fn () => keepPdf($this->owner, $this->session, $large))?->why)->toBe('size')
        ->and(keepPdf($this->owner, $this->session, UploadPdfs::report(1))->mime)->toBe('application/pdf');
});

it('takes a PDF only for an open upload that was opened from one', function (array $values, string $reason): void {
    $session = pdfSession($this->owner, $this->person, $values);

    $refused = pdfRefusal(fn () => keepPdf($this->owner, $session, UploadPdfs::report(1)));

    expect([$refused?->reason, $refused?->status])->toBe([$reason, 409])
        ->and(StoredFile::query()->count())->toBe(0);
})->with([
    'opened from photos' => [['from_pdf' => false], 'not_from_pdf'],
    'refused' => [['status' => 'refused', 'refuse_reason' => 'wrong_type'], 'upload_closed'],
    'abandoned' => [['status' => 'abandoned'], 'upload_closed'],
    'expired by the job' => [['status' => 'expired'], 'upload_closed'],
    'past its 24 hours' => [['expires_at' => '2027-01-15 05:59:59'], 'upload_closed'],
]);

it('takes it from whoever may upload for the person, and from nobody else', function (string $kind, bool $may): void {
    [$visitor, $person] = VaultFixtures::visitor($kind);
    $this->actingAs($visitor);
    // The row names the visitor, as if they had come past the route: the Action asks all the same.
    $session = pdfSession($visitor, $person);

    $work = fn () => keepPdf($visitor, $session, UploadPdfs::report(1));

    if ($may) {
        expect($work()->owner_person_id)->toBe($person->id);
    } else {
        expect($work)->toThrow(NotFoundHttpException::class)
            ->and(StoredFile::query()->count())->toBe(0);
    }
})->with([
    ['own', true], ['family manager', true], ['caregiver with vault_all', true],
    ['caregiver with other scopes', false], ['adult with a family share', false], ['adult without a share', false],
    ['doctor', false], ['supervisor', false], ['stranger', false],
]);

it('does not know the upload of another login, also of the same person', function (): void {
    [$caregiver] = VaultFixtures::visitor('caregiver with vault_all');

    expect(fn () => keepPdf($this->owner, pdfSession($caregiver, $this->person), UploadPdfs::report(1)))->toThrow(NotFoundHttpException::class)
        ->and(StoredFile::query()->count())->toBe(0);
});

it('waits for no other upload of the same login', function (): void {
    $refused = app(OneUploadAtATime::class)->run($this->owner->id,
        fn () => pdfRefusal(fn () => keepPdf($this->owner, $this->session, UploadPdfs::report(1))));

    expect($refused?->reason)->toBe('one_upload_at_a_time');
});

/** The work, while every place of the funnel is taken by pictures of others. */
function whileTheServerIsFull(Closure $work): mixed
{
    $funnel = app(RedrawFunnel::class);

    return $funnel->run(fn () => $funnel->run($work));
}

it('is checked in the same funnel as the pictures: with no place free it is told to come back', function (): void {
    Sleep::fake(syncWithCarbon: true);
    expect(config('core.files.reencode_parallel'))->toBe(2);

    $refused = whileTheServerIsFull(fn () => pdfRefusal(fn () => keepPdf($this->owner, $this->session, UploadPdfs::report(1))));

    // Nothing is wrong with the file: no word in the audit log, and the same PDF is kept a moment later.
    expect([$refused?->reason, $refused?->status, $refused?->retryAfter, $refused?->endsSession])->toBe(['busy_try_again', 503, 5, false])
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('subject_id', $this->session->id)->count())->toBe(0)
        ->and(keepPdf($this->owner, $this->session, UploadPdfs::report(1))->mime)->toBe('application/pdf');
});

it('takes no place for a file that is refused at a glance, or for a PDF that is kept already', function (): void {
    $kept = keepPdf($this->owner, $this->session, UploadPdfs::report(1));
    $next = pdfSession($this->owner, $this->person);
    Sleep::fake(syncWithCarbon: true);

    $answers = whileTheServerIsFull(fn (): array => [
        pdfRefusal(fn () => keepPdf($this->owner, $next, CmsFixtures::jpeg()))?->why,
        keepPdf($this->owner, $this->session, UploadPdfs::report(1))->id,
    ]);

    expect($answers)->toBe(['type', $kept->id]);
    Sleep::assertNeverSlept();
});

it('gives its place back when the PDF is refused', function (): void {
    Sleep::fake(syncWithCarbon: true);
    foreach ([1, 2, 3] as $try) {
        expect(pdfRefusal(fn () => keepPdf($this->owner, $this->session, UploadPdfs::withScript()))?->why)->toBe('active_content');
    }

    Sleep::assertNeverSlept();
});

it('refuses to run inside a transaction of the caller', function (): void {
    expect(fn () => DB::transaction(fn () => keepPdf($this->owner, $this->session, UploadPdfs::report(1))))->toThrow(LogicException::class)
        ->and(StoredFile::query()->count())->toBe(0);
});
