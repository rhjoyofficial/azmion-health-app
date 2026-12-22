<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Access;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Events\ItemShown;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\AccessLock;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows a hidden item again (plan-WP-08 decision 18): the rule goes, found only through its person (decision 40). More
 * people see health data afterwards, so it asks for a fresh step-up and waits for the cool-off (decision 46); hiding never
 * does.
 */
final class UnhideItem
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly AccessLock $lock,
        private readonly SensitiveAction $sensitive,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, string $personId, string $ruleId): void
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);
        $this->sensitive->check($actor);

        DB::transaction(function () use ($actor, $personId, $ruleId): void {
            $this->lock->person($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);

            $rule = Str::isUuid($ruleId) ? PrivacyRule::query()->where('person_id', $personId)->whereKey($ruleId)->first() : null;
            if ($rule === null) {
                throw new NotFoundHttpException;
            }
            $rule->delete();
            $this->audit->audit('privacy_rule.removed', $rule, before: $rule->only(['person_id', 'item_type', 'item_id', 'hidden_from_user_id']));
            event(new ItemShown($personId, (string) $rule->item_type, (string) $rule->item_id, $rule->hidden_from_user_id === null ? null : (string) $rule->hidden_from_user_id));
        }, 2);
    }
}
