<?php

declare(strict_types=1);

namespace App\Modules\Vault\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\ShownValue;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The health records of one person in the copy of their data (plan-WP-18 decision 51): their papers, the newest first, with
 * every page and the kept original PDF, and their values. A paper counts by whose record it is in (`person_id`), never by who
 * added it, who may see it or whose family it is.
 *
 * A paper that is hidden from others is in it, because it is the person's own; a deleted one, an upload that was not saved
 * and a value that was taken back are not. What a doctor wrote about an alert belongs to the doctor's record. The timeline is only a list of these papers and
 * values and of the records of other modules, so it adds nothing here.
 */
final class VaultCopy
{
    private const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $patient = ['reference' => "Patient/{$personId}"];

        $items = VaultItem::query()->where('person_id', $personId)->where('status', '<>', 'deleted')->orderByDesc('occurred_on')->orderByDesc('id')->get();
        $pages = VaultItemPage::query()->whereIn('vault_item_id', $items->pluck('id'))->orderBy('page_no')->get()->groupBy('vault_item_id');
        $mimes = StoredFile::query()->whereIn('id', [...$pages->flatten()->pluck('file_id'), ...$items->pluck('file_id')->filter(), ...$items->pluck('original_file_id')->filter()])->pluck('mime', 'id')->all();
        foreach ($items as $index => $item) {
            $files = $this->filesOf($item, $pages->get($item->id) ?? new Collection, $index + 1, $mimes);
            foreach ($files as $name => $fileId) {
                $bundle->addFile($key, $fileId, $name);
            }
            $this->paper($part, $patient, $item, $files, $mimes);
        }

        $papers = array_flip($items->pluck('id')->all());
        // Read as the pages read them: with the range, and with what became of the report.
        foreach (ShownValue::of(Observation::query()->where('person_id', $personId)->whereNull('deleted_at')->orderByDesc('observed_at')->orderByDesc('id')->get()) as $shown) {
            $this->value($part, $patient, $shown, isset($papers[$shown->row->vault_item_id]));
        }

        $bundle->put($key, $part->toArray());
    }

    /**
     * @param  Collection<int, VaultItemPage>  $pages
     * @param  array<string, string>  $mimes
     * @return array<string, string> the name in the zip => the id of the file: the pages in order, then the original PDF
     */
    private function filesOf(VaultItem $item, Collection $pages, int $number, array $mimes): array
    {
        $files = [];
        foreach ($pages as $page) {
            $files["files/{$number}-{$page->page_no}.".self::extension($mimes[$page->file_id] ?? '')] = $page->file_id;
        }
        // A paper another module made has one file and no page rows.
        if ($files === [] && $item->file_id !== null) {
            $files["files/{$number}-1.".self::extension($mimes[$item->file_id] ?? '')] = $item->file_id;
        }
        if ($item->original_file_id !== null) {
            $files["files/{$number}-original.pdf"] = $item->original_file_id;
        }

        return $files;
    }

    private static function extension(string $mime): string
    {
        return self::EXTENSIONS[$mime] ?? throw new LogicException('a file of the vault has a kind the copy of the data has no ending for');
    }

    /**
     * @param  array{reference: string}  $patient
     * @param  array<string, string>  $files
     * @param  array<string, string>  $mimes
     */
    private function paper(SectionPart $part, array $patient, VaultItem $item, array $files, array $mimes): void
    {
        $day = $item->occurred_on->format('Y-m-d');
        $content = [];
        foreach ($files as $name => $fileId) {
            $content[] = ['attachment' => ['contentType' => $mimes[$fileId] ?? 'application/pdf', 'url' => $name]];
        }
        $part->resource([
            'resourceType' => 'DocumentReference',
            'id' => $item->id,
            'status' => 'current',
            'type' => ['text' => $item->kind],
            'subject' => $patient,
            'date' => SectionPart::moment($item->created_at),
            'description' => $item->title,
            'content' => $content === [] ? [['attachment' => ['title' => $item->title]]] : $content,
            'context' => ['period' => ['start' => $day, 'end' => $day]],
            'extension' => [['url' => 'urn:dorodi:vault-source', 'valueString' => $item->source]],
        ]);

        $hasOriginal = $item->original_file_id !== null;
        $pageCount = count($files) - ($hasOriginal ? 1 : 0);
        $part->line('vault_item', $item->title, SectionPart::word("vault_kind.{$item->kind}"), $day, SectionPart::word("vault_source.{$item->source}"),
            ...($pageCount > 0 ? [SectionPart::word('pages'), (string) $pageCount] : []),
            ...($hasOriginal ? [SectionPart::word('original_pdf')] : []),
            ...($files === [] ? [] : [implode(', ', array_keys($files))]));
    }

    /** @param  array{reference: string}  $patient */
    private function value(SectionPart $part, array $patient, ShownValue $shown, bool $hasPaper): void
    {
        $value = $shown->row;
        $unit = (string) $value->unit;
        $amount = fn (float|string|null $number): ?array => $number === null ? null : array_filter(['value' => (float) $number, 'unit' => $unit], fn (mixed $one): bool => $one !== '');
        $number = self::plain($value->value_num);
        $range = array_filter(['low' => $amount($value->ref_low), 'high' => $amount($value->ref_high)]);
        $notes = [...($number !== null && $value->value_text !== null ? [['text' => $value->value_text]] : []), ...($shown->isReportWithdrawn ? [['text' => 'The report for this value was withdrawn.']] : [])];
        $part->resource(array_filter([
            'resourceType' => 'Observation',
            'id' => $value->id,
            'status' => 'final',
            'code' => ['coding' => [['system' => 'urn:dorodi:observation', 'code' => $value->code]], 'text' => $value->label],
            'subject' => $patient,
            'effectiveDateTime' => SectionPart::moment($value->observed_at),
            // FHIR takes one value: a number without a unit says too little for a quantity and goes in as text.
            'valueQuantity' => $number !== null && $unit !== '' ? $amount($value->value_num) : null,
            'valueString' => $number !== null && $unit !== '' ? null : ($value->value_text ?? $number),
            'note' => $notes === [] ? null : $notes,
            'referenceRange' => $range === [] ? null : [$range],
            'interpretation' => $value->is_critical ? [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-ObservationInterpretation', 'code' => 'AA']], 'text' => 'critical']] : null,
            'derivedFrom' => $hasPaper ? [['reference' => "DocumentReference/{$value->vault_item_id}"]] : null,
            'extension' => [['url' => 'urn:dorodi:value-source', 'valueString' => $value->source]],
        ], fn (mixed $field): bool => $field !== null));

        $part->line('vault_value', $value->label, $number === null ? null : trim("{$number} {$unit}"), $value->value_text, SectionPart::day($value->observed_at),
            SectionPart::word("vault_value_source.{$value->source}"), $value->is_critical ? SectionPart::word('vault_danger') : null,
            ...($shown->low === null && $shown->high === null ? [] : [SectionPart::word('vault_range'), trim("{$shown->low} - {$shown->high}")]),
            ...($shown->isOutsideRange ? [SectionPart::word('vault_outside')] : []), ...($shown->isReportWithdrawn ? [SectionPart::word('vault_withdrawn')] : []));
    }

    /** 4.2000 as 4.2: the four places are how the database keeps it, not what somebody measured. The model gives a decimal string. */
    private static function plain(float|string|null $number): ?string
    {
        $text = (string) $number;

        return $number === null ? null : (str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text);
    }
}
