<?php

declare(strict_types=1);

use App\Core\Audit\AuditField;
use App\Core\Audit\AuditFieldClassifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Tests\Unit\Core\Audit\Fixtures\AuditSubject;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

function auditClassify(string $field, mixed $value, ?Model $subject = null): AuditField
{
    return (new AuditFieldClassifier)->classify($subject ?? PlainSubject::fixture(), $field, $value);
}

it('keeps ids, status, amounts, rates, flags and times in clear', function (string $field, mixed $value): void {
    expect(auditClassify($field, $value))->toBe(AuditField::Clear);
})->with([
    'own id' => ['id', '0194b3a0-0000-7000-8000-000000000001'],
    'foreign id' => ['booking_id', '0194b3a0-0000-7000-8000-000000000002'],
    'status' => ['status', 'confirmed'],
    'kind' => ['payment_kind', 'refund'],
    'amount' => ['fee_taka', 500],
    'rate' => ['commission_bp', 750],
    'flag' => ['is_sample', true],
    'time' => ['cancelled_at', CarbonImmutable::parse('2027-01-15 06:00:00')],
    'count' => ['retry_count', 3],
    'version' => ['version', 2],
]);

it('hashes personal names and every unknown field by default', function (string $field, mixed $value): void {
    expect(auditClassify($field, $value))->toBe(AuditField::Personal);
})->with([
    'name' => ['name', 'Rahima Begum'],
    'display name' => ['display_name', 'Rahima'],
    'phone' => ['phone', '01711000000'],
    'email' => ['email', 'r@example.com'],
    'birth date' => ['birth_date', '1990-05-01'],
    'blind index' => ['phone_hash', 'abc'],
    'unknown text' => ['diagnosis', 'type 2 diabetes'],
    'unknown number' => ['systolic', 150],
    'unknown date' => ['report_on', '2027-01-10'],
]);

it('hashes a clear-looking name whose value does not have that shape', function (string $field, mixed $value): void {
    expect(auditClassify($field, $value))->toBe(AuditField::Personal);
})->with([
    'national id number in an *_id field' => ['voter_id', '19901234567890123'],
    'text in an amount field' => ['fee_taka', '500 taka'],
    'text in a flag' => ['is_pregnant', 'yes'],
    'array in a status' => ['status', ['a' => 'b']],
]);

it('keeps only "changed" for encrypted columns and secrets', function (string $field): void {
    expect(auditClassify($field, 'x', AuditSubject::fixture()))->toBe(AuditField::Redacted);
})->with(['chief_complaint_enc', 'secret_note', 'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'pin_hash', 'voip_token_enc']);

it('follows the model declaration over the defaults', function (): void {
    $subject = AuditSubject::fixture(['value' => AuditField::Clear, 'status' => AuditField::Personal, 'password' => AuditField::Clear]);

    expect(auditClassify('value', 'anything', $subject))->toBe(AuditField::Clear)
        ->and(auditClassify('status', 'confirmed', $subject))->toBe(AuditField::Personal)
        ->and(auditClassify('password', 'x', $subject))->toBe(AuditField::Redacted)
        ->and(auditClassify('other', 'x', $subject))->toBe(AuditField::Personal);
});

it('never lets a declaration make an encrypted field clear', function (): void {
    $subject = AuditSubject::fixture(['notes_enc' => AuditField::Clear, 'secret_note' => AuditField::Clear]);

    expect(auditClassify('notes_enc', 'x', $subject))->toBe(AuditField::Redacted)
        ->and(auditClassify('secret_note', 'x', $subject))->toBe(AuditField::Redacted);
});
