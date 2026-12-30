<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\PatientPapers;
use App\Modules\Prescriptions\Support\PrescriptionWords;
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

    public function __construct(private PrescriptionWords $words, private WordsSeal $seal) {}

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $isEnglish = DB::table('persons')->where('id', $personId)->value('preferred_language') === 'en';
        $papers = Prescription::query()->where('person_id', $personId)->whereIn('status', PatientPapers::SIGNED)->pluck('number', 'id')->all();
        $versions = PrescriptionVersion::query()->whereIn('prescription_id', array_keys($papers))->whereNotNull('signed_at')->orderByDesc('signed_at')->orderByDesc('id')->get();
        foreach ($versions as $version) {
            $this->version($part, $personId, (string) $papers[$version->prescription_id], $version, $isEnglish);
        }
        $part->line('prescription_notes', SectionPart::word('prescription_notes'));

        $bundle->put($key, $part->toArray());
    }

    private function version(SectionPart $part, string $personId, string $number, PrescriptionVersion $version, bool $isEnglish): void
    {
        $day = $version->signed_at === null ? null : DhakaTime::date($version->signed_at);
        $head = [$number, SectionPart::word('prescription_version'), (string) $version->version_no, $day, SectionPart::word("prescription_status.{$version->status}")];
        if (! $this->seal->holds($version)) {
            // Words that nobody signed are shown to nobody, here as on the page.
            $part->line('prescription', ...$head)->line('prescription', SectionPart::word('prescription_unreadable'));

            return;
        }
        $words = $this->words->readPatient((string) $version->patient_words_enc);
        $part->line('prescription', ...$head, ...[trim($words->doctorNameEn), $words->bmdcNumber]);
        $part->line('prescription_diagnosis', $words->diagnosis);
        foreach ($words->lines as $index => $line) {
            $sentence = $line->ownWords ?? ($isEnglish ? $line->sentenceEn : $line->sentenceBn);
            $part->line('prescription_medicine', $line->name, self::contents($line), $sentence);
            $part->resource(self::request($personId, $number, $version, $words, $line, $index + 1, $sentence));
        }
        foreach ($words->tests as $test) {
            $part->line('prescription_test', $test['name'], $test['note']);
        }
        $advice = $isEnglish ? $words->adviceEn ?? $words->adviceBn : $words->adviceBn ?? $words->adviceEn;
        $part->line('prescription_advice', $advice);
        $part->line('prescription_next_visit', $words->followUpOn);
        if ($version->status === 'cancelled') {
            $part->line('prescription_cancelled', $version->cancel_reason);
        }
    }

    private static function contents(WordsLine $line): string
    {
        return implode(' + ', array_map(static fn (array $one): string => trim($one['name'].' '.$one['strength']), $line->contents));
    }

    /** @return array<string, mixed> one medicine of one signed version */
    private static function request(string $personId, string $number, PrescriptionVersion $version, PatientWords $words, WordsLine $line, int $place, string $sentence): array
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
            'dosageInstruction' => [['text' => $sentence]],
        ];
    }
}
