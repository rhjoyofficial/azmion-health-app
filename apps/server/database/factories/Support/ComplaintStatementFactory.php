<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintStatement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a question to a doctor that waits for an answer, three days from now, without naming the visit.
 *
 * @extends Factory<ComplaintStatement>
 */
final class ComplaintStatementFactory extends Factory
{
    protected $model = ComplaintStatement::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'complaint_id' => Complaint::factory()->state(['about_doctor_id' => Doctor::factory()]),
            // The database asks for both: the doctor it is about, and somebody who reads its words (015025).
            'doctor_id' => fn (array $attributes) => Complaint::query()->whereKey($attributes['complaint_id'])->value('about_doctor_id'),
            'question_enc' => 'How do you tell a patient that a consult has to end early?',
            'names_visit' => false,
            'asked_by' => fn (): string => self::admin(),
            'asked_at' => CarbonImmutable::now(),
            'answer_by' => CarbonImmutable::now()->addDays(3),
        ];
    }

    private static function admin(): string
    {
        $user = User::factory()->kind('staff')->create();
        $role = Role::query()->where('code', 'ADM')->value('id') ?? Role::factory()->create(['key' => 'admin', 'code' => 'ADM', 'is_system' => true])->id;
        UserRole::factory()->create(['user_id' => $user->id, 'role_id' => $role]);

        return $user->id;
    }
}
