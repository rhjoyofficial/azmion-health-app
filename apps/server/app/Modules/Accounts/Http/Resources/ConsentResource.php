<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Resources;

use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\ConsentAnswers;
use App\Modules\Accounts\Support\PeopleLists;
use Illuminate\Database\Eloquent\Collection;

/**
 * A consent row as its person or their family manager reads it (plan-WP-08 decision 28, FR-ACC-15): the text it is
 * about, what was done, how, and who did it. The proof of a code consent, the device and the consult stay out: they are
 * evidence for operations, not for the page.
 */
final class ConsentResource
{
    public function __construct(private readonly ConsentAnswers $answers) {}

    /** @return array<string, mixed> one row of the app (spec/05 M02 `/me/consents`) */
    public function forApi(ConsentRecord $record): array
    {
        return $this->rows(new Collection([$record]))[0];
    }

    /**
     * @param  Collection<int, ConsentRecord>  $records  with their text loaded or not
     * @return list<array<string, mixed>>
     */
    public function rows(Collection $records): array
    {
        $records->loadMissing('document');
        $givers = $this->giverNames($records);
        $notGiven = $this->answers->notGiven(array_values($records->map(fn (ConsentRecord $record): string => (string) $record->id)->all()));
        $caregivers = $this->caregiversOfLinks($records);
        $people = Person::query()->whereIn('id', $records->pluck('person_id')->unique()->values()->all())->pluck('display_name', 'id');

        return array_values($records->map(function (ConsentRecord $record) use ($givers, $caregivers, $people, $notGiven): array {
            $document = $record->document;
            $giver = $givers[$record->given_by_user_id] ?? null;
            // A spoken consent and a code consent are the person's own, whoever typed them in.
            $kind = match (true) {
                $record->method === 'caregiver_on_behalf' => 'caregiver',
                // A caregiver who gave their own link up (RecordConsent::endOfLink), not the manager who ended it.
                $record->target_type === 'caregiver_link' && ($caregivers[$record->target_id] ?? null) === $record->given_by_user_id => 'caregiver',
                $giver !== null && $giver['person_id'] === $record->person_id, in_array($record->method, ['doctor_verbal', 'patient_otp'], true) => 'self',
                default => 'guardian',
            };

            return [
                'id' => $record->id,
                'document_key' => $document?->key,
                'version' => $document?->version,
                'locale' => $document?->locale,
                'purposes' => is_array($document?->purposes) ? array_values($document->purposes) : [],
                'purpose' => $record->purpose,
                'action' => isset($notGiven[$record->id]) ? 'not_given' : $record->action,
                'method' => $record->method,
                'context' => $record->context,
                'given_by' => ['kind' => $kind, 'name' => (string) ($kind === 'self' ? $people[$record->person_id] ?? '' : $giver['name'] ?? '')],
                'recorded_at' => PeopleLists::iso($record->recorded_at),
                'document_id' => $record->consent_document_id,
            ];
        })->all());
    }

    /**
     * Who the caregiver of each link named by these rows is, in one query and only when a row names one.
     *
     * @param  Collection<int, ConsentRecord>  $records
     * @return array<string, string> link id => user id
     */
    private function caregiversOfLinks(Collection $records): array
    {
        $links = $records->where('target_type', 'caregiver_link')->pluck('target_id')->unique()->values()->all();

        return $links === [] ? [] : CaregiverLink::query()->whereIn('id', $links)->pluck('caregiver_user_id', 'id')->all();
    }

    /**
     * The own profile of each giver, in one query (no query a row).
     *
     * @param  Collection<int, ConsentRecord>  $records
     * @return array<string, array{person_id: string, name: string}>
     */
    private function giverNames(Collection $records): array
    {
        $ids = $records->pluck('given_by_user_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach (Person::query()->whereIn('user_id', $ids)->orderBy('created_at')->get(['id', 'user_id', 'display_name']) as $row) {
            $names[(string) $row->user_id] ??= ['person_id' => (string) $row->id, 'name' => (string) $row->display_name];
        }

        return $names;
    }
}
