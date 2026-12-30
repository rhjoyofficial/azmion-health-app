<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** The money of a day is spent: whoever may change the switches of the AI is told once a day for each kind of work (plan-WP-20 decision 10). */
final class BudgetNotice
{
    public const string KEY = 'staff.ai_budget_reached';

    private const string PERMISSION = 'ai.switches.change';

    public function __construct(private readonly Notifier $notifier, private readonly Clock $clock) {}

    public function reached(string $capability, string $vendorId): void
    {
        $day = DhakaTime::date($this->clock->now());
        $staff = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', self::PERMISSION))->pluck('u.id')->all();
        foreach (User::query()->whereKey($staff)->orderBy('id')->get() as $user) {
            // The task has ended already. A notice that fails is written down and changes nothing.
            rescue(function () use ($user, $vendorId, $day, $capability): void {
                try {
                    $this->notifier->notify($user, self::KEY, [], new NotificationLink('ai_vendor', $vendorId), once: self::KEY.":{$day}:{$capability}:{$user->id}");
                } catch (TemplateNotFound) {
                    // Not seeded yet.
                }
            });
        }
    }
}
