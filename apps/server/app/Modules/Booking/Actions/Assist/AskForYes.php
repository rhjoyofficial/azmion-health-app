<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Assist;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\OpenHelp;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Foundation\Actions\HoldUsedCode;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodePurpose;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The yes of a patient to the consult, beside a health worker (plan-WP-24 decision 25, RL-16 c). The text is read aloud, then a code goes to
 * the phone of the patient, and reading it out is the yes. The code remembers which consult, which text and which language it stands for, so
 * it is no yes to anything else. The worker has no way to say it for them.
 */
final readonly class AskForYes
{
    public function __construct(
        private AskAssistCode $codes,
        private HoldUsedCode $used,
        private GiveConsultConsent $give,
        private ConsultFacts $consults,
        private Interventions $interventions,
        private PersonGuard $guard,
        private StillSignedIn $signedIn,
    ) {}

    /** @throws AccountsProblem consent_text_changed (409) */
    public function send(OpenHelp $help, Booking $booking, int $version, string $locale): void
    {
        $this->assertOpen($booking);
        if ($this->give->text($locale)?->version !== $version) {
            throw new AccountsProblem('consent_text_changed', 409, 'version');
        }
        $this->codes->send($help->worker, (string) $help->login->phone_enc, $locale, CodePurpose::ConsentProof, self::yesTo($booking, $locale, $version));
    }

    /** @return string the id of the row of evidence */
    public function answer(OpenHelp $help, Booking $booking, string $code): string
    {
        $this->assertOpen($booking);
        $check = $this->codes->verify($help->worker, (string) $help->login->phone_enc, $code, CodePurpose::ConsentProof);
        $codeId = $check->passed ? $check->codeId : null;
        if ($codeId === null) {
            throw $check->problem();
        }

        return DB::transaction(function () use ($help, $booking, $codeId): string {
            $this->guard->hold($booking->person_id);
            $this->signedIn->assert($help->login->id);
            $asksFor = (string) $this->used->handle($codeId, CodePurpose::ConsentProof, $help->worker)?->asksFor;
            [, , $locale, $version] = [...explode(':', $asksFor), '', '', '', ''];
            if ($asksFor !== self::yesTo($booking, $locale, (int) $version)) {
                throw new AuthProblem('help_new_code', 409);
            }

            return $this->give->byCode($help->login, $booking->person_id, $this->consultOf($booking), (int) $version, $locale, $codeId);
        }, 3);
    }

    private static function yesTo(Booking $booking, string $locale, int $version): string
    {
        return "consult:{$booking->id}:{$locale}:{$version}";
    }

    /** As GiveBookingConsent: while another doctor is offered, a yes would be to nobody certain. */
    private function assertOpen(Booking $booking): void
    {
        if ($this->interventions->pendingOf($booking->id) !== null) {
            throw new BookingProblem('offer_waits');
        }
    }

    private function consultOf(Booking $booking): string
    {
        return $this->consults->of($booking->id)['id'] ?? throw new NotFoundHttpException;
    }
}
