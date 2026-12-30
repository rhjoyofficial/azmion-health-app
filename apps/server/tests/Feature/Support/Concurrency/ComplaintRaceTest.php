<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Support\Actions\Complaints\AcceptAnswer;
use App\Modules\Support\Actions\Complaints\MoveComplaint;
use App\Modules\Support\Actions\Complaints\ReopenComplaint;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ComplaintFixtures;
use Tests\Support\RacePair;
use Tests\Support\SupportFixtures;

/*
 * The races of a complaint (plan-WP-15, N8 and N15), two connections that commit.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $this->pair = new RacePair;
    [$this->patient, $this->office, $this->colleague, $this->admin] = $this->pair->committed(function (): array {
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        SupportFixtures::dangerList();

        return [SupportFixtures::patient(), SupportFixtures::staff(), SupportFixtures::staff(['OPS'], 'Karim Office'), SupportFixtures::staff(['ADM'], 'Ada Admin')];
    });
});

afterEach(function (): void {
    // Tables without an id of their own, which down() does not find.
    $this->pair->committed(function (): void {
        DB::table('sms_day_pots')->delete();
        DB::table('notice_keys')->delete();
    });
    $this->pair->on(function (): void {
        // The guard keeps the rights of the admins, also from us.
        DB::statement('SET session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid', [$this->marker, $this->marker]);
    });
    $this->pair->down();
});

it('gives a case to one of two who take it at once (N8)', function (string $level): void {
    $case = $this->pair->committed(fn () => ComplaintFixtures::filed($this->patient));
    $answer = $this->pair->raceThenAgain($level, fn () => app(MoveComplaint::class)->take($this->office, $case->id), fn () => app(MoveComplaint::class)->take($this->colleague, $case->id));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'complaint_taken'])
        ->and($this->pair->on(fn (): ?string => $case->refresh()->assigned_to))->toBe($this->office->id);
})->with(RacePair::LEVELS);

it('ends or reopens a case, never both with the state of the other (N8)', function (string $level): void {
    $case = $this->pair->committed(fn () => ComplaintFixtures::answered($this->office, ComplaintFixtures::filed($this->patient)));
    $answer = $this->pair->raceThenAgain($level, fn () => app(ReopenComplaint::class)->handle($this->patient, $case->id, 'Not solved'), fn () => app(AcceptAnswer::class)->handle($this->patient, $case->id));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'no_answer_yet'])
        ->and($this->pair->on(fn (): string => $case->refresh()->status))->toBe('investigating');
})->with(RacePair::LEVELS);

it('refuses the doctor of a visit that is added in the same moment (N15)', function (string $level): void {
    [$case, $booking] = $this->pair->committed(function (): array {
        [$booking, $doctor] = ComplaintFixtures::visit($this->patient);
        DB::table('users')->where('id', $this->colleague->id)->update(['phone_hash' => DB::table('users')->where('id', $doctor->id)->value('phone_hash')]);

        return [ComplaintFixtures::filed($this->patient), $booking];
    });
    $second = function () use ($case): string {
        try {
            app(MoveComplaint::class)->take($this->colleague, $case->id);
        } catch (NotFoundHttpException) {
            return 'not found';
        }

        return 'taken';
    };
    $answer = $this->pair->raceThenAgain($level, fn () => app(MoveComplaint::class)->addVisit($this->admin, $case->id, $booking->id), $second);

    expect($answer)->toBe(['waited' => true, 'value' => 'not found', 'error' => null])
        ->and($this->pair->on(fn (): ?string => $case->refresh()->assigned_to))->toBeNull();
})->with(RacePair::LEVELS);
