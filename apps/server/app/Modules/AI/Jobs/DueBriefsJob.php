<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\Booking\Support\VisitFacts;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: consults that begin within `ai.brief_minutes_before` and that nobody asked the AI about yet (plan-WP-20 decision 11). */
final class DueBriefsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(VisitFacts $visits, ConsultFacts $consults, SettingsService $settings, Clock $clock): void
    {
        $now = $clock->now();
        foreach ($visits->comingBetween($now, $now->addMinutes($settings->int('ai.brief_minutes_before')))->chunk(self::AT_ONCE) as $some) {
            $facts = $consults->ofMany(array_values($some->all()));
            $asked = AiJob::query()->whereIn('consult_id', array_column($facts, 'id'))->where('kind', AiKind::PreVisitBrief->value)->pluck('consult_id')->flip();
            foreach ($facts as $bookingId => $consult) {
                if (! isset($asked[$consult['id']])) {
                    PrepareVisitJob::dispatch($bookingId);
                }
            }
        }
    }
}
