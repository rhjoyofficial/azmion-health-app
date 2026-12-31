<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Contracts\PurposeFacts;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A chat with a fee as the checkout sees it (RT-47, plan-WP-21 point 17). The fee is the one kept on the chat. The doctor on duty is paid
 * by the hour, so nothing of it is a share. A good payment puts the chat into the inbox, and only then the time to answer begins.
 */
final class DoctorChatPurpose implements CheckoutPurpose
{
    public const string TYPE = 'doctor_chat';

    public function __construct(
        private readonly OwnSideChats $chats,
        private readonly PersonAccess $access,
        private readonly PersonGuard $people,
        private readonly StillSignedIn $signedIn,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    /** The leave to act for the person, which a caregiver needs for the case, and the scope `payments`; or 404. */
    public function assertPayable(User $payer, string $purposeId): void
    {
        $this->access->forget();
        [$chat] = $this->chats->find($payer, $purposeId);
        if ($this->people->authorize($payer, $chat->person_id, Scope::Payments) === PersonBasis::Shared) {
            throw new NotFoundHttpException;
        }
    }

    public function mayPay(User $payer, string $purposeId): bool
    {
        try {
            $this->assertPayable($payer, $purposeId);

            return true;
        } catch (NotFoundHttpException) {
            return false;
        }
    }

    /** A chat has no number of its own. */
    public function number(string $purposeId): ?string
    {
        return null;
    }

    /** Person, login, chat. */
    public function lock(string $purposeId, ?User $payer = null): void
    {
        $this->people->hold(DoctorChat::query()->findOrFail($purposeId, ['id', 'person_id'])->person_id);
        if ($payer !== null) {
            $this->signedIn->assert($payer->id);
        }
        DoctorChat::query()->whereKey($purposeId)->lockForUpdate()->firstOrFail(['id']);
    }

    public function facts(string $purposeId): PurposeFacts
    {
        $chat = DoctorChat::query()->findOrFail($purposeId);
        $isWanted = $chat->status === 'awaiting_payment' && $chat->pay_by !== null && $chat->pay_by->greaterThan($this->clock->now());

        return new PurposeFacts($chat->person_id, $isWanted, $chat->pay_by, $chat->fee_taka, platformFeeBp: 0, doctorId: null, byTheHour: true);
    }

    /** Money that comes a little late still buys a chat that nobody ended meanwhile. */
    public function confirm(string $purposeId, string $checkoutId, ?User $payer = null): PurposeAnswer
    {
        $chat = DoctorChat::query()->whereKey($purposeId)->lockForUpdate()->first() ?? throw new LogicException("basket {$checkoutId} is for a chat that is gone");
        if ($chat->checkout_id !== null) {
            return PurposeAnswer::Already;
        }
        if ($chat->status !== 'awaiting_payment') {
            return PurposeAnswer::TooLate;
        }
        $now = $this->clock->now();
        $chat->update(['status' => 'waiting', 'checkout_id' => $checkoutId, 'updated_at' => $now, 'sla_due_at' => $now->addHours($this->settings->int('doctor_chat.answer_hours'))]);
        $this->audit->audit('doctor_chat.paid', $chat, before: ['status' => 'awaiting_payment'], after: ['status' => 'waiting', 'checkout_id' => $checkoutId]);

        return PurposeAnswer::Given;
    }
}
