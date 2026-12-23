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
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AD-12, the list: doctors who are or were at work. Seven keys open it, so a row holds public facts and the state of the
 * work; what waits at the reviewers is told only to a reader with a key of the reviewers (R9).
 */
final class DoctorsList
{
    private const array STATUSES = [DoctorStatus::Approved->value, DoctorStatus::Suspended->value, DoctorStatus::Left->value];

    private const array TASK_KEYS = [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE, PermissionKeys::DOCTORS_SUSPEND];

    public function __construct(
        private readonly RequiredDocuments $documents,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return Paginated<covariant array<string, mixed>> by name */
    public function page(Request $request, User $reader): Paginated
    {
        $page = ListQuery::from($request)->filters([
            'status' => fn (Builder $query, string $status) => $query->where('status', in_array($status, self::STATUSES, true)
                ? $status : throw InvalidListQuery::filter('status', 'This is not a status of this list.')),
            'speciality' => fn (Builder $query, string $id) => $query->whereExists(fn ($link) => $link->selectRaw('1')->from('doctor_specialities as l')
                ->whereColumn('l.doctor_id', 'doctors.id')
                ->where('l.speciality_id', Str::isUuid($id) ? $id : throw InvalidListQuery::filter('speciality', 'This is not an id.'))),
            'bookable' => fn (Builder $query, string $yes) => $query->where('is_bookable', ApplicationQueue::yes('bookable', $yes)),
            'expiring' => fn (Builder $query, string $yes) => $this->expiring($query, ApplicationQueue::yes('expiring', $yes)),
        ])->defaultSort('full_name')->pages(Doctor::query()->whereNull('erased_at')->whereIn('status', self::STATUSES));

        $ids = array_map(fn (Doctor $row): string => $row->id, $page->data);
        $specialities = ReviewWords::specialities($ids);
        $seesTasks = DoctorRows::staffHolds($reader, ...self::TASK_KEYS);
        $waiting = $seesTasks ? DB::table('doctor_credentials')->whereIn('doctor_id', $ids)->where('status', CredentialStatus::Pending->value)->pluck('doctor_id')->all() : [];
        $lacking = $seesTasks ? $this->documents->tasks()->whereIn('d.id', $ids)->pluck('doctor_id')->all() : [];

        return $page->through(fn (Doctor $row): array => [
            'name' => $row->full_name,
            'title' => $row->title,
            'bmdcNumber' => $row->bmdc_number,
            'specialities' => array_column($specialities[$row->id] ?? [], 'name'),
            'status' => $row->status,
            'isHidden' => $row->is_hidden,
            'isBookable' => $row->is_bookable,
            'credentialsValidUntil' => ReviewWords::day($row->credentials_valid_until),
            'hasRenewalWaiting' => $seesTasks ? in_array($row->id, $waiting, true) : null,
            'isDocumentMissing' => $seesTasks ? in_array($row->id, $lacking, true) : null,
            'isSample' => $row->is_sample,
            'showUrl' => PublicUrl::to("/admin/doctors/{$row->id}"),
        ]);
    }

    /** @return array<string, string|bool|null> */
    public static function filters(Request $request): array
    {
        $given = $request->query('filter');
        $value = fn (string $name): ?string => is_array($given) && is_string($given[$name] ?? null) && $given[$name] !== '' ? $given[$name] : null;
        $yes = fn (string $name): ?bool => $value($name) === null ? null : $value($name) === '1';

        return ['status' => $value('status'), 'speciality' => $value('speciality'), 'bookable' => $yes('bookable'), 'expiring' => $yes('expiring')];
    }

    /**
     * A registration that ends within the days of the warning, or a doctor at work with none in force.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function expiring(Builder $query, bool $soon): void
    {
        $until = CarbonImmutable::parse(DhakaTime::date($this->clock->now()), 'UTC')->addDays($this->settings->int('doctors.credential_warn_days'))->format('Y-m-d');
        if ($soon) {
            $query->where('status', '<>', DoctorStatus::Left->value)
                ->where(fn (Builder $end) => $end->whereNull('credentials_valid_until')->orWhere('credentials_valid_until', '<=', $until));
        } else {
            $query->where('credentials_valid_until', '>', $until);
        }
    }
}
