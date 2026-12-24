<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\ConsentAnswers;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FormerFamily;
use Illuminate\Support\Facades\DB;

/**
 * `accounts.consent` (plan-WP-08 decisions 30 and 31): every consent row of the person, oldest first, and the frozen
 * text of each document they answered, as `consents/{key}-v{version}-{locale}.txt`. Who gave it by name only while they
 * manage or care for the person.
 */
final class ConsentSection implements PersonDataSection
{
    public const string KEY = 'accounts.consent';

    public function __construct(
        private readonly Families $families,
        private readonly FormerFamily $former,
        private readonly Clock $clock,
        private readonly ConsentAnswers $answers,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['consent_records'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $known = $this->knownToday($personId);
        $rows = DB::table('consent_records as r')->leftJoin('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->leftJoin('persons as giver', 'giver.user_id', '=', 'r.given_by_user_id')
            ->where('r.person_id', $personId)->orderBy('r.recorded_at')->orderBy('r.id')
            ->get(['r.id', 'r.given_by_user_id', 'r.action', 'r.context', 'r.purpose', 'r.method', 'r.recorded_at', 'd.key', 'd.version', 'd.locale', 'd.title', 'd.body', 'giver.id as giver_id', 'giver.display_name as giver_name']);

        $notGiven = $this->answers->notGiven(array_values($rows->map(fn (object $row): string => (string) $row->id)->all()));

        foreach ($rows as $row) {
            $what = (string) ($row->key ?? $row->purpose ?? $row->context);
            $part->resource([
                'resourceType' => 'Consent',
                'id' => (string) $row->id,
                'status' => $row->action === 'given' ? 'active' : 'inactive',
                'scope' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/consentscope', 'code' => 'patient-privacy']]],
                'category' => [['text' => $what]],
                'patient' => ['reference' => "Patient/{$personId}"],
                'dateTime' => SectionPart::moment($row->recorded_at),
                'policyRule' => ['text' => $row->key === null ? $what : "{$row->key} v{$row->version} {$row->locale}"],
            ]);
            $part->line('consent', (string) ($row->title ?? $what), $row->version === null ? null : SectionPart::word('version'), $row->version === null ? null : (string) $row->version,
                SectionPart::word('action.'.(isset($notGiven[$row->id]) ? 'not_given' : $row->action)), SectionPart::day($row->recorded_at),
                $row->giver_id === null ? null : SectionPart::word('by'), match (true) {
                    $row->giver_id === null => null,
                    $row->giver_id === $personId => SectionPart::word('me'),
                    in_array($row->given_by_user_id, $known, true) => (string) $row->giver_name,
                    default => SectionPart::word('former_member'),
                });
            if ($row->key !== null) {
                $part->file("consents/{$row->key}-v{$row->version}-{$row->locale}.txt", $row->title."\n\n".$row->body."\n");
            }
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    /**
     * The logins whose name may stand in the copy: who manages the person today (of a removed dependant: the managers it
     * was removed from), and who cares for them under a live link. Anyone else gave the consent as somebody the family
     * may no longer know, so the copy says "a former member" (review RW8D1, M1).
     *
     * @return list<string>
     */
    private function knownToday(string $personId): array
    {
        $managers = array_map(fn (User $user): string => $user->id,
            [...$this->families->managersOf(Person::query()->findOrFail($personId)), ...$this->former->managersOf($personId)]);
        $carers = DB::table('caregiver_links')->where('person_id', $personId)->where('status', 'active')
            ->where(fn ($live) => $live->whereNull('valid_until')->orWhere('valid_until', '>', $this->clock->now()))->pluck('caregiver_user_id')->map(strval(...))->all();

        return array_values([...$managers, ...$carers]);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $rows = DB::table('consent_records')->where('person_id', $personId)->count();

        return (new ErasureReport)->kept('consent_records', $rows, 'proof of consent, retention.consent_records.years_after_close, plan-WP-08 decision 31');
    }
}
