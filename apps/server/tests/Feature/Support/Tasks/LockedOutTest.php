<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Support\Models\SupportTask;
use Tests\Support\MessageFixtures;
use Tests\Support\SupportFixtures;

/* "This was not me" (WP-07 decision 38): the login is frozen and the office finds it on its list (plan-WP-15 decision 23). */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot('2027-01-15 19:00:00');
    $this->patient = SupportFixtures::patient();
});

it('puts a login that its owner has frozen on the list, once, due when we open, and without its number', function (): void {
    foreach ([1, 2] as $press) {
        app(LockAccount::class)->byOwnerLink($this->patient->id);
    }

    $task = SupportTask::query()->sole();
    expect([$task->kind, $task->user_id, $task->due_at->toIso8601ZuluString()])->toBe(['locked_out', $this->patient->id, '2027-01-16T03:00:00Z']);
    $row = SupportFixtures::page(SupportFixtures::staff(), '/admin/support/tasks')['list']['data'][0];
    expect([$row['name'], $row['phone']])->toBe(['Rahima Begum', null]);
});

it('freezes the login also when the task cannot be written', function (): void {
    // Hours that nobody can read.
    MessageFixtures::setting('support.open_hours', []);

    app(LockAccount::class)->byOwnerLink($this->patient->id);
    expect(User::query()->findOrFail($this->patient->id)->status)->toBe('locked');
});
