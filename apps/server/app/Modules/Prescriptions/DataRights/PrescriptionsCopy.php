<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Prescriptions\Documents\LineText;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\CourseDays;
use App\Modules\Prescriptions\Support\CourseReminders;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxText;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use App\Modules\Prescriptions\Support\WordsSeal;
use Illuminate\Support\Facades\DB;

/**
 * The prescriptions of one person in the copy of their data (plan-WP-17 decision 20): every signed version, the newest first, with the
 * patient's part of the signed words. The other part (what the doctor was told and warned of) is never in it, and every copy says in the same
 * words that doctors keep notes, whether there are some or not: so nobody can read from it that there is something. A prescription that is
 * hidden from somebody is in it, because it is the person's own. The papers themselves are among the files of the health record.
 */
final readonly class PrescriptionsCopy
{
    private const array FHIR = ['signed' => 'active', 'amended' => 'stopped', 'cancelled' => 'cancelled'];

    public function __construct(private PrescriptionWords $words, private WordsSeal $seal, private LineText $text, private CourseDays $days) {}

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $locale = DB::table('persons')->where('id', $personId)->value('preferred_language') === 'en' ? 'en' : 'bn';
        $papers = Prescription::query()->where('person_id', $personId)->whereIn('status', PatientPapers::SIGNED)->pluck('number', 'id')->all();
        $versions = PrescriptionVersion::query()->with('start')->whereIn('prescription_id', array_keys($papers))->whereNotNull('signed_at')->orderByDesc('signed_at')->orderByDesc('id')->get();
        foreach ($versions as $version) {
            $this->version($part, $personId, (string) $papers[$version->prescription_id], $version, $locale);
        }
        $part->line('prescription_notes', SectionPart::word('prescription_notes'));

        $bundle->put($key, $part->toArray());
    }

    private function version(SectionPart $part, string $personId, string $number, PrescriptionVersion $version, string $locale): void
    {
        $day = $version->signed_at === null ? null : DhakaTime::date($version->signed_at);
        $head = [$number, SectionPart::word('prescription_version'), (string) $version->version_no, $day, SectionPart::word("prescription_status.{$version->status}")];
        if (! $this->seal->holds($version)) {
            // Words that nobody signed are shown to nobody, here as on the page.
            $part->line('prescription', ...$head)->line('prescription', SectionPart::word('prescription_unreadable'));

            return;
        }
        $words = $this->words->readPatient((string) $version->patient_words_enc);
        $part->line('prescription', ...$head, ...[trim($words->doctorNameEn), $words->doctorDegrees, $words->bmdcNumber]);
        if ($version->amend_reason !== null) {
            $part->line('prescription_changed', $version->amend_reason);
        }
        $part->line('prescription_diagnosis', $words->diagnosis);
        $part->line('prescription_weight', $words->weightKg === null ? null : "{$words->weightKg} kg");
        foreach ($words->lines as $index => $line) {
            $route = RxText::in($locale, "rx_paper.route.{$line->route}");
            $sentence = $locale === 'en' ? $line->sentenceEn : $line->sentenceBn;
            $toSell = $this->text->toSell($line, $locale);
            $part->line('prescription_medicine', trim("{$line->name} {$line->strength}"), self::contents($line), $line->typedByDoctor ? SectionPart::word('prescription_typed') : null, $route,
                // What the doctor wrote beside the dose stands under it, as on the paper, and never instead of it.
                $sentence, $line->ownWords, ...($toSell === null ? [] : [SectionPart::word('prescription_to_sell'), $toSell]));
            $part->resource(self::request($personId, $number, $version, $words, $line, $index + 1, $sentence, $route));
        }
        if ($version->status === 'signed') {
            $this->course($part, $version, $words);
        }
        foreach ($words->tests as $test) {
            $part->line('prescription_test', $test['name'], $test['note']);
        }
        $part->line('prescription_advice', ...($locale === 'en' ? [$words->adviceEn, $words->adviceBn] : [$words->adviceBn, $words->adviceEn]));
        $part->line('prescription_next_visit', $words->followUpOn);
        if ($version->status === 'cancelled') {
            $part->line('prescription_cancelled', $version->cancel_reason);
        }
    }

    /** From which day to which each medicine is taken, and when it rings: of the version that counts. */
    private function course(SectionPart $part, PrescriptionVersion $version, PatientWords $words): void
    {
        $items = CourseReminders::items($version);
        $bells = MedicationReminder::query()->whereIn('prescription_item_id', array_map(static fn (PrescriptionItem $item): string => $item->id, $items))->get()->keyBy('prescription_item_id');
        foreach ($this->days->of($words, $version->start?->starts_on->toDateString()) as $index => $days) {
            $name = $words->lines[$index]->name;
            if ($days->begins !== null || $days->last !== null) {
                $part->line('prescription_days', $name, $days->begins, SectionPart::word('prescription_until'), $days->last ?? SectionPart::word('prescription_no_end'));
            }
            $bell = isset($items[$index]) ? $bells->get($items[$index]->id) : null;
            if ($bell !== null) {
                $part->line('prescription_bell', $name, implode(', ', array_map(static fn (string $time): string => substr($time, 0, 5), $bell->times_local)),
                    $bell->is_active ? null : SectionPart::word('prescription_bell_off'));
            }
        }
    }

    private static function contents(WordsLine $line): string
    {
        return implode(' + ', array_map(static fn (array $one): string => trim($one['name'].' '.$one['strength']), $line->contents));
    }

    /** @return array<string, mixed> one medicine of one signed version */
    private static function request(string $personId, string $number, PrescriptionVersion $version, PatientWords $words, WordsLine $line, int $place, string $sentence, string $route): array
    {
        return [
            'resourceType' => 'MedicationRequest',
            'id' => "{$version->id}-{$place}",
            'extension' => [['url' => 'urn:dorodi:version', 'valueInteger' => $version->version_no]],
            'groupIdentifier' => ['system' => 'urn:dorodi:prescription', 'value' => $number],
            'status' => self::FHIR[$version->status] ?? 'unknown',
            'intent' => 'order',
            'medicationCodeableConcept' => ['text' => trim($line->name.' ('.self::contents($line).')')],
            'subject' => ['reference' => "Patient/{$personId}"],
            'authoredOn' => SectionPart::moment($version->signed_at),
            'requester' => ['display' => $words->doctorNameEn],
            'dosageInstruction' => [['text' => implode("\n", array_filter([$sentence, $line->ownWords], static fn (?string $one): bool => $one !== null && $one !== '')), 'route' => ['text' => $route]]],
        ];
    }
}
