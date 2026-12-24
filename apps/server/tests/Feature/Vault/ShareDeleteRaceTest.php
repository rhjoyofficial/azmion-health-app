<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Actions\Items\DeleteVaultItem;
use App\Modules\Vault\Actions\Shares\ExtendShare;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use App\Modules\Vault\Actions\Shares\ShareItemsWithDoctor;
use App\Modules\Vault\Models\VaultItem;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Tests\Support\VaultRace;

/*
 * plan-WP-18 decisions 19 and 43: a paper is shared, or its share is made longer, at the moment it is deleted. Whoever is first:
 * afterwards there is no live share, or the paper is still there. The two Actions are of two groups, so this could only be
 * written when both were in one branch.
 */

beforeEach(function (): void {
    $this->race = new VaultRace;
    [$this->user, $this->person] = $this->race->patient();
    $this->race->committed(function (): void {
        (new NotificationTemplateSeeder)->run();
        $this->paper = VaultItem::factory()->create(['person_id' => $this->person->id, 'uploaded_by' => $this->user->id]);
        $this->doctorId = Doctor::factory()->create()->id;
    });
    $version = $this->race->committed(fn (): string => ETag::forModel($this->paper));
    $this->delete = fn () => app(DeleteVaultItem::class)->handle($this->user, $this->person->id, $this->paper->id, $version);
    $this->share = fn () => app(ShareItemsWithDoctor::class)->handle($this->user, $this->person->id, [$this->paper->id], $this->doctorId, ShareEnd::inHours(24));
    $this->liveAndThere = fn (): array => $this->race->committed(function (): array {
        app()->forgetScopedInstances();

        return [count(app(DoctorShares::class)->live($this->person->id)), VaultItem::query()->findOrFail($this->paper->id)->status];
    });
});

afterEach(fn () => $this->race->cleanUp());

it('never leaves a live share on a deleted paper when both come at once', function (bool $deleteFirst, string $isolation): void {
    $answers = $deleteFirst
        ? $this->race->overlap($isolation, $this->delete, $this->share)
        : $this->race->overlap($isolation, $this->share, $this->delete);

    [$live, $status] = ($this->liveAndThere)();
    expect($live === 0 || $status === 'active')->toBeTrue()
        ->and($answers)->toBe($deleteFirst ? ['ok', 'item_gone'] : ['ok', 'ok'])
        ->and([$live, $status])->toBe([0, 'deleted']);
})->with(['the delete is first' => true, 'the share is first' => false])->with(VaultRace::LEVELS);

it('never leaves a longer share on a deleted paper when both come at once', function (bool $deleteFirst, string $isolation): void {
    $this->race->committed($this->share);
    $grant = $this->race->committed(function (): string {
        app()->forgetScopedInstances();

        return app(DoctorShares::class)->live($this->person->id)[0]->id;
    });
    $extend = fn () => app(ExtendShare::class)->handle($this->user, $this->person->id, $grant, ShareEnd::inHours(72));

    $answers = $deleteFirst ? $this->race->overlap($isolation, $this->delete, $extend) : $this->race->overlap($isolation, $extend, $this->delete);

    [$live, $status] = ($this->liveAndThere)();
    expect($live === 0 || $status === 'active')->toBeTrue()
        ->and($answers)->toBe($deleteFirst ? ['ok', 'share_ended'] : ['ok', 'ok'])
        ->and([$live, $status])->toBe([0, 'deleted']);
})->with(['the delete is first' => true, 'the extension is first' => false])->with(VaultRace::LEVELS);
