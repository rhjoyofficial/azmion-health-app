<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Models\ExportJob;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * plan-WP-08 decisions 29, 30 and 34: data requests, their origin and the export download count. Step 1 adds the
 * factory states for the new columns (Files: DataRightsRequestFactory, ExportJobFactory, PhoneChangeRequestFactory);
 * the request, cancel, transition and download Actions add their cases here.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('makes a request of each origin, and request is the default', function (string $state, string $origin): void {
    $made = $state === 'default' ? DataRightsRequest::factory()->create() : DataRightsRequest::factory()->{$state}()->create();

    expect(DB::table('data_rights_requests')->where('id', $made->id)->value('origin'))->toBe($origin);
})->with([
    'default' => ['default', 'request'],
    'from a tick-1 withdrawal' => ['fromConsentWithdrawal', 'consent_withdrawal'],
    'opened by operations' => ['fromOperations', 'operations'],
]);

it('makes a finished export that was downloaded a given number of times', function (): void {
    $job = ExportJob::factory()->downloaded(2)->create();

    expect(DB::table('export_jobs')->where('id', $job->id)->value('download_count'))->toBe(2)
        ->and(DB::table('export_jobs')->where('id', $job->id)->value('status'))->toBe('ready');
});

it('makes a pending support number move with both matches recorded and the new number kept encrypted', function (): void {
    $move = PhoneChangeRequest::factory()->support()->create()->refresh();

    expect($move->method)->toBe('support_check')
        ->and($move->status)->toBe('pending')
        ->and($move->name_matched)->toBeBool()
        ->and($move->birth_date_matched)->toBeBool()
        ->and($move->new_phone_enc)->toStartWith('+8801');
});
