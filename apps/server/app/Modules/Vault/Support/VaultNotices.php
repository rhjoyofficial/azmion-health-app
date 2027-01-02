<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use Illuminate\Support\Facades\DB;

/**
 * The notices of the vault (plan-WP-18 decisions 41 and 49, NotificationTemplateSeeder::VAULT), sent once the change has
 * committed. In the app only, and without a value: whoever reads over a shoulder learns nothing.
 */
final class VaultNotices
{
    public const string WITHDRAWN = 'vault.report_withdrawn';

    public const string WITHDRAWN_DOCTOR = 'vault.report_withdrawn.doctor';

    public function __construct(
        private readonly Notifier $notifier,
        private readonly Families $families,
    ) {}

    /**
     * A lab took a report back (plan-WP-22 decision 17): never in silence. Written with the change, to who answers for the person (they see
     * hidden papers too) and to the doctors who have opened it.
     *
     * @param  list<string>  $doctorUserIds  their logins
     */
    public function reportWithdrawn(string $itemId, string $personId, array $doctorUserIds): void
    {
        $doctors = User::query()->whereIn('id', $doctorUserIds)->orderBy('id')->get()->all();
        foreach ([self::WITHDRAWN => $this->families->managersOfId($personId), self::WITHDRAWN_DOCTOR => $doctors] as $key => $users) {
            foreach ($users as $user) {
                if ($user->status !== 'erased') {
                    BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, $key, link: new NotificationLink('withdrawn_report', $itemId), personId: $personId,
                        channels: [NotifyChannel::InApp], once: "{$key}:{$itemId}:{$user->id}"));
                }
            }
        }
    }

    /** To the doctor of a new or longer share. */
    public function shareReceived(string $doctorId, string $personId): void
    {
        $this->afterCommit(fn (): array => array_values(User::query()
            ->where('id', DB::table('doctors')->where('id', $doctorId)->select('user_id'))->get()->all()), 'vault.share.received', $personId);
    }

    /** To everybody who answers for the person, whoever shared (CR-29: no PIN was asked). */
    public function shareStarted(string $personId): void
    {
        $this->afterCommit(fn (): array => $this->families->managersOfId($personId), 'vault.share.started', $personId);
    }

    /** @param  callable(): list<User>  $to */
    private function afterCommit(callable $to, string $key, string $personId): void
    {
        DB::afterCommit(function () use ($to, $key, $personId): void {
            foreach ($to() as $user) {
                if ($user->status !== 'erased') {
                    // The person stands in the row, so the erasure of that person finds the notice.
                    $this->notifier->notify($user, $key, link: new NotificationLink('vault_shares', $personId), personId: $personId, channels: [NotifyChannel::InApp]);
                }
            }
        });
    }
}
