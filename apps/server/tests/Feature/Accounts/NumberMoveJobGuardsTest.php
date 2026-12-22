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

it('U7: opens no request for an account that was closed, or is no patient account any more, since the submit', function (string $set): void {
    DB::update("UPDATE users SET {$set} WHERE id = ?", [$this->user->id]);

    ($this->run)();

    expect(PhoneChangeRequest::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(AccessFixtures::texts($this->old))->toBe([]);
})->with(['closed' => ["status = 'closed'"], 'a staff account' => ["account_kind = 'staff'"]]);
