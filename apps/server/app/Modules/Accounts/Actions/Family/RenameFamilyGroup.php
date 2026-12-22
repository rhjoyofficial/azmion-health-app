<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The holder renames the group, 1 to 60 (plan-WP-08 decision 11). No route of the plan calls it yet. */
final class RenameFamilyGroup
{
    public function __construct(
        private readonly Families $families,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $groupId, string $name): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > CreateFamilyGroup::NAME_MAX) {
            throw new InvalidArgumentException('a family name is 1 to 60 letters');
        }

        DB::transaction(function () use ($actor, $groupId, $name): void {
            $this->families->holder($actor, $groupId);
            $group = $this->families->lock($groupId);
            if ($group->name === $name) {
                return;
            }
            $before = $group->name;
            $group->forceFill(['name' => $name, 'updated_at' => $this->clock->now()])->save();
            $this->audit->audit('family_group.renamed', $group, before: ['name' => $before], after: ['name' => $name]);
        }, 2);
    }
}
