<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Prescriptions\Checks\RunningLine;
use App\Modules\Vault\Support\PapersForDoctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What stands beside the draft about the patient (plan-WP-17 decisions 7, 16 and 17): age, sex, the allergies of the profile, and the
 * medicines of Dorodi that still run and that this doctor may read. That something is hidden is never said here, only that it can be.
 */
final class PatientBox
{
    public function __construct(
        private readonly PrepareWords $words,
        private readonly RunningMedicines $running,
        private readonly AllergyWords $allergies,
        private readonly BirthDate $births,
        private readonly PapersForDoctor $papers,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function of(User $doctor, string $personId, ?string $prescriptionId, SafetyFacts $facts, string $locale): array
    {
        $person = Patient::get($personId);
        $rows = DB::table('person_allergies')->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get(['substance', 'severity', 'source', 'created_at']);
        $known = $this->allergies->contentsOf(array_values(array_unique($rows->pluck('substance')->all())));
        $asked = $this->words->asked($personId, $facts);

        return [
            'name' => $person->name,
            'age' => $person->birthDate === null ? null : $this->births->age($person->birthDate),
            'sex' => $person->sex,
            'asked' => ['age' => $asked->age, 'pregnancy' => $asked->pregnancy, 'weight' => $asked->weight],
            'allergies' => $rows->map(static fn (object $one): array => [
                'words' => $one->substance, 'severity' => $one->severity, 'saidBy' => $one->source, 'on' => DhakaTime::date(CarbonImmutable::parse($one->created_at)),
                'known' => isset($known[$one->substance]),
            ])->values()->all(),
            'running' => array_map(static fn (RunningLine $line): array => ['name' => $line->name, 'number' => $line->number],
                $this->running->visibleTo($doctor->id, $personId, $prescriptionId, DhakaTime::date($this->clock->now()))),
            'papers' => $this->papers->prescriptionsOf($doctor, $personId),
        ];
    }
}
