<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Sample\SampleTally;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\DangerAnswer;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\TimelineRef;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Four papers for the health records of the sample patient PAT and the sample child, the way an upload leaves them, one share with
 * the sample doctor DOC, and a few measured values of PAT, none of them dangerous (plan-WP-18 decision 55). The pages are drawn here and say SAMPLE: no real document is ever
 * kept in git.
 *
 * - A person who has any paper is left alone, so a second seed adds nothing and never undoes what a tester renamed, hid or
 *   deleted. `sample:reset` and a new seed give the first set again. Only a share that has run out is given anew.
 * - A reset empties the vaults of all sample people, also of what a tester added. It runs before BookingSample, because a paper can
 *   name a consult, and before LoginsSample and PeopleSample remove the people. It names no other person, and leaves a file that
 *   another record still names (the voice for the doctor, voice_notes) to the part that removes that record.
 */
final class VaultSample extends SamplePart
{
    /** The one PAT has shared. */
    private const string SHARED = 'Sample blood test report';

    /** who => [title, kind, pages, how many days ago] */
    private const array PAPERS = [
        'PAT' => [
            [self::SHARED, 'report', 2, 20],
            ['Sample paper prescription', 'prescription', 1, 45],
            ['Sample X-ray picture', 'image', 1, 120],
        ],
        'DEP' => [
            ['Sample vaccine card', 'other', 1, 200],
        ],
    ];

    /** The numbers of the shared paper: code => [number, the report's own range]. One stands outside it. */
    private const array ON_THE_PAPER = ['glucose' => ['6.4', '3.9', '6.1'], 'haemoglobin' => ['13.2', '12', '16'], 'creatinine' => ['0.9', '0.6', '1.3']];

    /** What PAT measured at home: how many days ago => code => number. */
    private const array AT_HOME = [
        9 => ['glucose' => '5.9', 'systolic' => '128', 'diastolic' => '82', 'pulse' => '74'],
        5 => ['glucose' => '6.3', 'weight' => '68.5'],
        2 => ['glucose' => '5.6', 'systolic' => '124', 'diastolic' => '80', 'pulse' => '71'],
    ];

    private const int SHARE_DAYS = 30;

    protected function write(SampleTally $tally): void
    {
        $patient = User::query()->where('email', LoginsSample::email('PAT'))->where('is_sample', true)->first()
            ?? throw new RuntimeException('VaultSample needs the sample logins: LoginsSample must run first.');
        $people = [
            'PAT' => DB::table('persons')->where('user_id', $patient->id)->where('is_sample', true)->value('id'),
            'DEP' => DB::table('persons')->where('display_name', LoginsSample::DEPENDANT)->where('is_sample', true)->whereNull('user_id')->value('id'),
        ];
        foreach (self::PAPERS as $who => $papers) {
            $personId = (string) $people[$who];
            if (DB::table('vault_items')->where('person_id', $personId)->exists()) {
                continue;
            }
            foreach ($papers as [$title, $kind, $pages, $days]) {
                $this->upload($tally, $personId, $patient->id, $title, $kind, $pages, $days);
            }
        }
        $this->values($tally, $patient->id, (string) $people['PAT']);
        $this->share($tally, $patient, (string) $people['PAT']);
    }

    /** Written as rows and not by the Action, which is shut until the launch gate. Whoever has any value, also one taken back, is left alone. */
    private function values(SampleTally $tally, string $userId, string $personId): void
    {
        if (DB::table('observations')->where('person_id', $personId)->exists()) {
            return;
        }
        $paper = DB::table('vault_items')->where('person_id', $personId)->where('title', self::SHARED)->where('status', 'active')->first(['id', 'occurred_on']);
        foreach ($paper === null ? [] : self::ON_THE_PAPER as $code => [$number, $low, $high]) {
            $this->measured($tally, $personId, $userId, $code, $number, DhakaTime::dayStart((string) $paper->occurred_on)->addHours(9),
                ['source' => 'report', 'vault_item_id' => $paper->id, 'ref_low' => $low, 'ref_high' => $high]);
        }
        foreach (self::AT_HOME as $days => $numbers) {
            $morning = DhakaTime::dayStart(DhakaTime::toDhaka($this->clock->now())->subDays($days)->toDateString())->addHours(8);
            foreach ($numbers as $code => $number) {
                $this->measured($tally, $personId, $userId, $code, $number, $morning, ['source' => 'wellness']);
            }
        }
    }

    /** @param  array<string, mixed>  $values */
    private function measured(SampleTally $tally, string $personId, string $userId, string $code, string $number, CarbonImmutable $at, array $values): void
    {
        $type = DB::table('observation_types')->where('code', $code)->where('is_active', true)->first(['unit', 'label_en', 'danger_limits'])
            ?? throw new RuntimeException("VaultSample needs the kind of value {$code}: ObservationTypeSeeder must run first.");
        DB::table('observations')->insert($values + [
            'person_id' => $personId, 'code' => $code, 'label' => $type->label_en, 'unit' => $type->unit, 'value_num' => $number, 'observed_at' => $at,
            'entered_by' => $userId, 'danger_check' => ($type->danger_limits === 'none' ? DangerAnswer::NoLimits : DangerAnswer::Checked)->value,
        ]);
        $tally->add('observations', 1);
    }

    private function upload(SampleTally $tally, string $personId, string $userId, string $title, string $kind, int $pages, int $days): void
    {
        $day = DhakaTime::toDhaka($this->clock->now())->subDays($days)->toDateString();
        $files = [];
        foreach (range(1, $pages) as $page) {
            $files[] = app(FileStore::class)->storeGenerated(ObjectPath::vaultPage($personId), self::picture($title, "Page {$page} of {$pages}"), 'image/jpeg',
                ownerPersonId: $personId, createdBy: $userId)->id;
        }
        $tally->add('files', $pages);
        $itemId = $this->ensure($tally, 'vault_items', ['person_id' => $personId, 'title' => $title], [
            'kind' => $kind, 'source' => 'upload', 'file_id' => $files[0], 'occurred_on' => $day, 'uploaded_by' => $userId, 'status' => 'active',
        ]);
        foreach ($files as $index => $fileId) {
            $this->ensure($tally, 'vault_item_pages', ['vault_item_id' => $itemId, 'page_no' => $index + 1], [
                'file_id' => $fileId, 'width_px' => self::PICTURE_WIDTH, 'height_px' => self::PICTURE_HEIGHT,
            ]);
        }
        app(WriteTimelineEntry::class)->handle($personId, 'report', TimelineRef::VaultItem, $itemId, DhakaTime::dayStart($day), $title);
        $tally->add('timeline_entries', 1);
    }

    private function share(SampleTally $tally, User $patient, string $personId): void
    {
        $item = VaultItem::query()->where('person_id', $personId)->where('title', self::SHARED)->where('status', 'active')->first();
        $doctorId = DB::table('doctors')->where('bmdc_number', LoginsSample::DOCTORS['DOC'][0])->where('is_sample', true)->value('id');
        if ($item === null || ! is_string($doctorId)) {
            return;
        }
        $grant = app(GrantAccess::class)->handle($patient, $personId, 'doctor_share', 'doctor', $doctorId, Scope::VaultItem,
            validUntil: $this->clock->now()->addDays(self::SHARE_DAYS), itemType: 'vault_item', itemId: $item->id);
        if ($grant->wasRecentlyCreated) {
            $tally->add('access_grants', 1);
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $people = DB::table('persons')->where('is_sample', true)->pluck('id')->all();
        $items = DB::table('vault_items')->whereIn('person_id', $people)->pluck('id')->all();
        $ofPeople = fn (Builder $q): Builder => $q->whereIn('person_id', $people);

        // Children first: an alert keeps its value, a page its paper and its file. A value that joined an alert lets go of it before.
        $ofPeople(DB::table('observations'))->whereNotNull('folded_into_alert_id')->update(['folded_into_alert_id' => null]);
        $this->delete($tally, 'critical_alerts', fn (Builder $q) => $q->whereIn('observation_id', $ofPeople(DB::table('observations'))->select('id')));
        $this->delete($tally, 'observations', $ofPeople);
        $this->delete($tally, 'timeline_entries', $ofPeople);
        $this->delete($tally, 'vault_item_pages', fn (Builder $q) => $q->whereIn('vault_item_id', $items)
            ->orWhereIn('upload_session_id', $ofPeople(DB::table('upload_sessions'))->select('id')));
        $this->delete($tally, 'upload_sessions', $ofPeople);
        $this->delete($tally, 'access_grants', fn (Builder $q) => $ofPeople($q)->where('source', 'doctor_share'));
        $this->delete($tally, 'privacy_rules', fn (Builder $q) => $ofPeople($q)->whereIn('item_type', ['vault_item', 'observation']));
        $this->delete($tally, 'vault_items', $ofPeople);

        $files = StoredFile::query()->whereIn('owner_person_id', $people)->where('bucket', Bucket::Vault->value)->orderBy('id')->get();
        $named = app(FilesPointedAt::class)->among(array_values($files->map(fn (StoredFile $file): string => $file->id)->all()));
        $files = $files->whereNotIn('id', $named);
        // The object before its row, so that nothing stays in the storage without a name.
        foreach ($files as $file) {
            app(FileStore::class)->delete($file, 'sample data removed');
        }
        $this->delete($tally, 'files', fn (Builder $q) => $q->whereIn('id', $files->pluck('id')->all()));
    }
}
