<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Modules\Prescriptions\Models\IngredientDecision;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;

/** The first of two people asks: a new content, another name, a name off the list, a group (plan-WP-17 decision 10). Nothing changes yet. */
final class AskAboutContent
{
    public const array KINDS = ['new_content', 'other_name', 'take_off', 'group_add', 'group_end'];

    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** @param  'new_content'|'other_name'|'take_off'|'group_add'|'group_end'  $kind */
    public function handle(User $by, string $kind, ?string $name, ?string $ingredientId, ?string $group, string $reason, string $source): IngredientDecision
    {
        $name = $name === null ? null : self::plain($name);
        $group = $group === null ? null : self::plain($group);

        return DB::transaction(function () use ($by, $kind, $name, $ingredientId, $group, $reason, $source): IngredientDecision {
            $same = IngredientDecision::query()->where('kind', $kind)->whereNull('answer')->where('name', $name)->where('ingredient_id', $ingredientId)->where('group_name', $group)->first();
            if ($same !== null) {
                return $same;
            }
            $now = $this->clock->now();
            $row = IngredientDecision::query()->create([
                'kind' => $kind, 'name' => $name, 'ingredient_id' => $ingredientId, 'group_name' => $group, 'reason' => $reason, 'source' => $source,
                // The second person must see it: this name holds one that the law forbids.
                'holds_forbidden_name' => $name !== null && DB::scalar('SELECT rx_forbidden_in(?)', [$name]) !== null,
                'asked_by' => $by->id, 'asked_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('content.asked', $row, after: ['kind' => $kind, 'name' => $name, 'group_name' => $group], reason: $reason);

            return $row;
        });
    }

    public static function plain(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
