<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Support\PersonRow;
use Illuminate\Support\Facades\DB;
use Tests\Support\VaultPapers;
use Tests\Support\VaultRace;

/*
 * Review of the uploads, finding 2: the two ceilings at the last place, with real commits. Both are asked after the lock on the
 * person is given; a count taken before it would let both sides in.
 */

beforeEach(function (): void {
    $this->race = new VaultRace;
    [$this->user, $this->person] = $this->race->patient();
});

afterEach(function (): void {
    $this->race->cleanUp();
});

function ucrOpen(User $user, Person $person): Closure
{
    return fn () => app(OpenUpload::class)->handle($user, $person->id, 1, false, 1000);
}

it('gives the last place of one login to one of two', function (string $isolation): void {
    $this->race->committed(function (): void {
        for ($i = 0; $i < 9; $i++) {
            VaultPapers::upload($this->user, $this->person, []);
        }
    });

    $answers = $this->race->overlap($isolation, ucrOpen($this->user, $this->person), ucrOpen($this->user, $this->person));

    expect($answers)->toBe(['ok', 'too_many_open_uploads'])
        ->and((int) $this->race->value('SELECT count(*) FROM upload_sessions WHERE person_id = ?', [$this->person->id]))->toBe(10);
})->with(VaultRace::LEVELS);

it('sees a file that filled the vault while it waited', function (string $isolation): void {
    $fill = function (): void {
        app(PersonRow::class)->lock($this->person->id);
        VaultPapers::row($this->person->id, values: ['size_bytes' => 2 * 1024 ** 3]);
    };

    expect($this->race->overlap($isolation, $fill, ucrOpen($this->user, $this->person)))->toBe(['ok', 'vault_full'])
        ->and((int) $this->race->value('SELECT count(*) FROM upload_sessions WHERE person_id = ?', [$this->person->id]))->toBe(0);
})->with(VaultRace::LEVELS);

it('sees the space that a purge gave back while it waited', function (string $isolation): void {
    $file = $this->race->committed(fn (): string => VaultPapers::row($this->person->id, values: ['size_bytes' => 2 * 1024 ** 3]));
    $purge = function () use ($file): void {
        app(PersonRow::class)->lock($this->person->id);
        DB::table('files')->where('id', $file)->update(['deleted_at' => now()]);
    };

    expect($this->race->overlap($isolation, $purge, ucrOpen($this->user, $this->person)))->toBe(['ok', 'ok']);
})->with(VaultRace::LEVELS);
