<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Core\Time\Clock;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * A tick on the newest onboarding text, by the doctor. The text is made when none is there.
 *
 * @extends Factory<DoctorConsentRecord>
 */
final class DoctorConsentRecordFactory extends Factory
{
    protected $model = DoctorConsentRecord::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'consent_document_id' => fn (): string => (string) (DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)
                ->orderByDesc('version')->orderBy('locale')->value('id') ?? ConsentDocument::factory()->create(['key' => DoctorConsentStatus::DOCUMENT_KEY, 'audience' => 'doctor'])->id),
            'action' => 'given',
            'method' => 'in_app_tick',
            'given_by_user_id' => fn (array $attributes): mixed => DB::table('doctors')->where('id', $attributes['doctor_id'])->value('user_id'),
            'recorded_at' => fn () => app(Clock::class)->now(),
        ];
    }
}
