<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\NumberClash;
use App\Modules\Doctors\Support\OwnRecords;
use App\Modules\Doctors\Support\RequiredDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AD-10: the four lists of a reviewer (plan-WP-11 decisions 16, 17, 20 and 47). A draft was never sent, so no list, count or
 * filter knows it (R9, H2). Each list is one page of rows and a fixed number of questions, however long it is.
 */
final class ApplicationQueue
{
    public const string APPLICATIONS = 'applications';

    public const string RENEWALS = 'renewals';

    public const string PROFILE_CHANGES = 'profile_changes';

    public const string DOCUMENTS_MISSING = 'documents_missing';

    /** @var list<string> in the order of the page */
    public const array TABS = [self::APPLICATIONS, self::RENEWALS, self::PROFILE_CHANGES, self::DOCUMENTS_MISSING];

    /** What waits for a reviewer: the list while no status is chosen. */
    private const array WAITING = [DoctorStatus::Applied->value, DoctorStatus::UnderReview->value];

    /** Who works here: a renewal and a profile change of anybody else is no task. */
    private const array AT_WORK = [DoctorStatus::Approved->value, DoctorStatus::Suspended->value];

    public function __construct(
        private readonly OwnRecords $own,
        private readonly RequiredDocuments $documents,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return Builder<Doctor> who wait for an answer to their application */
    public static function waiting(): Builder
    {
        return Doctor::query()->whereNull('erased_at')->whereIn('status', self::WAITING);
    }

    /** @return list<array{key: string, count: int, url: string}> */
    public function tabs(): array
    {
        $counts = [
            self::APPLICATIONS => self::waiting()->count(),
            self::RENEWALS => $this->waitingCredentials()->count(),
            self::PROFILE_CHANGES => $this->changed()->count(),
            self::DOCUMENTS_MISSING => $this->lacking()->count(),
        ];

        return array_map(fn (string $tab): array => [
            'key' => $tab, 'count' => $counts[$tab], 'url' => PublicUrl::to('/admin/doctor-applications'.($tab === self::APPLICATIONS ? '' : "?tab={$tab}")),
        ], self::TABS);
    }

    /** @return Paginated<covariant array<string, mixed>> oldest first */
    public function applications(Request $request, User $reader): Paginated
    {
        $list = ListQuery::from($request)->filters([
            'status' => fn (Builder $query, string $status) => $query->where('status', self::sentStatus($status)),
            'speciality' => fn (Builder $query, string $id) => $query->whereExists(fn ($link) => $link->selectRaw('1')->from('doctor_specialities as l')
                ->whereColumn('l.doctor_id', 'doctors.id')->where('l.speciality_id', self::id('speciality', $id))),
            'waitingSince' => fn (Builder $query, string $day) => $query->where('submitted_at', '<', DhakaTime::dayEnd(self::day('waitingSince', $day))->format('Y-m-d H:i:sP')),
            'numberClash' => fn (Builder $query, string $yes) => self::yes('numberClash', $yes)
                ? $query->whereExists(fn ($q) => NumberClash::exists($q))->whereNotIn('doctors.id', $this->own->query($reader))
                : $query->where(fn (Builder $none) => $none->whereNotExists(fn ($q) => NumberClash::exists($q))->orWhereIn('doctors.id', $this->own->query($reader))),
        ])->sorts('submitted_at')->defaultSort('submitted_at');

        $query = $this->sent();
        if (self::filterOf($request, 'status') === null) {
            $query->whereIn('status', self::WAITING);
        }
        $page = $list->pages($query);

        $ids = array_map(fn (Doctor $row): string => $row->id, $page->data);
        $own = $this->own->among($reader, $ids);
        $clash = array_diff(NumberClash::among($ids), $own);
        $specialities = ReviewWords::specialities($ids);
        $reviewers = self::reviewers(array_values(array_diff($ids, $own)));

        return $page->through(fn (Doctor $row): array => [
            'name' => $row->full_name,
            'status' => $row->status,
            'specialities' => array_column($specialities[$row->id] ?? [], 'name'),
            'submittedAt' => ReviewWords::time($row->submitted_at),
            'reviewerName' => $reviewers[$row->id] ?? null,
            'hasNumberClash' => in_array($row->id, $clash, true),
            'showUrl' => PublicUrl::to("/admin/doctor-applications/{$row->id}"),
        ]);
    }

    /** @return Paginated<covariant array<string, mixed>> oldest first */
    public function renewals(Request $request): Paginated
    {
        $page = ListQuery::from($request)->defaultSort('created_at')->pages($this->waitingCredentials()->with(['doctor', 'documentType']));
        // The end of the document that is in force now: of the same doctor and the same kind.
        $now = [];
        foreach (DoctorCredential::query()->where('status', CredentialStatus::Verified->value)->whereNotNull('expires_on')
            ->whereIn('doctor_id', array_map(fn (DoctorCredential $row): string => $row->doctor_id, $page->data))->orderBy('expires_on')->get() as $row) {
            $now[$row->doctor_id.$row->type] = ReviewWords::day($row->expires_on);
        }
        $today = CarbonImmutable::parse(DhakaTime::date($this->clock->now()), 'UTC');
        $horizon = $this->settings->int('slots.generate_ahead_days');

        return $page->through(function (DoctorCredential $row) use ($now, $today, $horizon): array {
            $end = $now[$row->doctor_id.$row->type] ?? null;

            return [
                'doctorName' => $row->doctor->full_name,
                'typeName' => $row->documentType === null ? ['bn' => $row->type, 'en' => $row->type] : ReviewWords::name($row->documentType),
                'uploadedAt' => ReviewWords::time($row->created_at),
                'currentExpiresOn' => $end,
                // End date minus horizon minus today (decision 17); a registration that is gone has begun long ago.
                'daysUntilTimesLost' => $row->type !== DoctorDocumentType::BMDC_REGISTRATION ? null
                    : ($end === null ? 0 : (int) round((CarbonImmutable::parse($end, 'UTC')->getTimestamp() - $today->getTimestamp()) / 86400) - $horizon),
                'showUrl' => PublicUrl::to("/admin/doctors/{$row->doctor_id}?tab=credentials"),
            ];
        });
    }

    /** @return Paginated<covariant array<string, mixed>> oldest first */
    public function profileChanges(Request $request): Paginated
    {
        return ListQuery::from($request)->defaultSort('pending_submitted_at')->pages($this->changed())->through(fn (Doctor $row): array => [
            'doctorName' => $row->full_name,
            'changes' => array_values(array_filter([
                (string) $row->pending_bio_bn !== (string) $row->bio_bn || (string) $row->pending_bio_en !== (string) $row->bio_en ? 'bio' : null,
                $row->pending_photo_file_id !== null ? 'photo' : null,
            ])),
            'submittedAt' => ReviewWords::time($row->pending_submitted_at),
            'showUrl' => PublicUrl::to("/admin/doctors/{$row->id}?tab=profile"),
        ]);
    }

    /** @return Paginated<covariant array<string, mixed>> by name */
    public function documentsMissing(Request $request): Paginated
    {
        $page = ListQuery::from($request)->defaultSort('full_name')->pages($this->lacking());
        $names = DoctorDocumentType::query()->orderBy('sort')->orderBy('code')->get()->toBase()->keyBy('code');
        $missing = [];
        foreach ($this->documents->tasks()->whereIn('d.id', array_map(fn (Doctor $row): string => $row->id, $page->data))->get() as $task) {
            $missing[(string) $task->doctor_id][] = (string) $task->type;
        }

        return $page->through(fn (Doctor $row): array => [
            'doctorName' => $row->full_name,
            'missing' => array_values($names->only($missing[$row->id] ?? [])->map(fn (DoctorDocumentType $type): array => ReviewWords::name($type))->all()),
            'showUrl' => PublicUrl::to("/admin/doctors/{$row->id}?tab=credentials"),
        ]);
    }

    /** @return array<string, string|bool|null> the filters as they stand in the address, for the page */
    public static function filters(Request $request): array
    {
        $clash = self::filterOf($request, 'numberClash');

        return [
            'status' => self::filterOf($request, 'status'),
            'speciality' => self::filterOf($request, 'speciality'),
            'waitingSince' => self::filterOf($request, 'waitingSince'),
            'numberClash' => $clash === null ? null : $clash === '1',
        ];
    }

    /**
     * Who pressed "start review", for the applications that are under review now.
     *
     * @param  list<string>  $doctorIds
     * @return array<string, string>
     */
    public static function reviewers(array $doctorIds): array
    {
        /** @var array<string, string|null> $by */
        $by = DB::table('doctor_status_history as h')->join('doctors as d', 'd.id', '=', 'h.doctor_id')->whereIn('h.doctor_id', $doctorIds)
            ->where('d.status', DoctorStatus::UnderReview->value)->where('h.to_status', DoctorStatus::UnderReview->value)
            ->orderBy('h.changed_at')->orderBy('h.id')->pluck('h.changed_by', 'h.doctor_id')->all();
        $people = ReviewWords::people($by);

        return array_filter(array_map(fn (?string $id): ?string => $people[$id] ?? null, $by));
    }

    /** @return Builder<Doctor> every application a reviewer may know of */
    private function sent(): Builder
    {
        return Doctor::query()->whereNull('erased_at')->where('status', '<>', DoctorStatus::Draft->value);
    }

    /** @return Builder<DoctorCredential> */
    private function waitingCredentials(): Builder
    {
        return DoctorCredential::query()->where('status', CredentialStatus::Pending->value)
            ->whereHas('doctor', fn (Builder $doctor) => $doctor->whereNull('erased_at')->whereIn('status', self::AT_WORK));
    }

    /** @return Builder<Doctor> */
    private function changed(): Builder
    {
        return Doctor::query()->whereNull('erased_at')->whereIn('status', self::AT_WORK)->whereNotNull('pending_submitted_at');
    }

    /** @return Builder<Doctor> */
    private function lacking(): Builder
    {
        return Doctor::query()->whereIn('id', DB::query()->fromSub($this->documents->tasks(), 'tasks')->select('doctor_id'));
    }

    private static function filterOf(Request $request, string $name): ?string
    {
        $filter = $request->query('filter');
        $value = is_array($filter) ? ($filter[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function sentStatus(string $status): string
    {
        // A draft is answered like a word that is no status: the page does not say that drafts exist.
        return in_array($status, DoctorStatus::values(), true) && $status !== DoctorStatus::Draft->value
            ? $status
            : throw InvalidListQuery::filter('status', 'This is not a status of an application.');
    }

    private static function id(string $name, string $value): string
    {
        return Str::isUuid($value) ? $value : throw InvalidListQuery::filter($name, 'This is not an id.');
    }

    private static function day(string $name, string $value): string
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1])
            ? $value
            : throw InvalidListQuery::filter($name, 'Send a day as YYYY-MM-DD.');
    }

    public static function yes(string $name, string $value): bool
    {
        return match ($value) {
            '1' => true,
            '0' => false,
            default => throw InvalidListQuery::filter($name, 'Send 1 or 0.'),
        };
    }
}
