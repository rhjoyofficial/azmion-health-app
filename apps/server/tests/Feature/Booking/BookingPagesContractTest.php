<?php

declare(strict_types=1);

use App\Modules\Accounts\Enums\PhoneOf;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Support\Actions\EmergencyHelp;
use Tests\Support\BookingPagesContract;

/*
 * plan-WP-12, step 1: `types/booking-pages.d.ts` is the props contract of the pages of WP-12a and the field list of its API. A
 * fresh reviewer reads that file for privacy, and this test holds it to what was reviewed: the table repeats every field WITH
 * its type on purpose, so a new field or a null that was not there needs a change here as well.
 */

/** The 11 pages of WP-12a and the three of WP-19b. The pages of the instant queue come with 12b. */
const WP12A_PAGES = [
    'patient/booking/start' => 'BookingStartPage',
    'patient/booking/emergency' => 'BookingEmergencyPage',
    'patient/booking/doctors' => 'BookingDoctorsPage',
    'patient/booking/times' => 'BookingTimesPage',
    'patient/booking/steps' => 'BookingStepsPage',
    'patient/booking/list' => 'BookingListViewPage',
    'patient/booking/show' => 'BookingShowPage',
    'patient/booking/new-doctor' => 'NewDoctorPage',
    'patient/referrals/index' => 'ReferralListPage',
    'patient/referrals/show' => 'ReferralPage',
    'console/bookings/index' => 'ConsoleBookingsPage',
    'console/bookings/show' => 'ConsoleBookingPage',
    'console/bookings/cannot-come' => 'CannotComePage',
    'admin/bookings/index' => 'OfficeBookingsPage',
    'admin/bookings/show' => 'OfficeBookingPage',
    'admin/bookings/cannot-come' => 'CannotComePage',
];

/** Every object type of the file: field (`?` = may be absent) => type. */
const WP12A_FIELDS = [
    'BookingListLinks' => ['next' => 'string | null'],
    'BookingListPage' => ['data' => 'T[]', 'meta' => 'CursorMeta', 'links' => 'BookingListLinks'],
    'HelpLine' => ['id' => 'string', 'nameBn' => 'string', 'nameEn' => 'string', 'number' => 'string', 'available' => 'string | null'],
    'HelpHospital' => [
        'id' => 'string',
        'nameBn' => 'string',
        'nameEn' => 'string',
        'kind' => 'string',
        'phone' => 'string | null',
        'address' => 'string | null',
        'hasEmergency' => 'boolean',
        'lat' => 'string | null',
        'lng' => 'string | null',
    ],
    'HelpNow' => ['number' => 'string', 'helplines' => 'HelpLine[]', 'hospitals' => 'HelpHospital[]'],
    'DangerSignRow' => ['id' => 'string', 'labelBn' => 'string', 'labelEn' => 'string'],
    'DangerList' => ['version' => 'string', 'signs' => 'DangerSignRow[]'],
    'FreeTime' => ['id' => 'string', 'startsAt' => 'string', 'endsAt' => 'string', 'modes' => 'BookingMode[]'],
    'FreeDay' => ['day' => 'string', 'free' => 'number'],
    'BookedDoctor' => [
        'name' => 'string | null',
        'title' => 'string | null',
        'photoSmallUrl' => 'string | null',
        'bmdcNumber' => 'string | null',
        'speciality' => 'string | null',
    ],
    'BookingFacts' => [
        'number' => 'string',
        'doctor' => 'BookedDoctor',
        'startsAt' => 'string | null',
        'endsAt' => 'string | null',
        'mode' => 'BookingMode',
        'label' => 'BookingLabel',
        'status' => 'BookingStatus',
        'feeTaka' => 'number',
        // Only on a booking that a health worker made with the patient (plan-WP-24 decision 24).
        'helpedBy?' => 'string',
    ],
    'RefundLine' => ['state' => 'RefundState', 'taka' => 'number | null', 'walletTaka' => 'number', 'nettedTaka' => 'number', 'reason' => 'RefundReason | null', 'decidedAt' => 'string'],
    'CancelRules' => ['fullRefundHours' => 'number', 'lateRefundBp' => 'number', 'lastHours' => 'number', 'maxMoves' => 'number', 'line' => 'LineRules | null'],
    'LineRules' => ['beforeDoctorBp' => 'number', 'afterDoctorBp' => 'number', 'noDoctorBp' => 'number'],
    'IntakeOption' => ['id' => 'string', 'labelBn' => 'string', 'labelEn' => 'string'],
    'IntakeQuestion' => [
        'id' => 'string',
        'type' => 'QuestionType',
        'labelBn' => 'string',
        'labelEn' => 'string',
        'required' => 'boolean',
        'options' => 'IntakeOption[]',
    ],
    'IntakeAnswer' => ['question' => 'string', 'answer' => 'string'],
    'EarlierWords' => ['answers' => 'IntakeAnswer[]', 'writtenAt' => 'string'],
    'IntakeStep' => [
        'questions' => 'IntakeQuestion[]',
        'answers' => 'IntakeAnswer[]',
        'version' => 'string | null',
        'saveUrl' => 'string | null',
        'earlier' => 'EarlierWords | null',
    ],
    'VoiceNote' => ['url' => 'string | null', 'check?' => "'waiting' | 'refused' | 'unchecked'", 'seconds' => 'number', 'recordedAt' => 'string'],
    'VoiceStep' => [
        'note' => 'VoiceNote | null',
        'maxSeconds' => 'number',
        'maxMb' => 'number',
        'uploadUrl' => 'string | null',
        'removeUrl' => 'string | null',
        'earlierGone' => 'boolean',
    ],
    'ConsentText' => ['version' => 'number', 'locale' => 'string', 'title' => 'string', 'body' => 'string'],
    'ConsentStep' => ['state' => 'ConsentState', 'text' => 'ConsentText | null', 'giveUrl' => 'string | null'],
    'PayStep' => ['kind' => 'PayKind', 'url' => 'string | null'],
    'MoveOffer' => [
        'url' => 'string | null',
        'movesLeft' => 'number | null',
        'until' => 'string | null',
        'day' => 'string',
        'days' => 'FreeDay[]',
        'times' => 'FreeTime[]',
    ],
    'CancelOffer' => ['url' => 'string', 'shareBp' => 'number | null', 'shareTaka' => 'number | null', 'dueTaka' => 'number', 'asksRefundTo' => 'boolean', 'paidBy' => 'ActedBy | null'],
    'ActedBy' => ['who' => 'ActedByWhom', 'name' => 'string | null'],
    'OtherReaders' => ['names' => 'string[]', 'personName' => 'string | null'],
    'EarlierTime' => ['from' => 'string', 'to' => 'string', 'movedAt' => 'string', 'doctorCouldNotCome' => 'boolean'],
    'BookingStartPage' => [
        'barName' => 'string | null',
        'bookingOpen' => 'boolean',
        'coverage' => 'Coverage',
        'outsideText' => 'string | null',
        'profileUrl' => 'string | null',
        'consentUrl' => 'string | null',
        'consentWaits' => 'string | null',
        'dangerList' => 'DangerList | null',
        'clearUntil' => 'string | null',
        'checkUrl' => 'string',
        'nextUrl' => 'string | null',
        'doctorId' => 'string | null',
        'to' => "'instant' | null",
        'emergencyUrl' => 'string',
        'help' => 'HelpNow',
    ],
    'HelpPlace' => ['id' => 'string', 'nameBn' => 'string', 'nameEn' => 'string'],
    'BookingEmergencyPage' => [
        'barName' => 'string | null',
        'help' => 'HelpNow',
        'place' => 'HelpPlace | null',
        'doctorNowUrl' => 'string | null',
        'areasUrl' => 'string',
        'leftUrl' => 'string | null',
        'homeUrl' => 'string',
    ],
    'BookableDoctor' => ['doctor' => 'DoctorCardData', 'timesUrl' => 'string'],
    'SpecialityChoice' => ['slug' => 'string', 'name' => 'string'],
    'BookingDoctorsPage' => [
        'barName' => 'string | null',
        'doctors' => 'BookingListPage<BookableDoctor>',
        'specialities' => 'SpecialityChoice[]',
        'bookingOpen' => 'boolean',
        'referral' => 'FieldReferral | null',
        'checkUrl' => 'string | null',
        'emergencyUrl' => 'string',
    ],
    'ConsultPrices' => ['video' => 'number | null', 'audio' => 'number | null'],
    'PricedTime' => ['id' => 'string', 'startsAt' => 'string', 'endsAt' => 'string', 'modes' => 'BookingMode[]', 'prices' => 'ConsultPrices'],
    'BookingTimesPage' => [
        'barName' => 'string | null',
        'doctor' => 'DoctorCardData',
        'day' => 'string',
        'days' => 'FreeDay[]',
        'times' => 'PricedTime[]',
        'holdMinutes' => 'number',
        'ownDoctor' => 'string | null', 'referral' => 'ReferralNote | null', 'bookUrl' => 'string | null',
        'dangerCheckId' => 'string | null',
        'bookingsUrl' => 'string',
        'startUrl' => 'string',
        'doctorsUrl' => 'string',
        'emergencyUrl' => 'string',
    ],
    'BookingStepsPage' => [
        'barName' => 'string | null',
        'booking' => 'BookingFacts',
        'payBy' => 'string',
        'checkedUntil' => 'string | null',
        'serverNow' => 'string',
        'readers' => 'OtherReaders | null',
        'intake' => 'IntakeStep | null',
        'voice' => 'VoiceStep | null',
        'formClosed' => 'string | null',
        'rules' => 'CancelRules',
        'consent' => 'ConsentStep',
        'pay' => 'PayStep',
        'cancel' => 'CancelOffer',
        'timesUrl' => 'string',
        'emergencyUrl' => 'string',
    ],
    'BookingRowOwn' => ['payBy' => 'string | null', 'checkedUntil' => 'string | null'],
    'BookingRow' => ['booking' => 'BookingFacts', 'doctorCannotCome' => 'boolean', 'callNotHeld' => 'boolean', 'url' => 'string', 'own?' => 'BookingRowOwn'],
    'BookingListViewPage' => ['barName' => 'string | null', 'tab' => 'BookingTab', 'bookings' => 'BookingListPage<BookingRow>', 'bookUrl' => 'string | null', 'referrals' => 'ReferralCount | null'],
    'BookingOwnPart' => [
        'version' => 'string',
        'bookedBy' => 'ActedBy',
        'movedBy' => 'ActedBy | null',
        'cancelledBy' => 'ActedBy | null',
        'checkedUntil' => 'string | null',
        'refund' => 'RefundLine | null',
        'move' => 'MoveOffer | null',
        'cancel' => 'CancelOffer | null',
        'waitUrl' => 'string | null',
        'doctorActed' => 'DoctorActed | null',
        'rules' => 'CancelRules',
        'readers' => 'OtherReaders | null',
        'intake' => 'IntakeStep | null',
        'voice' => 'VoiceStep | null',
        'formClosed' => 'string | null',
        'consent' => 'ConsentStep | null',
        'bookAgainUrl' => 'string | null',
        'callUrl' => 'string | null',
        'callClosed' => 'string | null',
        'recordingUrl' => 'string | null',
        'reviewUrl' => 'string | null',
    ],
    'DoctorActed' => [
        'kind' => 'DoctorActedKind',
        'url' => 'string | null',
    ],
    'PassOffer' => [
        'id' => 'string',
        'until' => 'string',
        'serverNow' => 'string',
        'differenceTaka' => 'number',
        'walletTaka' => 'number',
        'leftTaka' => 'number',
        'dueAllowed' => 'boolean',
        'checkedUntil' => 'string | null',
        'acceptUrl' => 'string | null',
        'declineUrl' => 'string',
    ],
    'NewDoctorConsent' => [
        'version' => 'number',
        'locale' => 'string',
        'title' => 'string',
        'body' => 'string',
        'giveUrl' => 'string | null',
    ],
    'NewDoctorPage' => [
        'barName' => 'string | null',
        'kind' => 'DoctorActedKind',
        'version' => 'string',
        'booking' => 'BookingFacts',
        'firstDoctor' => 'DoctorOnList | null',
        'oldStart' => 'string',
        'newDoctor' => 'DoctorOnList | null',
        'oldTaka' => 'number | null',
        'newTaka' => 'number | null',
        'offer' => 'PassOffer | null',
        'consent' => 'NewDoctorConsent | null',
        'agreeUrl' => 'string | null',
        'cancel' => 'CancelOffer | null',
        'bookingUrl' => 'string',
    ],
    'CallNotHeld' => ['title' => 'string', 'body' => 'string | null', 'emergencyUrl' => 'string | null'],
    'BookingShowPage' => [
        'barName' => 'string | null',
        'booking' => 'BookingFacts',
        'doctorCannotCome' => 'boolean',
        'callNotHeld' => 'CallNotHeld | null',
        'earlier' => 'EarlierTime[]',
        'listUrl' => 'string',
        'own?' => 'BookingOwnPart',
    ],
    'ConsoleBookingRow' => [
        'patientName' => 'string | null',
        'patientAge' => 'number | null',
        'patientSex' => 'string | null',
        'startsAt' => 'string',
        'endsAt' => 'string',
        'mode' => 'BookingMode',
        'label' => 'BookingLabel',
        'status' => 'BookingStatus',
        'hasForm' => 'boolean',
        'hasVoice' => 'boolean',
        'waitsForYes' => 'boolean',
        'asksAloud' => 'boolean',
        'url' => 'string | null',
        'cannotComeUrl' => 'string | null',
    ],
    'ConsoleBookingsPage' => ['day' => 'string', 'isApproved' => 'boolean', 'officePhone' => 'string | null', 'bookings' => 'BookingListPage<ConsoleBookingRow>'],
    'VisitAiSource' => ['type' => "'form_field' | 'voice_note'", 'question' => 'string | null'],
    'VisitAiLine' => ['section' => 'string', 'text' => 'string', 'sure' => "'high' | 'medium' | 'low'", 'sources' => 'VisitAiSource[]'],
    'VisitAi' => [
        'state' => "'ready' | 'making' | 'later' | 'off' | 'unavailable' | 'nothing'",
        'changed' => 'boolean',
        'practice' => 'boolean',
        'lines' => 'VisitAiLine[]',
        'voice' => 'VisitAiLine[]',
        'minutesBefore' => 'number | null',
    ],
    'ConsoleBookingPage' => [
        'booking' => 'ConsoleBookingRow',
        'questions' => 'IntakeQuestion[]',
        'answers' => 'IntakeAnswer[]',
        'voice' => 'VoiceNote | null',
        'ai' => 'VisitAi | null',
        'referral' => 'ReferralReason | null',
        'patientCanWrite' => 'boolean',
        'listUrl' => 'string',
        'callUrl' => 'string | null',
        'recordingUrl' => 'string | null',
        'note' => '{ isSent: boolean; url: string } | null',
        'helpedBy?' => 'string',
    ],
    'DoctorOnList' => [
        'name' => 'string | null',
        'title' => 'string | null',
        'photoSmallUrl' => 'string | null',
        'bmdcNumber' => 'string | null',
    ],
    'PassDoctor' => [
        'slotId' => 'string',
        'doctor' => 'DoctorOnList | null',
        'feeTaka' => 'number',
        'differenceTaka' => 'number',
    ],
    'PassChoice' => [
        'isOpen' => 'boolean',
        'doctors' => 'PassDoctor[]',
        'nextUrl' => 'string | null',
    ],
    'OwnTimes' => [
        'day' => 'string',
        'days' => 'FreeDay[]',
        'times' => 'FreeTime[]',
    ],
    'WaitsForPatient' => [
        'doctor' => 'DoctorOnList | null',
        'differenceTaka' => 'number',
        'until' => 'string',
    ],
    'CannotComeBooking' => [
        'startsAt' => 'string | null',
        'endsAt' => 'string | null',
        'mode' => 'BookingMode',
        'number' => 'string | null',
        'patientName' => 'string | null',
    ],
    'CannotComePage' => [
        'booking' => 'CannotComeBooking',
        'doctor' => 'DoctorOnList | null',
        'version' => 'string | null',
        'onceKey' => 'string',
        'actUrl' => 'string | null',
        'backUrl' => 'string',
        'closed' => 'CannotComeClosed | null',
        'offer' => 'WaitsForPatient | null',
        'pass' => 'PassChoice | null',
        'times' => 'OwnTimes | null',
    ],
    'OfficeBookingRow' => [
        'number' => 'string',
        'patientName' => 'string | null',
        'phone' => 'string | null',
        'phoneOf' => 'PhoneOf | null',
        'phoneName' => 'string | null',
        'bookedBy' => 'ActedBy',
        'doctorName' => 'string | null',
        'startsAt' => 'string | null',
        'mode' => 'BookingMode',
        'status' => 'BookingStatus',
        'feeTaka' => 'number',
        'doctorCannotCome' => 'boolean',
        'standsAgain' => 'boolean',
        'planChanged' => 'boolean',
        'doctorLocked' => 'boolean',
        'calledAt' => 'string | null',
        'calledByName' => 'string | null',
        'calledUrl' => 'string | null',
        'url' => 'string',
    ],
    'OfficeBookingsPage' => ['bookings' => 'BookingListPage<OfficeBookingRow>'],
    'BookingStatusStep' => ['to' => 'BookingStatus', 'at' => 'string', 'byStaffName' => 'string | null'],
    'OfficeCancel' => ['url' => 'string', 'ruleBp' => 'number | null', 'ruleTaka' => 'number | null'],
    'DoctorOutLine' => [
        'action' => 'DoctorOutAction',
        'decision' => 'PatientDecision',
        'at' => 'string',
        'byStaffName' => 'string | null',
        'reason' => 'string | null',
    ],
    'OfficeBookingPage' => [
        'booking' => 'OfficeBookingRow',
        'version' => 'string',
        'steps' => 'BookingStatusStep[]',
        'earlier' => 'EarlierTime[]',
        'refund' => 'RefundLine | null',
        'cancelReason' => 'string | null',
        'doctorOut' => 'DoctorOutLine | null',
        'cannotComeUrl' => 'string | null',
        'cancel' => 'OfficeCancel | null',
        'noShow' => 'NoShowBlock | null',
        'askRefundUrl' => 'string | null',
        'listUrl' => 'string',
    ],
    'ApiFreeSlot' => ['id' => 'string', 'starts_at' => 'string', 'ends_at' => 'string', 'modes' => 'BookingMode[]'],
    'ApiHeldBooking' => [
        'id' => 'string',
        'number' => 'string',
        'person_id' => 'string',
        'status' => 'BookingStatus',
        'scheduled_start' => 'string | null',
        'pay_by' => 'string | null',
        'fee_taka' => 'number',
        'consult_id' => 'string | null',
    ],
    'ApiBookedDoctor' => ['id' => 'string', 'name' => 'string | null', 'title' => 'string | null', 'bmdc_number' => 'string | null'],
    'ApiBooking' => [
        'id' => 'string',
        'number' => 'string',
        'person_id' => 'string',
        'doctor' => 'ApiBookedDoctor | null',
        'scheduled_start' => 'string | null',
        'scheduled_end' => 'string | null',
        'mode' => 'BookingMode',
        'label' => 'BookingLabel',
        'status' => 'BookingStatus',
        'doctor_cannot_come' => 'boolean',
        'fee_taka' => 'number',
        'pay_by?' => 'string | null',
        'cancel_share_bp?' => 'number | null',
        'cancel_taka?' => 'number | null',
        'refund_taka?' => 'number | null',
        'refund_state?' => 'RefundState | null',
    ],
    'ApiDoctorBooking' => [
        'id' => 'string',
        'scheduled_start' => 'string | null',
        'scheduled_end' => 'string | null',
        'mode' => 'BookingMode',
        'label' => 'BookingLabel',
        'status' => 'BookingStatus',
    ],
    'ApiHelpline' => ['name_bn' => 'string', 'name_en' => 'string', 'number' => 'string', 'available' => 'string | null'],
    'ApiHospital' => [
        'name_bn' => 'string',
        'name_en' => 'string',
        'kind' => 'string',
        'phone' => 'string | null',
        'address' => 'string | null',
        'has_emergency' => 'boolean',
        'lat' => 'string | null',
        'lng' => 'string | null',
    ],
    'ApiArea' => ['id' => 'string', 'name_bn' => 'string', 'name_en' => 'string'],
    'ApiAreaDistrict' => ['id' => 'string', 'name_bn' => 'string', 'name_en' => 'string', 'upazilas' => 'ApiArea[]'],
    'ApiEmergencyHelp' => ['number' => 'string', 'helplines' => 'ApiHelpline[]', 'hospitals' => 'ApiHospital[]'],
    'ApiDangerAnswer' => [
        'result' => 'DangerResult',
        'check_id' => 'string | null',
        'valid_until' => 'string | null',
        'help' => 'ApiEmergencyHelp | null',
    ],
    'ApiIntakeAnswer' => ['question' => 'string', 'answer' => 'string'],
    'ApiIntakeOption' => ['id' => 'string', 'label_bn' => 'string', 'label_en' => 'string'],
    'ApiIntakeQuestion' => [
        'id' => 'string',
        'type' => 'QuestionType',
        'label_bn' => 'string',
        'label_en' => 'string',
        'required' => 'boolean',
        'options' => 'ApiIntakeOption[]',
    ],
    'ApiIntake' => [
        'questions' => 'ApiIntakeQuestion[]',
        'answers' => 'ApiIntakeAnswer[]',
        'editable' => 'boolean',
        'voice_note' => 'ApiVoiceNote | null',
    ],
    'ApiVoiceNote' => ['id' => 'string', 'url' => 'string', 'seconds' => 'number', 'recorded_at' => 'string'],
    // 12c.
    'ReferralNote' => ['kind' => 'ReferralKind', 'from' => 'string | null'],
    'ReferralCount' => ['waiting' => 'number', 'url' => 'string'],
    'ReferralReason' => ['kind' => 'ReferralKind', 'from' => 'string | null', 'reason' => 'string', 'askedAt' => 'string'],
    'ReferralFacts' => [
        'kind' => 'ReferralKind',
        'from' => 'string | null',
        'toDoctor' => 'string | null',
        'toSpeciality' => 'string | null',
        'askedAt' => 'string',
        'until' => 'string',
        'state' => 'ReferralState',
    ],
    'ReferralRow' => ['referral' => 'ReferralFacts', 'url' => 'string'],
    'ReferralListPage' => ['barName' => 'string | null', 'referrals' => 'BookingListPage<ReferralRow>', 'bookingsUrl' => 'string'],
    'ReferralPage' => [
        'barName' => 'string | null',
        'referral' => 'ReferralFacts',
        'reason' => 'string',
        'text' => 'ConsentText | null',
        'acceptUrl' => 'string | null',
        'declineUrl' => 'string | null',
        'bookUrl' => 'string | null',
        'toGone' => 'boolean',
        'bookingUrl' => 'string | null',
        'listUrl' => 'string',
    ],
];

/** The lists of words in the file that a PHP enum owns. */
const WP12A_WORDS = ['BookingStatus' => BookingStatus::class, 'RefundReason' => RefundReason::class, 'PhoneOf' => PhoneOf::class];

/** Money that goes back, and who helps: never on a page of somebody the bookings were only shared with. */
const WP12A_SIDE_ONLY = ['RefundLine', 'CancelRules', 'LineRules', 'ActedBy', 'OtherReaders', 'BookingRowOwn', 'MoveOffer', 'CancelOffer', 'PayStep'];

/** The types that hold what the patient wrote or said, or lead to it. */
const WP12A_HEALTH = ['IntakeAnswer', 'EarlierWords', 'IntakeStep', 'VoiceNote', 'VoiceStep', 'BookingOwnPart', 'VisitAiLine', 'VisitAi', 'ConsoleBookingPage', 'DangerList', 'ReferralReason', 'ReferralPage'];

it('has the pages that were reviewed and no other', function (): void {
    expect(BookingPagesContract::components())->toBe(WP12A_PAGES);
});

it('has the fields that were reviewed and no other', function (): void {
    preg_match_all('/^export type (\w+)(?:<\w+>)? = \{/m', BookingPagesContract::source(), $found);

    expect(array_values(array_diff($found[1], ['BookingPageComponents'])))->toBe(array_keys(WP12A_FIELDS));
    foreach (WP12A_FIELDS as $type => $fields) {
        expect(BookingPagesContract::fields($type))->toBe($fields, $type);
    }
});

it('says of every field why the page needs it, who sees it and on what basis', function (): void {
    $lines = explode("\n", BookingPagesContract::source());
    $before = '';
    $silent = [];
    foreach ($lines as $line) {
        if (preg_match('/^    (\w+)\??:/', $line, $field) === 1 && preg_match('/Why: .+ Who: .+ Basis: .+/s', $before) !== 1) {
            $silent[] = $field[1];
        }
        $before = str_contains($line, '/**') || ! str_contains($line, '*') ? $line : $before.' '.$line;
    }

    expect($silent)->toBe([]);
});

it('names the states and the reasons as the code does', function (): void {
    foreach (WP12A_WORDS as $type => $enum) {
        preg_match("/export type {$type} =(.*?);/s", BookingPagesContract::source(), $found);
        preg_match_all("/'(\w+)'/", $found[1], $words);
        expect($words[1])->toEqualCanonicalizing(array_column($enum::cases(), 'value'), $type);
    }
});

it('gives the office and a reader no type that holds what the patient wrote or said', function (): void {
    $reach = function (string $type) use (&$reach): array {
        $seen = [];
        foreach (BookingPagesContract::fields($type) as $field => $text) {
            preg_match_all('/\w+/', $text, $names);
            foreach (array_intersect($names[0], array_keys(WP12A_FIELDS)) as $name) {
                // The group that a reader never gets.
                $seen = $field === 'own?' ? $seen : [...$seen, $name, ...$reach($name)];
            }
        }

        return $seen;
    };

    foreach (['OfficeBookingsPage', 'OfficeBookingPage', 'BookingShowPage', 'BookingListViewPage'] as $page) {
        expect(array_values(array_intersect($reach($page), WP12A_HEALTH)))->toBe([], $page);
    }
    foreach (['BookingShowPage', 'BookingListViewPage'] as $page) {
        expect(array_values(array_intersect($reach($page), WP12A_SIDE_ONLY)))->toBe([], $page);
    }
    expect($reach('BookingStepsPage'))->toContain('IntakeAnswer');
});

it('sees a reader who gets the group of the side, and a side that misses it', function (): void {
    $props = array_fill_keys(array_diff(array_keys(WP12A_FIELDS['BookingShowPage']), ['own?']), null);

    expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props, side: false))->toBe([])
        ->and(BookingPagesContract::mismatchesFor('patient/booking/show', $props))->toBe(['BookingShowPage: the side misses own'])
        ->and(BookingPagesContract::mismatchesFor('patient/booking/show', [...$props, 'own' => null], side: false))->toBe(['BookingShowPage: own must be absent for a reader']);
});

it('gives the doctor of a booking nothing in the app that the console does not show', function (): void {
    expect(array_intersect(array_keys(WP12A_FIELDS['ApiDoctorBooking']), ['number', 'person_id', 'doctor', 'pay_by', 'fee_taka', 'cancel_share_bp', 'cancel_taka', 'refund_taka', 'refund_state']))->toBe([]);
});

it('fits what the door to the emergency numbers gives', function (): void {
    expect(BookingPagesContract::typeMismatches('HelpNow', app(EmergencyHelp::class)->handle()))->toBe([]);
});

it('has the words that go with the contract, in both languages', function (): void {
    foreach (['en' => 'still here', 'bn' => 'এখানেই আছে'] as $locale => $kept) {
        app()->setLocale($locale);
        // The refusal of an old form goes back to the form, and what was typed stays.
        expect(__('booking_errors.stale_write'))->toContain($kept)
            ->and(__('booking.consent_waits'))->not->toBe('booking.consent_waits');
    }
});
