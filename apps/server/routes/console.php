<?php

declare(strict_types=1);

use App\Core\Audit\SealAuditDay;
use App\Core\Http\Models\IdempotencyKey;
use App\Modules\Admin\Jobs\PromoteScheduledCms;
use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Jobs\PruneSlotsJob;
use App\Modules\Doctors\Jobs\ShiftTickJob;
use App\Modules\Doctors\Jobs\WarnCredentialsJob;
use App\Modules\Foundation\Jobs\PruneAuthRecords;
use App\Modules\Foundation\Jobs\TwoStepRoleGuardJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Audit (spec/01 section 7, NFR-09): seal yesterday's Dhaka day at 00:10 Dhaka, then re-check every seal.
// The job works out "yesterday" when it runs, not when this file is loaded.
Schedule::job(new SealAuditDay)->dailyAt('00:10')->timezone('Asia/Dhaka');
Schedule::command('audit:verify-seals')->dailyAt('00:40')->timezone('Asia/Dhaka')->withoutOverlapping();

// Partitions (plan-WP-02): keep this month and the next three ready for every partitioned table.
Schedule::command('core:partitions')->monthlyOn(1, '01:00')->timezone('Asia/Dhaka')->withoutOverlapping();

// Idempotency (spec/05 1.6): forget keys past api.idempotency_hours.
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])->hourly()->withoutOverlapping();

// Sign-in (plan-WP-07): prune spent codes, tickets and old auth events; re-apply the two-step role list (R11).
Schedule::job(new PruneAuthRecords)->dailyAt('03:30')->timezone('Asia/Dhaka')->withoutOverlapping();
Schedule::job(new TwoStepRoleGuardJob)->dailyAt('03:15')->timezone('Asia/Dhaka')->withoutOverlapping();

// CMS (plan-WP-09 decision 41): fold due schedules into the published pointer; the reader already serves them.
Schedule::job(new PromoteScheduledCms)->everyMinute()->withoutOverlapping();

// Bookable times (plan-WP-11 decision 37): the new last day for every doctor, then the old free ones go.
Schedule::job(new GenerateSlotsJob)->dailyAt('01:00')->timezone('Asia/Dhaka')->withoutOverlapping();
Schedule::job(new PruneSlotsJob)->dailyAt('02:30')->timezone('Asia/Dhaka')->withoutOverlapping();

// Doctors' documents (plan-WP-11 decision 17): one ends with its last day in Dhaka. Every hour, so a run that failed at midnight is
// made good before the morning; the reminders go out at eight.
Schedule::job(new ExpireCredentialsJob)->hourlyAt(5)->timezone('Asia/Dhaka')->withoutOverlapping();
Schedule::job(new WarnCredentialsJob)->dailyAt('08:00')->timezone('Asia/Dhaka')->withoutOverlapping();

// The duty roster (plan-WP-11 decision 44): starts and closes published shifts. Who is on duty is read by the clock, never from this.
Schedule::job(new ShiftTickJob)->everyMinute()->withoutOverlapping();
