<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\DangerSignCheck;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: a person answered the danger-sign questions before booking, ticked nothing, and went on to book.
 * The rule set row is written straight to `rule_sets` as a sample-mode draft: the Core RuleSetService owns real
 * versions, and a schema test needs only the row.
 *
 * @extends Factory<DangerSignCheck>
 */
final class DangerSignCheckFactory extends Factory
{
    protected $model = DangerSignCheck::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'checked_by_user_id' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'context' => 'booking',
            'rule_set_id' => fn (): string => self::sampleRuleSetId(),
            'ticked_sign_ids' => [],
            'outcome' => 'clear',
            'emergency_shown_at' => null,
            'continued_to' => 'booking',
        ];
    }

    /** A sign was ticked and the emergency screen was shown. */
    public function emergencyShown(): static
    {
        return $this->state(fn (array $attributes) => [
            'ticked_sign_ids' => [(string) Str::uuid7()],
            'outcome' => 'emergency_shown',
            'emergency_shown_at' => now(),
            'continued_to' => 'left',
        ]);
    }

    /** A draft danger_signs rule set (sample mode), the next free version number. */
    public static function sampleRuleSetId(): string
    {
        $id = (string) Str::uuid7();
        $version = (int) DB::table('rule_sets')->where('kind', 'danger_signs')->max('version_no') + 1;
        DB::table('rule_sets')->insert([
            'id' => $id,
            'kind' => 'danger_signs',
            'version_no' => $version,
            'status' => 'draft',
            'title' => 'Sample danger signs v'.$version,
            'change_note' => 'Sample data',
            'created_by' => SystemActor::ID,
            'sample_mode' => true,
        ]);

        return $id;
    }
}
