<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The consent rows families, invitations and caregiver links write (plan-WP-08 decisions 13, 14, 21, 22, 26, 27), in ONE
 * place. STAND-IN: decision 23's single writer `Consent\RecordConsent` is group C's; the lead points write() at it in
 * step 4. The row is the one RecordConsentTicks writes (WP-07): method in_app_tick, the document shown, the device.
 */
final class ConsentRows
{
    public function __construct(
        private readonly AuditContext $context,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * The latest published patient text of each key, in the page's language (the other one when this has none), in the
     * order of $keys.
     *
     * @return Collection<string, ConsentDocument>
     */
    public function current(string ...$keys): Collection
    {
        $rows = ConsentDocument::query()->whereIn('key', $keys)->where('audience', 'patient')->where('status', 'published')
            ->orderByDesc('version')->get()->toBase();
        $current = collect();
        foreach ($keys as $key) {
            $ofKey = $rows->where('key', $key);
            $latest = $ofKey->where('version', $ofKey->max('version'));
            $doc = $latest->firstWhere('locale', app()->getLocale()) ?? $latest->first();
            // No published text: nothing can be agreed to, so the caller's save must fail, not pass without a row.
            $current->put($key, $doc ?? throw new AccountsProblem('consent_text_changed', 409, 'versions'));
        }

        return $current;
    }

    /** Whether the last row of this person on the text says `given` (any version of it). */
    public function isGiven(string $personId, string $key): bool
    {
        return DB::table('consent_current')->where('person_id', $personId)->where('key', $key)->whereNull('purpose')->value('action') === 'given';
    }

    /**
     * Every required document ticked, and every one in the version the page showed.
     *
     * @param  Collection<string, ConsentDocument>  $documents
     * @param  array<array-key, mixed>  $ticks  document key => true when ticked
     * @param  array<array-key, mixed>  $versions  document key => the version shown
     *
     * @throws AccountsProblem consent_tick_required (422), consent_text_changed (409)
     */
    public function assertTicked(Collection $documents, array $ticks, array $versions): void
    {
        foreach ($documents as $key => $doc) {
            if ($doc->is_required && ($ticks[$key] ?? null) !== true) {
                throw new AccountsProblem('consent_tick_required', 422, 'ticks');
            }
            self::assertVersion($doc, $versions);
        }
    }

    /** @param  array<array-key, mixed>  $versions */
    public static function assertVersion(ConsentDocument $doc, array $versions): void
    {
        $shown = $versions[(string) $doc->key] ?? null;
        if (! is_numeric($shown) || (int) $shown !== $doc->version) {
            throw new AccountsProblem('consent_text_changed', 409, 'versions');
        }
    }

    /**
     * The consent given for an invitation, once more for the caregiver link that came of it (decision 21): the same text,
     * giver and device as the row it repeats, so that the row of the link and its later withdrawal are one pair. The
     * caregiver who accepts gives no consent here.
     */
    public function carryToLink(string $invitationId, string $linkId): void
    {
        $given = ConsentRecord::query()->where('target_type', 'account_invitation')->where('target_id', $invitationId)->where('action', 'given')->first();
        if ($given === null) {
            return;
        }
        $document = ConsentDocument::query()->findOrFail($given->consent_document_id);
        $record = new ConsentRecord;
        $record->forceFill([
            ...$given->only(['person_id', 'given_by_user_id', 'method', 'purpose', 'consent_document_id', 'action', 'context', 'device_session_id']),
            'target_type' => 'caregiver_link',
            'target_id' => $linkId,
            'recorded_at' => $this->clock->now(),
        ])->save();
        $this->audit->audit('consent.recorded', $record, after: ['key' => $document->key, 'version' => $document->version, 'action' => 'given', 'context' => 'caregiver_link']);
    }

    /**
     * @param  'given'|'withdrawn'  $action
     * @param  'dependant'|'family'|'caregiver_link'  $context
     * @param  'account_invitation'|'caregiver_link'|null  $targetType  what the consent is for (decision 21), with its id
     */
    public function write(User $givenBy, string $personId, ConsentDocument $doc, string $action, string $context, ?string $targetType = null, ?string $targetId = null): void
    {
        $record = new ConsentRecord;
        $record->forceFill([
            'person_id' => $personId,
            'given_by_user_id' => $givenBy->id,
            'method' => 'in_app_tick',
            'purpose' => null,
            'consent_document_id' => $doc->getKey(),
            'action' => $action,
            'context' => $context,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'device_session_id' => $this->context->deviceSessionId(),
            'recorded_at' => $this->clock->now(),
        ])->save();
        $this->audit->audit('consent.recorded', $record, after: ['key' => $doc->key, 'version' => $doc->version, 'action' => $action, 'context' => $context]);
    }
}
