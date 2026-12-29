<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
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
            'complaint_id' => Complaint::factory(),
            'doctor_id' => Doctor::factory(),
            'question_enc' => 'How do you tell a patient that a consult has to end early?',
            'names_visit' => false,
            'asked_by' => User::factory()->kind('staff'),
            'asked_at' => CarbonImmutable::now(),
            'answer_by' => CarbonImmutable::now()->addDays(3),
        ];
    }
}
