<?php

declare(strict_types=1);

use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review RW8D2, section 9: two guards of OpenSupportNumberMoveJob that no test saw. What was true at the submit may not be
 * true when the queue comes round.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    [$this->user] = PeopleFixtures::patient();
    $this->old = (string) $this->user->phone_enc;
    $this->run = fn () => app()->call([new OpenSupportNumberMoveJob(PhoneChangeEvidence::factory()->create()->id, $this->user->id, $this->old, FlowsFixtures::phone(), true, true), 'handle']);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('U6: opens no request when no link can be put into the warning, and fails so that the queue tries again', function (): void {
    config(['app.url' => '']);

    expect($this->run)->toThrow(RuntimeException::class, 'APP_URL')
        ->and(PhoneChangeRequest::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(AccessFixtures::texts($this->old))->toBe([]);
});

// A switched-off account may move a lost number (plan decision 51, SupportNumberMoveTest); an erased one has nothing left to move.
it('U7: opens no request for an account that was erased, or is no patient account, since the submit', function (string $what): void {
    if ($what === 'erased') {
        DB::update("UPDATE users SET phone_enc = NULL, phone_hash = NULL, frozen_phone_hash = NULL, email = NULL, pin_hash = NULL, status = 'erased', erased_at = now() WHERE id = ?", [$this->user->id]);
    } else {
        // The table changes no kind while roles are held, so the staff account itself stands in for one that became it.
        $this->user = AccessFixtures::staff(['OPS']);
        $this->old = (string) $this->user->phone_enc;
    }

    ($this->run)();

    expect(PhoneChangeRequest::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(AccessFixtures::texts($this->old))->toBe([]);
})->with(['erased', 'a staff account']);
