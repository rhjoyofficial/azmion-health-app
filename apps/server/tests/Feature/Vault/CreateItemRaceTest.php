<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Actions\Items\CreateVaultItem;
use App\Modules\Vault\Actions\Items\DeleteVaultItem;
use App\Modules\Vault\Actions\Items\UpdateVaultItem;
use App\Modules\Vault\Actions\Uploads\AbandonUpload;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultItemKind;
use Illuminate\Support\Facades\DB;
use Tests\Support\VaultPapers;
use Tests\Support\VaultRace;

/*
 * plan-WP-18 decisions 16, 18 and 28: two writes on one paper or one upload at the same moment, with real commits. The first
 * keeps its transaction open until the second waits for it. Each case was seen red with its lock taken out.
 */

beforeEach(function (): void {
    $this->race = new VaultRace;
    [$this->user, $this->person] = $this->race->patient();
});

afterEach(function (): void {
    $this->race->cleanUp();
});

function cirSave(User $user, Person $person, UploadSession $upload): Closure
{
    return fn () => app(CreateVaultItem::class)->handle($user, $person->id, $upload->id, VaultItemKind::Report, 'Blood test', '2026-01-10');
}

/** What another transaction does to the person under the lock: the record is gone. */
function cirRemovePerson(Person $person): Closure
{
    return function () use ($person): void {
        app(PersonRow::class)->lock($person->id);
        DB::table('persons')->where('id', $person->id)->update(['deleted_at' => now()]);
    };
}

it('makes one paper of two confirms', function (string $isolation): void {
    $upload = $this->race->committed(fn (): UploadSession => VaultPapers::upload($this->user, $this->person, [1, 2]));

    $answers = $this->race->overlap($isolation, cirSave($this->user, $this->person, $upload), cirSave($this->user, $this->person, $upload));

    expect($answers)->toBe(['ok', 'ok'])
        ->and((int) $this->race->value('SELECT count(*) FROM vault_items WHERE person_id = ?', [$this->person->id]))->toBe(1)
        ->and((int) $this->race->value('SELECT count(*) FROM timeline_entries WHERE person_id = ?', [$this->person->id]))->toBe(1)
        ->and((int) $this->race->value("SELECT count(*) FROM audit_logs WHERE action = 'vault.item.created' AND actor_role = 'PAT' AND occurred_at >= ?", [now()->format('Y-m-d H:i:s.uP')]))->toBe(1);
})->with(VaultRace::LEVELS);

it('ends in one truth when an upload is saved and given up at once', function (string $isolation, bool $saveFirst): void {
    $upload = $this->race->committed(fn (): UploadSession => VaultPapers::upload($this->user, $this->person, [1, 2]));
    $save = cirSave($this->user, $this->person, $upload);
    $giveUp = fn () => app(AbandonUpload::class)->handle($this->user, $this->person->id, $upload->id);

    $answers = $this->race->overlap($isolation, $saveFirst ? $save : $giveUp, $saveFirst ? $giveUp : $save);

    expect($answers)->toBe(['ok', 'upload_closed'])
        ->and($this->race->value('SELECT status FROM upload_sessions WHERE id = ?', [$upload->id]))->toBe($saveFirst ? 'confirmed' : 'abandoned')
        ->and((int) $this->race->value('SELECT count(*) FROM vault_items WHERE person_id = ?', [$this->person->id]))->toBe($saveFirst ? 1 : 0)
        ->and((int) $this->race->value('SELECT count(*) FROM files WHERE owner_person_id = ? AND deleted_at IS NULL', [$this->person->id]))->toBe($saveFirst ? 2 : 0)
        // Never a paper without its pages, and no page left of an upload that is gone.
        ->and((int) $this->race->value('SELECT count(*) FROM vault_item_pages WHERE upload_session_id = ?', [$upload->id]))->toBe($saveFirst ? 2 : 0)
        ->and((int) $this->race->value('SELECT count(*) FROM vault_item_pages p JOIN vault_items i ON i.id = p.vault_item_id JOIN files f ON f.id = p.file_id AND f.deleted_at IS NULL WHERE i.person_id = ?', [$this->person->id]))->toBe($saveFirst ? 2 : 0);
})->with(VaultRace::LEVELS)->with(['save first' => [true], 'give up first' => [false]]);

it('writes nothing for a person who is gone when the lock is given', function (string $isolation, string $write): void {
    [$upload, $item] = $this->race->committed(fn (): array => [VaultPapers::upload($this->user, $this->person), VaultPapers::paper($this->person)]);
    $version = $this->race->committed(fn (): string => ETag::forModel($item));
    $second = match ($write) {
        'open' => fn () => app(OpenUpload::class)->handle($this->user, $this->person->id, 1, false, 1000),
        'save' => cirSave($this->user, $this->person, $upload),
        'edit' => fn () => app(UpdateVaultItem::class)->handle($this->user, $this->person->id, $item->id, ['title' => 'Late'], $version),
        'delete' => fn () => app(DeleteVaultItem::class)->handle($this->user, $this->person->id, $item->id, $version),
        'give up' => fn () => app(AbandonUpload::class)->handle($this->user, $this->person->id, $upload->id),
    };

    expect($this->race->overlap($isolation, cirRemovePerson($this->person), $second))->toBe(['ok', 'not_found'])
        ->and((int) $this->race->value('SELECT count(*) FROM upload_sessions WHERE person_id = ?', [$this->person->id]))->toBe(1)
        ->and($this->race->value('SELECT status FROM upload_sessions WHERE id = ?', [$upload->id]))->toBe('reduced')
        ->and((int) $this->race->value("SELECT count(*) FROM vault_items WHERE person_id = ? AND status = 'active' AND title <> 'Late'", [$this->person->id]))->toBe(1);
})->with(VaultRace::LEVELS)->with(['open', 'save', 'edit', 'delete', 'give up']);

it('lets one of two saves of one page win', function (string $isolation): void {
    $item = $this->race->committed(fn (): VaultItem => VaultPapers::paper($this->person));
    $version = $this->race->committed(fn (): string => ETag::forModel($item));
    $edit = fn (string $title): Closure => fn () => app(UpdateVaultItem::class)->handle($this->user, $this->person->id, $item->id, ['title' => $title], $version);

    expect($this->race->overlap($isolation, $edit('First'), $edit('Second')))->toBe(['ok', 'stale_write'])
        ->and($this->race->value('SELECT title FROM vault_items WHERE id = ?', [$item->id]))->toBe('First')
        ->and($this->race->value('SELECT title FROM timeline_entries WHERE ref_id = ?', [$item->id]))->toBe('First');
})->with(VaultRace::LEVELS);
