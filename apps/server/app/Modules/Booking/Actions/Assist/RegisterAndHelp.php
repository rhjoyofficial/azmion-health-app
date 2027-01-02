<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Assist;

use App\Core\Audit\AuditContext;
use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Actions\RegisterHelpedPatient;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Foundation\Actions\HoldUsedCode;
use App\Modules\Foundation\Support\CodePurpose;
use Illuminate\Support\Facades\DB;

/**
 * Registers the patient beside a health worker and opens the session with them, all or nothing (plan-WP-24 decision 27). The code that the patient
 * read out stays locked to the end, so a second click waits and gets the session of the first. One try alone: the request acts for one person.
 *
 * Lock order: the code, the family of the holder, then as OpenAssistSession. No other step takes a code of a sign-up.
 */
final readonly class RegisterAndHelp
{
    public function __construct(private HoldUsedCode $codes, private RegisterHelpedPatient $register, private OpenAssistSession $open, private AuditContext $context) {}

    /**
     * @param  string  $codeId  the code that VerifyCode has used up for this worker
     * @param  string  $phone  the number of the look-up, which the code must have gone to
     * @param  array<string, string|null>  $fields  column of `persons` => value
     * @param  array{ticks: array<string, bool>, versions: array<string, int>, shown: string}  $consent
     * @param  array{relationship: Relationship, declared: bool, version: int|null, seenBy: list<string>}|null  $family
     * @return AssistSession|null null: the number has an account, and its holder has not said yet who the person is to them
     *
     * @throws BookingProblem `look_up_first`: the code is not theirs, was used, or is too old
     */
    public function handle(User $worker, string $codeId, string $phone, array $fields, array $consent, ?array $family = null): ?AssistSession
    {
        return DB::transaction(function () use ($worker, $codeId, $phone, $fields, $consent, $family): ?AssistSession {
            $code = $this->codes->handle($codeId, CodePurpose::SignUp, $worker);
            if ($code === null || ! hash_equals(BlindIndex::of(BlindIndex::PHONE, $phone), $code->phoneHash)) {
                throw new BookingProblem('look_up_first');
            }
            $before = AssistSession::query()->where('code_id', $code->id)->first();
            if ($before !== null) {
                return $before->status === 'open' ? $before : throw new BookingProblem('look_up_first');
            }
            $this->context->setActorRole('HW');
            $personId = $this->register->handle($worker, $code, $phone, $fields, $consent, $family);

            return $personId === null ? null : $this->open->handle($worker, $code->id, $personId, isRegistered: true);
        });
    }
}
