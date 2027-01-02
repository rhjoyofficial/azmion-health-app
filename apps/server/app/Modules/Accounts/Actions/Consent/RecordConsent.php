<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTarget;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The ONE writer of `consent_records` for every module (plan-WP-08 decision 23, FR-ACC-06, 07, RL-16). A row is legal
 * evidence and append-only, so everything is checked before it is written:
 * - the text is published and written for patients (a doctor's text has its own writer, decision 25);
 * - the giver may give it: the person themself or a family manager of a dependant; a caregiver only by the method
 *   `caregiver_on_behalf`, for a consult, with a live `consult_on_behalf` grant. No yes is a 404, never a 403;
 * - a code consent carries its proof, a spoken one its consult, its place in the recording and the doctor who heard it.
 * The row gets the app's own time with its microseconds (Clock, so a test can order two rows) and the device; the audit
 * row is `consent.given` or `consent.withdrawn` and never holds the proof.
 *
 * The status asked here is the one of the model the caller hands over, not of the row: a text retired since the caller
 * read it would pass. The caller reads it in its own transaction under a lock, as the sign-up ticks do with
 * ConsentStatus::hold(). WP-12 and WP-16 bring their own texts: read them there with `sharedLock()` before calling.
 */
final class RecordConsent
{
    private const array ACTIONS = ['given', 'withdrawn'];

    private const array METHODS = ['in_app_tick', 'caregiver_on_behalf', 'doctor_verbal', 'patient_otp'];

    public function __construct(
        private readonly PersonAccess $access,
        private readonly AuditContext $context,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'given'|'withdrawn'  $action
     * @param  string  $method  one of `consent_records.method`
     * @param  string  $context  one of `consent_records.context`
     * @param  string|null  $purpose  one purpose of the text alone (the AI listening switch); null for the whole text
     * @param  string|null  $deviceSessionId  the device when the request has none yet (sign-up); else the request's own
     * @param  string|null  $heardByDoctorId  only for `doctor_verbal`: the doctor who heard the yes (plan-WP-16 decision 24)
     * @param  list<string>|null  $seenBy  the persons named beside the yes for a grown-up dependant, for the audit line (FamilySight)
     *
     * @throws AccountsProblem consent_text_changed (409), consent_document_refused (422)
     * @throws NotFoundHttpException the giver may not give this for the person
     */
    public function handle(
        string $personId,
        ConsentDocument $document,
        string $action,
        string $method,
        string $context,
        User $givenBy,
        ?string $purpose = null,
        ?string $consultId = null,
        ?ConsentTarget $target = null,
        #[SensitiveParameter] ?string $proofRef = null,
        ?int $recordingOffsetMs = null,
        ?string $deviceSessionId = null,
        ?string $heardByDoctorId = null,
        ?array $seenBy = null,
    ): ConsentRecord {
        $this->assertShape($action, $method, $context, $proofRef, $recordingOffsetMs, $heardByDoctorId);
        $this->assertDocument($document, $purpose);
        $this->assertGiver($givenBy, $personId, $method, $context);

        return $this->write($personId, $document, $action, $method, $context, $givenBy, $purpose, $consultId, $target, $proofRef, $recordingOffsetMs,
            $deviceSessionId ?? $this->context->deviceSessionId(), $heardByDoctorId, $seenBy);
    }

    /**
     * A caregiver gives their own link up (decision 22): the withdrawal of the consent that opened it, written for the
     * caregiver of exactly this link and for nobody else. The managing side ends a link through handle().
     */
    public function endOfLink(User $caregiver, CaregiverLink $link, ConsentDocument $document): ConsentRecord
    {
        $this->assertDocument($document, null);
        if ($link->caregiver_user_id !== $caregiver->id) {
            throw new NotFoundHttpException;
        }

        return $this->write((string) $link->person_id, $document, 'withdrawn', 'in_app_tick', 'caregiver_link', $caregiver, null, null,
            new ConsentTarget('caregiver_link', (string) $link->id), null, null, $this->context->deviceSessionId());
    }

    /**
     * The consent given with a caregiver invitation, once more for the link that came of it (decision 21), so that the row
     * of the link and its later withdrawal are one pair. It repeats what was agreed to: the same text (also when a newer
     * version was published before the caregiver accepted), the same giver and device. Whoever accepts gives no consent
     * here. Null when the invitation has no consent, or is about another person than the link.
     */
    public function carryToLink(string $invitationId, CaregiverLink $link): ?ConsentRecord
    {
        $given = ConsentRecord::query()->with(['document', 'givenBy'])->where('target_type', 'account_invitation')->where('target_id', $invitationId)
            ->where('person_id', $link->person_id)->where('action', 'given')->first();
        if ($given === null || $given->document === null || $given->givenBy === null) {
            return null;
        }

        return $this->write((string) $link->person_id, $given->document, 'given', $given->method, 'caregiver_link', $given->givenBy, $given->purpose, null,
            new ConsentTarget('caregiver_link', (string) $link->id), null, null, $given->device_session_id);
    }

    private function assertShape(string $action, string $method, string $context, ?string $proofRef, ?int $recordingOffsetMs, ?string $heardByDoctorId): void
    {
        if (! in_array($action, self::ACTIONS, true) || ! in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException('a consent is given or withdrawn, by one of the four methods');
        }
        if ($method === 'patient_otp' && ($proofRef === null || $proofRef === '')) {
            throw new InvalidArgumentException('a code consent needs its proof');
        }
        if ($method === 'doctor_verbal' && ($context !== 'consult' || $recordingOffsetMs === null)) {
            throw new InvalidArgumentException('a spoken consent is for a consult and needs its place in the recording');
        }
        if (($method === 'doctor_verbal') !== ($heardByDoctorId !== null)) {
            throw new InvalidArgumentException('a spoken consent names the doctor who heard it, and no other one does');
        }
    }

    private function assertDocument(ConsentDocument $document, ?string $purpose): void
    {
        if ($document->status !== 'published') {
            throw new AccountsProblem('consent_text_changed', 409, 'versions');
        }
        $purposes = is_array($document->purposes) ? $document->purposes : [];
        if ($document->audience !== 'patient' || ($purpose !== null && ! in_array($purpose, $purposes, true))) {
            throw new AccountsProblem('consent_document_refused', 422);
        }
    }

    private function assertGiver(User $givenBy, string $personId, string $method, string $context): void
    {
        // The deciding answer writes "acting for" into the request (decision 19); it is asked only when the giver is the
        // one signed in. A row written for an earlier giver in someone else's request is a plain read.
        $ask = $this->context->actorUserId() === strtolower((string) $givenBy->id)
            ? $this->access->allows(...)
            : $this->access->basis(...);

        if ($method === 'caregiver_on_behalf') {
            $allowed = $context === 'consult' && $ask($givenBy, $personId, Scope::ConsultOnBehalf) === PersonBasis::Caregiver;
        } else {
            $allowed = in_array($ask($givenBy, $personId, Scope::Manage), [PersonBasis::Own, PersonBasis::FamilyManager], true);
        }
        if (! $allowed) {
            throw new NotFoundHttpException;
        }
    }

    /** @param  list<string>|null  $seenBy */
    private function write(
        string $personId,
        ConsentDocument $document,
        string $action,
        string $method,
        string $context,
        User $givenBy,
        ?string $purpose,
        ?string $consultId,
        ?ConsentTarget $target,
        #[SensitiveParameter] ?string $proofRef,
        ?int $recordingOffsetMs,
        ?string $deviceSessionId,
        ?string $heardByDoctorId = null,
        ?array $seenBy = null,
    ): ConsentRecord {
        return DB::transaction(function () use ($personId, $document, $action, $method, $context, $givenBy, $purpose, $consultId, $target, $proofRef, $recordingOffsetMs, $deviceSessionId, $heardByDoctorId, $seenBy): ConsentRecord {
            $record = new ConsentRecord;
            $record->forceFill([
                'person_id' => $personId,
                'given_by_user_id' => $givenBy->id,
                'method' => $method,
                'proof_ref' => $proofRef,
                'recording_offset_ms' => $recordingOffsetMs,
                'heard_by_doctor_id' => $heardByDoctorId,
                'purpose' => $purpose,
                'consent_document_id' => $document->getKey(),
                'action' => $action,
                'context' => $context,
                'consult_id' => $consultId,
                'target_type' => $target?->type,
                'target_id' => $target?->id,
                'device_session_id' => $deviceSessionId,
                'recorded_at' => $this->clock->now(),
            ])->save();
            $this->audit->audit("consent.{$action}", $record, after: [
                'key' => $document->key, 'version' => $document->version, 'action' => $action, 'context' => $context,
                ...($purpose === null ? [] : ['purpose' => $purpose]),
                ...($seenBy === null ? [] : ['seen_by' => $seenBy]),
            ]);

            return $record;
        });
    }
}
