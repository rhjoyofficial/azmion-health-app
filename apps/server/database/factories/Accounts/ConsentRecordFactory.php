<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the person ticks a published document at sign-up.
 *
 * @extends Factory<ConsentRecord>
 */
final class ConsentRecordFactory extends Factory
{
    protected $model = ConsentRecord::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'given_by_user_id' => User::factory(),
            'method' => 'in_app_tick',
            'consent_document_id' => ConsentDocument::factory()->published(),
            'action' => 'given',
            'context' => 'signup',
            'recorded_at' => CarbonImmutable::now(),
        ];
    }
}
