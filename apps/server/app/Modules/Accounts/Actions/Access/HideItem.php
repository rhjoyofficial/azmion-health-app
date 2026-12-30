<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Access;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Events\ItemHidden;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\AccessLock;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PaperOfPrescription;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SharingLists;
use Illuminate\Support\Facades\DB;

/**
 * Hides one item of a person the actor manages (plan-WP-08 decision 18): from everyone but the person and the family
 * managers, or from one adult of the family or one caregiver. No step-up: hiding only takes access away. The rule keeps
 * the item's id alone; whether that item exists is the owning module's question. For the paper of a prescription in the health records
 * the rule is written for the prescription.
 */
final class HideItem
{
    /** A technical limit, far over any real use: the sharing page and hiddenIds() read every rule of the person. */
    public const int MAX_RULES = 500;

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly AccessLock $lock,
        private readonly SharingLists $lists,
        private readonly CaregiverLinks $links,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** Returns the rule; the same item hidden again from the same user keeps the row it has. */
    public function handle(User $actor, string $personId, string $itemType, string $itemId, ?string $fromUserId = null): PrivacyRule
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);
        [$type, $itemId] = PaperOfPrescription::ruleFor($personId, HiddenItemType::from($itemType), $itemId);

        return DB::transaction(function () use ($actor, $personId, $type, $itemId, $fromUserId): PrivacyRule {
            $this->lock->person($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);

            $key = ['person_id' => $personId, 'item_type' => $type->value, 'item_id' => $itemId, 'hidden_from_user_id' => $fromUserId];
            $known = PrivacyRule::query()->where($key)->first();
            if ($known !== null) {
                return $known;
            }
            if ($fromUserId !== null && ! $this->couldSee($personId, $fromUserId)) {
                throw new AccountsProblem('hide_from_unknown', field: 'hidden_from_user_id');
            }
            if (PrivacyRule::query()->where('person_id', $personId)->count() >= self::MAX_RULES) {
                throw new AccountsProblem('hidden_list_full', 409);
            }

            $now = $this->clock->now();
            $rule = PrivacyRule::query()->create($key + ['created_at' => $now, 'updated_at' => $now]);
            $this->audit->audit('privacy_rule.hidden', $rule, after: $key);
            event(new ItemHidden($personId, $type->value, $itemId, $fromUserId));

            return $rule;
        }, 2);
    }

    /** Also somebody who is switched off: they may come back, and what is hidden today must be hidden then (decision 51). */
    private function couldSee(string $personId, string $userId): bool
    {
        return in_array($userId, array_column($this->lists->adults($personId), 'userId'), true)
            || $this->links->live()->where('person_id', $personId)->where('caregiver_user_id', $userId)
                ->whereIn('caregiver_user_id', Person::query()->present()->select('user_id')->whereNotNull('user_id'))->exists();
    }
}
