<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Support\CallsCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;

uses(RefreshDatabase::class);

/* The health page: does our own job look at the open calls, and has nobody waited too long for the office (plan-WP-16 decisions 10, 11, 39). */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->problem = function (): ?string {
        app()->forgetScopedInstances();
        try {
            app(CallsCheck::class)->run();
        } catch (RuntimeException $red) {
            return $red->getMessage();
        }

        return null;
    };
});

it('is asked by the health page', function (): void {
    expect(config()->array('health.checks'))->toContain(CallsCheck::class)->and(($this->problem)())->toBeNull();
});

it('is red when nobody looks at an open call any more, and green when nobody is in one', function (): void {
    $this->scene->talking();
    expect(($this->problem)())->toBeNull();
    $this->scene->clock->advance('61 seconds');
    expect(($this->problem)())->toContain('nobody has looked');
    $this->scene->look();
    expect(($this->problem)())->toBeNull();
});

it('is red when a consult has waited a day for the answer of the office', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(7300);
    expect($this->scene->state()[3])->toBe('to_office')->and(($this->problem)())->toBeNull();
    $this->scene->clock->advance('25 hours');
    expect(($this->problem)())->toContain('24 hours');
    app(AnswerEnough::class)->byOffice(User::factory()->kind('staff')->create(), $this->scene->consultId, true, 'the doctor told us by phone');
    expect(($this->problem)())->toBeNull();
});

it('still waits for the office when the doctor has closed the consult: closing answers nothing', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(7300);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'closed', 'checklist_done_at' => now(), 'closed_at' => now(), 'close_kind' => 'no_prescription']);
    $this->scene->clock->advance('25 hours');
    expect(($this->problem)())->toContain('24 hours');

    app(AnswerEnough::class)->byOffice(User::factory()->kind('staff')->create(), $this->scene->consultId, true, 'the doctor told us by phone');
    expect(($this->problem)())->toBeNull()->and(DB::table('consults')->where('id', $this->scene->consultId)->value('status'))->toBe('closed');
});
