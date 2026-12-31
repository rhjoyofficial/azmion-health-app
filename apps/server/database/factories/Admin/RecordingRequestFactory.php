<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Models\User;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Models\Recording;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a patient's new request for a copy of a fresh recording. States: approved (by a staff login),
 * delivered (as a stream link), closed.
 *
 * @extends Factory<RecordingRequest>
 */
final class RecordingRequestFactory extends Factory
{
    protected $model = RecordingRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'recording_id' => Recording::factory(),
            'requested_by' => User::factory(),
            'requester_kind' => 'patient',
            'reason_enc' => 'I want to listen to the doctor advice again',
            'status' => 'requested',
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'approved',
            'approved_by' => User::factory()->kind('staff'),
            'decision_reason' => 'Own consult',
        ]);
    }

    public function delivered(): static
    {
        return $this->approved()->state(fn (array $attributes) => [
            'status' => 'delivered',
            'delivery_method' => 'stream_link',
            'delivered_at' => CarbonImmutable::now(),
            'delivered_by' => User::factory()->kind('staff'),
        ]);
    }

    public function closed(): static
    {
        return $this->delivered()->state(fn (array $attributes) => [
            'status' => 'closed',
            'closed_at' => CarbonImmutable::now(),
        ]);
    }
}
