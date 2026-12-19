<?php

declare(strict_types=1);

use App\Core\Settings\ScopeType;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingType;

it('accepts a value that fits its type and limits', function (SettingType $type, mixed $value, mixed $min, mixed $max, mixed $allowed): void {
    expect($type->problem($value, $min, $max, $allowed))->toBeNull();
})->with([
    'bool' => [SettingType::Bool, false, null, null, null],
    'int in range' => [SettingType::Int, 60, 1, 60, null],
    'money zero' => [SettingType::MoneyTaka, 0, null, null, null],
    'bp at 100%' => [SettingType::Bp, 10000, 0, 10000, null],
    'text length' => [SettingType::Text, 'Dorodi', 2, 40, null],
    'enum value' => [SettingType::Enum, 'bangla', null, null, ['latin', 'bangla']],
    'text list subset' => [SettingType::TextList, ['image/png'], 1, null, ['image/png', 'application/pdf']],
    'int list items' => [SettingType::IntList, [24, 72], 1, 6, ['item_min' => 1, 'item_max' => 8760]],
    'json numbers in range' => [SettingType::Json, ['patient' => 90, 'doctor' => 30], 1, 365, ['required_keys' => ['patient', 'doctor']]],
    'file id' => [SettingType::File, '0193b3a0-7c4e-7a1b-9c3d-2f1e0a9b8c7d', null, null, null],
    'file empty when nullable' => [SettingType::File, null, null, null, ['nullable' => true]],
    'duration' => [SettingType::Duration, 120, 30, 600, null],
]);

it('refuses a value that does not fit, and says why', function (SettingType $type, mixed $value, mixed $min, mixed $max, mixed $allowed, string $why): void {
    expect($type->problem($value, $min, $max, $allowed))->toBe($why);
})->with([
    'bool as text' => [SettingType::Bool, 'true', null, null, null, 'must be true or false'],
    'int as float' => [SettingType::Int, 5.0, null, null, null, 'must be a whole number'],
    'int as numeric text' => [SettingType::Int, '5', null, null, null, 'must be a whole number'],
    'int below min' => [SettingType::Int, 0, 1, 60, null, 'must be at least 1'],
    'int above max' => [SettingType::Int, 61, 1, 60, null, 'must be at most 60'],
    'negative money' => [SettingType::MoneyTaka, -1, null, null, null, 'must not be negative'],
    'fractional money' => [SettingType::MoneyTaka, 12.5, null, null, null, 'must be a whole number'],
    'bp above 100%' => [SettingType::Bp, 10001, null, null, null, 'must be at most 10000 (100%)'],
    'negative bp' => [SettingType::Bp, -1, null, null, null, 'must not be negative'],
    'text too short' => [SettingType::Text, 'B', 2, 40, null, 'must be at least 2 characters long'],
    'enum outside list' => [SettingType::Enum, 'arabic', null, null, ['latin', 'bangla'], 'must be one of: latin, bangla'],
    'text list item outside list' => [SettingType::TextList, ['application/zip'], 1, null, ['image/png'], 'may not hold application/zip; allowed: image/png'],
    'text list empty' => [SettingType::TextList, [], 1, null, null, 'must be at least 1 items'],
    'text list repeated' => [SettingType::TextList, ['a', 'a'], null, null, null, 'must not repeat an item'],
    'text list as map' => [SettingType::TextList, ['x' => 'a'], null, null, null, 'must be a list'],
    'int list item too big' => [SettingType::IntList, [9000], null, null, ['item_min' => 1, 'item_max' => 8760], 'each item must be at most 8760'],
    'int list too long' => [SettingType::IntList, [1, 2, 3], 1, 2, null, 'must be at most 2 items'],
    'json missing key' => [SettingType::Json, ['patient' => 90], null, null, ['required_keys' => ['patient', 'doctor']], 'must have the key doctor'],
    'json number out of range' => [SettingType::Json, ['a' => ['b' => 0]], 1, 365, null, 'each number must be at least 1'],
    'json float' => [SettingType::Json, ['a' => 1.5], null, null, null, 'must hold whole numbers only'],
    'json scalar' => [SettingType::Json, 'x', null, null, null, 'must be an object or a list'],
    'file not a uuid' => [SettingType::File, 'logo.png', null, null, null, 'must be a file id'],
    'file empty when not nullable' => [SettingType::File, null, null, null, null, 'must be a file id'],
    'file not a uuid when nullable' => [SettingType::File, 'logo.png', null, null, ['nullable' => true], 'must be a file id'],
]);

it('reads a scope chain from the most specific level to global', function (): void {
    $doctor = '0193b3a0-7c4e-7a1b-9c3d-000000000001';
    $speciality = '0193b3a0-7c4e-7a1b-9c3d-000000000002';
    $role = '0193b3a0-7c4e-7a1b-9c3d-000000000004';

    expect(SettingScope::lookup(doctor: $doctor, speciality: $speciality, role: $role)->chain())->toBe([
        [ScopeType::Doctor, $doctor],
        [ScopeType::Speciality, $speciality],
        [ScopeType::Role, $role],
        [ScopeType::Global, null],
    ])
        ->and(SettingScope::global()->chain())->toBe([[ScopeType::Global, null]])
        ->and(SettingScope::doctor($doctor)->target())->toBe([ScopeType::Doctor, $doctor])
        ->and(SettingScope::global()->target())->toBe([ScopeType::Global, null])
        ->and(SettingScope::lookup(doctor: $doctor, speciality: $speciality)->key())
        ->toBe("doctor:{$doctor}|speciality:{$speciality}|global");
});

it('writes to one scope only and takes uuids only', function (): void {
    $id = '0193b3a0-7c4e-7a1b-9c3d-000000000001';

    expect(fn () => SettingScope::lookup(doctor: $id, speciality: $id)->target())
        ->toThrow(InvalidArgumentException::class, 'one scope only')
        ->and(fn () => SettingScope::doctor('42'))
        ->toThrow(InvalidArgumentException::class, 'must be a uuid');
});

// plan-WP-09 decision 9 (review R23): the generic editor reaches every key, so two server rules are tightened.
it('accepts what the tightened rules still allow', function (SettingType $type, mixed $value, mixed $min, mixed $max, mixed $allowed): void {
    expect($type->problem($value, $min, $max, $allowed))->toBeNull();
})->with([
    'int map with exactly its keys' => [SettingType::Json, ['default' => 2000, 'symptoms' => 1000, 'chat' => 1000], 100, 10000, ['required_keys' => ['default', 'symptoms', 'chat']]],
    'rate limit pairs' => [SettingType::Json, ['per_phone' => [5, 60], 'per_ip' => [60, 60]], 1, 10000, null],
    'bilingual text without limits' => [SettingType::Json, ['bn' => 'সেবা নেই', 'en' => 'Not covered'], null, null, ['required_keys' => ['bn', 'en']]],
    'text keys without limits may carry more keys' => [SettingType::Json, ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN', 'extra' => 'X'], null, null, ['required_keys' => ['receipt', 'invoice', 'credit_note']]],
    'Bangla text' => [SettingType::Text, 'দরদী', null, 40, null],
    'text with spaces and punctuation' => [SettingType::Text, 'Sample 09600-000000 (24/7)', null, null, null],
    'text list of plain items' => [SettingType::TextList, ['bn', 'en'], 1, null, ['bn', 'en']],
]);

it('refuses what the tightened rules close, and says why', function (SettingType $type, mixed $value, mixed $min, mixed $max, mixed $allowed, string $why): void {
    expect($type->problem($value, $min, $max, $allowed))->toBe($why);
})->with([
    'a number as text in an int map' => [SettingType::Json, ['patient' => '90', 'doctor' => 30], 1, 365, ['required_keys' => ['patient', 'doctor']], 'must hold whole numbers only'],
    'a word in an int map' => [SettingType::Json, ['default' => 'x', 'symptoms' => 1000, 'chat' => 1000], 100, 10000, ['required_keys' => ['default', 'symptoms', 'chat']], 'must hold whole numbers only'],
    'true in a rate limit' => [SettingType::Json, ['per_ip' => [true, 60]], 1, 10000, null, 'must hold whole numbers only'],
    'null in a rate limit' => [SettingType::Json, ['per_ip' => [60, null]], 1, 10000, null, 'must hold whole numbers only'],
    'a key the int map does not name' => [SettingType::Json, ['patient' => 90, 'doctor' => 30, 'nurse' => 10], 1, 365, ['required_keys' => ['patient', 'doctor']], 'may not have the key nurse'],
    'a line break in text' => [SettingType::Text, "Dorodi\nHealth", 2, 40, null, 'must not hold control characters (line breaks, tabs)'],
    'a tab in text' => [SettingType::Text, "Dorodi\tHealth", 2, 40, null, 'must not hold control characters (line breaks, tabs)'],
    'a bell in text' => [SettingType::Text, "Dorodi\x07", 2, 40, null, 'must not hold control characters (line breaks, tabs)'],
    'a DEL in text' => [SettingType::Text, "Dorodi\x7F", 2, 40, null, 'must not hold control characters (line breaks, tabs)'],
    'a C1 control in text' => [SettingType::Text, "Dorodi\u{0085}", 2, 40, null, 'must not hold control characters (line breaks, tabs)'],
    'a line break in a list item' => [SettingType::TextList, ["image/png\r\n"], 1, null, null, 'must not hold control characters (line breaks, tabs)'],
]);
