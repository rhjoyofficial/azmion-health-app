<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The notices of a call (plan-WP-16, "Notices"). No name, no speciality, nothing about an illness: they stand on a locked screen. They
 * go to everybody on the patient's side who may come into the call and from whom the consult is not hidden; the SMS of a ring goes to one
 * of them, the same one who gets the SMS of the booking.
 */
final class CallNotices
{
    public const string RINGING = 'call.ringing';

    public const string DOCTOR_GONE = 'call.doctor_gone';

    public const string RECORDING_READY = 'recording.ready';

    public const string OFFICE_WAITS = 'staff.consult_waits';

    public const string OFFICE_NOT_RECORDED = 'staff.call_not_recorded';

    /** A ring is news for two minutes; then the doctor has rung again or gone on. */
    private const int RING_MINUTES = 2;

    public function __construct(
        private readonly Notifier $notifier,
        private readonly PersonSide $side,
        private readonly PrivacyFilter $hidden,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly CallBooking $booking,
    ) {}

    /** In the app at once; the SMS after `calls.sms_fallback_seconds`, and only while the doctor still waits (RingStillRings). */
    public function ringing(Consult $consult, CallRing $ring): void
    {
        $now = $this->clock->now();
        $this->tellSide($consult, self::RINGING, [], $ring->id, new MessageAbout('ring', $ring->id),
            $now->addMinutes(self::RING_MINUTES), $now->addSeconds($this->settings->int('calls.sms_fallback_seconds')));
    }

    /** "The connection to the doctor broke. We hold your time until ..." In the app alone: the page says it too. */
    public function doctorGone(Consult $consult, string $dropId, CarbonImmutable $until): void
    {
        $this->tellSide($consult, self::DOCTOR_GONE, ['time' => DateFormat::time($until)], $dropId, new MessageAbout('call_drop', $dropId), $until);
    }

    /** "Your recording is ready": to whoever may watch it, once, also when a late piece changes its word again. In the app alone. */
    public function recordingReady(Consult $consult, CarbonImmutable $until): void
    {
        foreach ($this->sideOf($consult, Scope::Recordings) as $one) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($one, self::RECORDING_READY, ['date' => DateFormat::date($until)], new NotificationLink('recording', $consult->id),
                $consult->person_id, once: implode(':', [self::RECORDING_READY, $consult->id, $one->id]), validUntil: $until));
        }
    }

    /** To those who may answer for a consult that ended without an answer. In the app alone. */
    public function office(Consult $consult): void
    {
        $this->tellOffice($consult, self::OFFICE_WAITS, 'waits');
    }

    /** A call goes on without a recording, or a recording has a hole (decision 26): never silence. Once for each consult. */
    public function officeNotRecorded(Consult $consult): void
    {
        $this->tellOffice($consult, self::OFFICE_NOT_RECORDED, 'not_recorded');
    }

    private function tellOffice(Consult $consult, string $key, string $state): void
    {
        $staff = User::query()->where('account_kind', 'staff')->where('status', 'active')
            ->whereIn('id', DB::table('user_roles as ur')->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereNull('ur.revoked_at')->where('p.key', BookingPermissions::NO_SHOW_OVERRIDE)->select('ur.user_id'))->orderBy('id')->get();
        foreach ($staff as $one) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($one, $key, link: new NotificationLink('consult', $consult->id),
                once: implode(':', [$key, $consult->id, $state, $one->id])));
        }
    }

    /** @return Collection<int, User> everybody on the patient's side with this right, but nobody from whom the consult is hidden */
    private function sideOf(Consult $consult, Scope $scope): Collection
    {
        return User::query()->whereIn('id', $this->side->userIds($consult->person_id, $scope))->orderBy('id')->get()
            ->reject(fn (User $one): bool => $this->hidden->hides($one, $consult->person_id, HiddenItemType::Consult->value, $consult->id));
    }

    /** @param  array<string, string>  $values */
    private function tellSide(Consult $consult, string $key, array $values, string $state, MessageAbout $about, CarbonImmutable $validUntil, ?CarbonImmutable $notBefore = null): void
    {
        $users = $this->sideOf($consult, Scope::Consults);
        $texted = BookingNotices::whoIsTexted(DB::table('persons')->where('id', $consult->person_id)->value('user_id'), $this->booking->facts($consult->booking_id)->bookedBy, array_values($users->map(fn (User $one): string => $one->id)->all()));
        foreach ($users as $one) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($one, $key, $values, new NotificationLink('consult', $consult->id), $consult->person_id,
                once: implode(':', [$key, $consult->id, $state, $one->id]), validUntil: $validUntil, notBefore: $notBefore, about: $about, withSms: $one->id === $texted));
        }
    }
}
