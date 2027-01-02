<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Time\Clock;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Accounts\Support\PersonReads;
use App\Modules\Booking\Actions\Intake\OpenForm;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Booking\Support\OpenHelp;
use App\Modules\Calls\Actions\NameConsent;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Payments\Actions\Checkout\QuoteCheckout;
use App\Modules\Payments\Contracts\DiscountWish;
use Illuminate\Support\Str;

/**
 * What the pages of a health worker inside a session show (types/assist-pages.d.ts, plan-WP-24 decisions 23 to 27). The pages of booking are
 * those of the patient with the addresses of the session; an address that has no twin there is left out, so none leads into the patient's own
 * pages.
 */
final readonly class HelpPages
{
    /** The twins of the patient's pages inside a session (routes/hw.php), by the end of their address behind the person. */
    private const string TWINS = '#^(?:book|book/doctors(?:/[0-9a-f-]{36})?|emergency|danger-checks(?:/[0-9a-f-]{36}/left)?|bookings)(?:\\?.*)?$#';

    public function __construct(
        private HelpSessions $sessions, private BookingParts $parts, private PersonNames $names, private PersonFacts $facts, private PersonReads $reads, private BirthDate $birth,
        private ReadIntake $intake, private OpenForm $open, private ConsultFacts $consults, private ConsentHolds $holds, private GiveConsultConsent $consent, private NameConsent $nameConsent,
        private QuoteCheckout $quote, private CallDoor $call, private Clock $clock,
    ) {}

    /** @return array<string, mixed> HelpHomePage */
    public function home(OpenHelp $help): array
    {
        $personId = $help->personId();
        $this->reads->wasRead($personId, PersonBasis::Assisted);
        $person = $this->facts->forCall($personId);
        $bookings = array_values($this->sessions->bookings($help)->orderBy('scheduled_start')->orderBy('id')->limit(20)->get()->all());
        $facts = $this->parts->factsOf($bookings);

        return [
            'patient' => ['name' => $person?->name, 'age' => $person?->birthDate === null ? null : $this->birth->age($person->birthDate), 'sex' => $person?->sex],
            'endsAt' => $help->endsAt->toIso8601ZuluString(),
            'bookings' => array_map(static fn (Booking $one): array => ['id' => $one->id, 'url' => $help->at("bookings/{$one->id}"), 'facts' => $facts[$one->id]], $bookings),
            'bookUrl' => $help->at('book'),
            'endUrl' => $help->at('end'),
        ];
    }

    /** @return array<string, mixed> HelpBookingPage: one booking, and what is still to be done for it */
    public function booking(OpenHelp $help, Booking $booking): array
    {
        $form = $this->intake->handle($booking);
        $isWritten = $form['version'] !== null;
        $consult = $this->consults->of($booking->id);
        // The evidence of a yes, not "the doctor may read" (ConsentHolds).
        $isGiven = $this->holds->holds($booking->id, $consult['consentRecordId'] ?? null);

        return [
            'barName' => $this->names->ofPerson($booking->person_id),
            'booking' => $this->parts->facts($booking),
            'payBy' => $booking->pay_by?->toIso8601ZuluString(),
            // To the millisecond: the page counts the seconds from here.
            'serverNow' => $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'),
            // The questions alone. What was answered is for the doctor; the worker who wrote it down does not read it again.
            'form' => $isWritten || ! $this->open->isOpen($booking) ? null : ['questions' => $form['questions'], 'saveUrl' => $help->at("bookings/{$booking->id}/intake")],
            'isFormWritten' => $isWritten,
            'consent' => [
                'isGiven' => $isGiven,
                'texts' => $isGiven || $consult === null || ! $this->nameConsent->canStill($consult['id'], $booking->person_id) ? [] : $this->texts($help),
                'codeUrl' => $help->at("bookings/{$booking->id}/consent/code"),
                'giveUrl' => $help->at("bookings/{$booking->id}/consent"),
            ],
            'pay' => $booking->status === BookingStatus::PendingPayment->value ? $this->pay($help, $booking) : null,
            'callUrl' => $booking->status === BookingStatus::PendingPayment->value ? null : $this->callUrl($help, $booking),
            'homeUrl' => $help->at(),
        ];
    }

    /**
     * A page of the patient's booking with the addresses of this session. What leads anywhere else in the patient's pages is left out; the
     * start page of the patient is the start page of the session.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    public function twin(OpenHelp $help, array $props): array
    {
        array_walk_recursive($props, function (mixed &$value) use ($help): void {
            if (is_string($value) && (str_starts_with($value, '/app/') || $value === '/app')) {
                $value = $this->address($help, $value);
            }
        });

        return $props;
    }

    private function address(OpenHelp $help, string $address): ?string
    {
        $path = Str::after($address, "/app/people/{$help->personId()}/");

        return match (true) {
            $address === '/app' => $help->at(),
            preg_match(self::TWINS, $path) === 1 => $help->at($path),
            default => null,
        };
    }

    /** @return list<array{version: int, locale: string, title: string, body: string}> the text in both languages, that of the patient first */
    private function texts(OpenHelp $help): array
    {
        $first = $help->login->locale === 'en' ? 'en' : 'bn';
        $texts = array_filter(array_map($this->consent->text(...), [$first, $first === 'en' ? 'bn' : 'en']));

        return array_values(array_map(static fn ($text): array => ['version' => $text->version, 'locale' => $text->locale, 'title' => $text->title, 'body' => $text->body], $texts));
    }

    /** @return array<string, mixed> what the bank will ask for; nothing here speaks of what the patient has stored */
    private function pay(OpenHelp $help, Booking $booking): array
    {
        $offer = $this->quote->handle($help->login, BookingPurpose::TYPE, $booking->id, new DiscountWish);
        $sum = $offer->withoutWallet->toArray();

        return ['lines' => $sum['lines'], 'toPayTaka' => $sum['to_pay_taka'], 'url' => $offer->isOpen && $offer->facts->wanted && $offer->checkedUntil === null ? $help->at("bookings/{$booking->id}/pay") : null,
            'checkedUntil' => $offer->checkedUntil?->toIso8601ZuluString(), 'isPractice' => $offer->isPractice];
    }

    private function callUrl(OpenHelp $help, Booking $booking): ?string
    {
        $consultId = $this->consults->of($booking->id)['id'] ?? null;

        return $consultId === null || ! $this->call->isOpen($booking->id) ? null : $help->at("consults/{$consultId}/call");
    }
}
