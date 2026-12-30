<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open technical complaint raised by a patient about themself, due in 72 hours, not tied to a booking or
 * consult (consult_id is left NULL: its FK comes in 001100).
 *
 * @extends Factory<Complaint>
 */
final class ComplaintFactory extends Factory
{
    protected $model = Complaint::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'CMP-2026-'.fake()->unique()->numerify('######'),
            'person_id' => Person::factory(),
            'raised_by' => fn (array $attributes) => $attributes['person_id'] === null
                ? User::factory()
                : (Person::query()->whereKey($attributes['person_id'])->value('user_id') ?? User::factory()),
            'category' => 'technical',
            'consult_id' => null,
            'booking_id' => null,
            'description_enc' => 'The video froze twice during the call.',
            'status' => 'open',
            'assigned_to' => null,
            'due_at' => CarbonImmutable::now()->addHours(72),
        ];
    }

    /** Its first line, as filing writes it: the database asks for one at the commit (015025). */
    public function configure(): static
    {
        return $this->afterCreating(function (Complaint $complaint): void {
            self::line($complaint, null, 'open', $complaint->raised_by);
            $complaint->refresh();
        });
    }

    /** Closed with a resolution, on the way every complaint goes: answered by a staff login, then accepted. */
    public function closed(string $answer = 'Explained the network check; the patient was satisfied.'): static
    {
        return $this->afterCreating(function (Complaint $complaint) use ($answer): void {
            $staff = User::factory()->kind('staff')->create()->id;
            $complaint->update(['status' => 'resolved', 'resolution_enc' => $answer, 'resolved_at' => CarbonImmutable::now()]);
            self::line($complaint, 'open', 'resolved', $staff, ['answer'], $answer);
            $complaint->update(['status' => 'closed', 'closed_at' => CarbonImmutable::now()]);
            self::line($complaint, 'resolved', 'closed', $staff);
        });
    }

    /** @param  list<string>  $changed */
    public static function line(Complaint $complaint, ?string $from, string $to, string $by, array $changed = [], ?string $note = null, bool $forPerson = true): ComplaintEvent
    {
        return ComplaintEvent::query()->create([
            'complaint_id' => $complaint->id, 'from_status' => $from, 'to_status' => $to, 'by_user_id' => $by,
            'visible_to_patient' => $forPerson, 'at' => CarbonImmutable::now(), 'changed' => $changed, 'note_enc' => $note,
        ]);
    }
}
