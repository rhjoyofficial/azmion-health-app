<?php

declare(strict_types=1);

use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultItemKind;
use Illuminate\Support\Facades\DB;

/*
 * The word lists of the vault stand twice, in an enum and in a CHECK of the database: they are the same words.
 */

/** @return list<string> the words a CHECK list allows, sorted */
function vaultCheckWords(string $constraint): array
{
    $definition = DB::scalar('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$constraint]);
    preg_match_all("/'([a-z_]+)'/", (string) $definition, $words);
    sort($words[1]);

    return $words[1];
}

it('knows the same words as the database', function (string $enum, string $constraint): void {
    $words = array_column($enum::cases(), 'value');
    sort($words);

    expect($words)->toBe(vaultCheckWords($constraint));
})->with([
    'kinds of an item' => [VaultItemKind::class, 'vault_items_kind_check'],
    'states of an upload' => [UploadStatus::class, 'upload_sessions_status_check'],
]);

it('lets a person choose five kinds; the other two are written by other modules (decision 17)', function (): void {
    expect(array_map(fn (VaultItemKind $kind): string => $kind->value, VaultItemKind::choices()))
        ->toBe(['report', 'image', 'prescription', 'discharge', 'other']);
});

it('takes pages only while an upload is open (decision 9)', function (): void {
    $open = array_filter(UploadStatus::cases(), fn (UploadStatus $status): bool => $status->isOpen());

    expect(array_column($open, 'value'))->toBe(['received', 'reduced']);
});

it('names the five sources a timeline row may point at (decision 23)', function (): void {
    expect(array_column(TimelineRef::cases(), 'value'))->toBe(['vault_item', 'consult', 'prescription', 'service_order', 'observation']);
});
