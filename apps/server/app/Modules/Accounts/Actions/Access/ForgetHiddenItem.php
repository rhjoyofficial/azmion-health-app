<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Access;

use App\Core\Audit\AuditLogger;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\HiddenItemType;

/**
 * The item is gone, so nothing is hidden any more (walk of WP-18a, L1): its lines leave "Privacy and sharing". For the module that
 * owns the item, in the transaction that ends it and under the lock of the person. Nobody sees more than before, so it asks for no
 * step-up and tells nobody.
 */
final class ForgetHiddenItem
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(string $personId, HiddenItemType $type, string $itemId): void
    {
        foreach (PrivacyRule::query()->where('person_id', $personId)->where('item_type', $type->value)->where('item_id', $itemId)->orderBy('id')->get() as $rule) {
            $rule->delete();
            $this->audit->audit('privacy_rule.removed', $rule, before: $rule->only(['person_id', 'item_type', 'item_id', 'hidden_from_user_id']), reason: 'item deleted');
        }
    }
}
