<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Modules\Accounts\Support\Export\ExportFile;
use App\Modules\Vault\DataRights\VaultCopy;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultPapers;

/*
 * A value in the copy of the own data says what its page says: the normal range, and that the lab took the report back it was read from.
 * Without that a value that nobody stands behind any more goes to the next doctor as a good one.
 */

it('says the range of a value and that its report was withdrawn, in both files and both languages', function (string $locale, string $withdrawn): void {
    [, $person] = PeopleFixtures::patient();
    $person->forceFill(['preferred_language' => $locale])->save();
    $paper = VaultPapers::paper($person);
    VaultItem::query()->whereKey($paper->id)->update(['source' => 'partner_lab', 'status' => 'hidden', 'withdrawn_at' => CarbonImmutable::now(), 'withdrawn_reason' => 'wrong_person']);
    $value = ['person_id' => $person->id, 'value_num' => '5.1', 'unit' => 'mmol/L', 'ref_low' => '3.5', 'ref_high' => '4.5'];
    $gone = Observation::factory()->create([...$value, 'vault_item_id' => $paper->id]);
    $good = Observation::factory()->create($value);

    app(VaultCopy::class)->write('vault.items', $person->id, $bundle = new ExportBundle);
    $texts = ExportFile::build($person->refresh(), $bundle, CarbonImmutable::now())['texts'];
    $notes = [];
    foreach (json_decode($texts['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'] as $entry) {
        if ($entry['resource']['resourceType'] === 'Observation') {
            $notes[$entry['resource']['id']] = array_column($entry['resource']['note'] ?? [], 'text');
        }
    }

    expect(substr_count($texts['summary.html'], '3.5 - 4.5'))->toBe(2)
        ->and(substr_count($texts['summary.html'], $withdrawn))->toBe(1)
        ->and($notes[$gone->id])->toBe(['The report for this value was withdrawn.'])
        ->and($notes[$good->id])->toBe([]);
})->with([
    ['en', 'the report for this value was withdrawn'],
    ['bn', 'এই মানের রিপোর্টটি ফেরত নেওয়া হয়েছে'],
]);
