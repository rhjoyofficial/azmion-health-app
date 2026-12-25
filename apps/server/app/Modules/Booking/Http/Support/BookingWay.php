<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Admin\Actions\CheckCoverage;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/** The way from the first page to a time (plan-WP-12, route table): its addresses, and what the pages say about the area of the person. */
final class BookingWay
{
    public function __construct(
        private readonly PublicDoctorDirectory $doctors,
        private readonly CheckCoverage $coverage,
        private readonly PersonAccess $people,
        private readonly SettingsService $settings,
    ) {}

    /** The first page: area, terms, danger questions. */
    public static function start(string $personId, ?string $doctorId = null): string
    {
        return "/app/people/{$personId}/book".($doctorId === null ? '' : "?doctor={$doctorId}");
    }

    public static function doctors(string $personId): string
    {
        return "/app/people/{$personId}/book/doctors";
    }

    public static function times(string $personId, string $doctorId): string
    {
        return self::doctors($personId)."/{$doctorId}";
    }

    /** Where a clear answer leads: the times of the doctor who was picked on the website, else the list. */
    public function next(string $personId, ?string $doctorId): string
    {
        return $doctorId === null ? self::doctors($personId) : self::times($personId, $doctorId);
    }

    /** The doctor somebody named, when a guest may see them now; null for a hidden one, an unknown one and for what is no id. */
    public function doctorId(mixed $named): ?string
    {
        return is_string($named) && $named !== '' ? $this->doctors->find(strtolower($named), App::getLocale())?->card->id : null;
    }

    /** @return 'covered'|'not_covered'|'area_unknown' */
    public function area(string $personId): string
    {
        $upazilaId = DB::table('persons')->where('id', $personId)->value('upazila_id');

        return match (true) {
            ! is_string($upazilaId) => 'area_unknown',
            $this->coverage->covers($upazilaId) => 'covered',
            default => 'not_covered',
        };
    }

    /** What an area we do not serve is told (PA-20), in the language of the page. */
    public function outsideText(): string
    {
        $texts = $this->settings->json('coverage.outside_text');
        $text = $texts[App::getLocale()] ?? $texts['bn'] ?? '';

        return is_string($text) ? $text : '';
    }

    /** Where the area is put right. A caregiver needs the right to open the profile and the right to change it. */
    public function profileUrl(User $viewer, string $personId, PersonBasis $basis): ?string
    {
        $holds = fn (Scope $scope): bool => $this->people->basis($viewer, $personId, $scope) === PersonBasis::Caregiver;

        return match ($basis) {
            PersonBasis::Own => '/app/account',
            PersonBasis::FamilyManager => "/app/people/{$personId}",
            PersonBasis::Caregiver => $holds(Scope::Profile) && $holds(Scope::ActFor) ? "/app/people/{$personId}" : null,
            PersonBasis::Shared => null,
        };
    }
}
