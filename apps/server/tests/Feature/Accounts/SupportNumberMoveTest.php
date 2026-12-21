<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * plan-WP-08 decision 37: the support number move. Step 1 builds the PhoneChangeEvidence model and factory and the
 * casts of the new phone_change_requests columns; the guest submit, the check, approve and refuse add their cases here.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('casts the new columns of a support request: the new number encrypted, times, the two matches', function (): void {
    $request = PhoneChangeRequest::factory()->create();
    $request->forceFill([
        'new_phone_enc' => '+8801711000456', 'approved_at' => CarbonImmutable::now(), 'objected_at' => CarbonImmutable::now(),
        'name_matched' => true, 'birth_date_matched' => false,
    ])->save();
    $fresh = $request->refresh();

    expect($fresh->new_phone_enc)->toBe('+8801711000456')
        ->and(DB::table('phone_change_requests')->where('id', $request->id)->value('new_phone_enc'))->not->toContain('1711000456')
        ->and($fresh->approved_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->objected_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->name_matched)->toBeTrue()
        ->and($fresh->birth_date_matched)->toBeFalse();
});

it('makes evidence with no request first (the guest branch), and evidence tied to a request', function (): void {
    $orphan = PhoneChangeEvidence::factory()->create();
    $tied = PhoneChangeEvidence::factory()->forRequest(PhoneChangeRequest::factory()->create()->id)->create();

    expect($orphan->refresh()->request_id)->toBeNull()
        ->and($orphan->kind)->toBe('nid_photo')
        ->and(DB::table('files')->where('id', $orphan->file_id)->exists())->toBeTrue()
        ->and($tied->refresh()->request_id)->not->toBeNull();
});
