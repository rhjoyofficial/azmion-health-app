<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Logging\AllowlistProcessor;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Review of the uploads, finding 6: the right is asked for the person of the paper, the bytes are those of the file. A row that
 * joins the paper of one person to the file of another must open nothing, and must be seen.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [, $this->other] = PeopleFixtures::patient('Kamal Hossain');
    $this->item = VaultPapers::paper($this->person, 1, ['original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id], withBytes: true);
    $this->lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line): void {
        if ($line->level === 'error') {
            $this->lines[] = $line;
        }
    });
});

afterEach(fn () => ContentFixtures::removeObjects());

function fowOpen(User $user, StoredFile $file): TestResponse
{
    return PeopleFixtures::api('GET', app(FileStore::class)->link($file, 'api.vault.files.show'), [], PeopleFixtures::app($user));
}

it('opens a page and an original PDF of the person of the paper, and logs no error', function (): void {
    foreach (VaultPapers::filesOf($this->item) as $file) {
        fowOpen($this->user, $file)->assertOk();
    }

    expect($this->lines)->toBe([]);
});

it('does not open the file of another person, and writes an error line with ids only', function (string $place, ?string $owner): void {
    $theirs = VaultPapers::file($this->other->id, 'a secret of somebody else', $place === 'original' ? 'application/pdf' : 'image/jpeg');
    if ($owner === null) {
        DB::table('files')->where('id', $theirs->id)->update(['owner_person_id' => null]);
    }
    $place === 'original'
        ? DB::table('vault_items')->where('id', $this->item->id)->update(['original_file_id' => $theirs->id])
        : DB::table('vault_item_pages')->where('vault_item_id', $this->item->id)->update(['file_id' => $theirs->id]);

    $answer = fowOpen($this->user, $theirs);

    $answer->assertNotFound();
    $ids = ['file_id' => $theirs->id, 'vault_item_id' => $this->item->id];
    expect((string) $answer->getContent())->not->toContain('secret')->not->toContain($this->other->id)
        ->and($this->lines)->toHaveCount(1)
        ->and($this->lines[0]->context)->toBe($ids)
        ->and($this->lines[0]->message)->not->toContain($this->item->title)->not->toContain('Kamal');
    // The log lets these ids through, so whoever reads the line finds the two rows.
    $kept = (new AllowlistProcessor)(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $this->lines[0]->message, $this->lines[0]->context));
    expect($kept->context)->toBe($ids);
})->with([
    'a page' => ['page', 'other'],
    'an original PDF' => ['original', 'other'],
    'a page whose file names nobody' => ['page', null],
]);
