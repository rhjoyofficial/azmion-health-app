<?php

declare(strict_types=1);

namespace App\Modules\Admin\Metrics;

use App\Core\Desk\CarefulRead;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Core\Time\Clock;
use App\Core\Ui\StaffHome;
use App\Models\User;
use Illuminate\Contracts\Container\Container;

/** The numbers and the desk of the first page (AD-04, AD-05; plan-WP-24 decisions 4 and 5). */
final readonly class ReadStaffHome implements StaffHome
{
    public const string RIGHT = 'admin.dashboard.read';

    public const string AGAIN = '/admin/metrics';

    public function __construct(private Container $app, private ReadTiles $tiles, private Clock $clock) {}

    public function for(User $staff): array
    {
        $mayRead = $staff->can(self::RIGHT);

        return [
            'asOf' => $this->clock->now()->toIso8601ZuluString(),
            ...($mayRead ? $this->tiles->for($staff) : ReadTiles::NONE),
            'desk' => $mayRead ? $this->desk($staff) : [],
            'againUrl' => $mayRead && $this->tiles->isAdmin($staff) ? self::AGAIN : null,
        ];
    }

    /** @return list<array<string, mixed>> what could not be read, then what is late, then the oldest */
    private function desk(User $staff): array
    {
        $lines = [];
        foreach ($this->app->tagged(DeskWork::TAG) as $work) {
            /** @var DeskWork $work */
            $asks = $work->linesFor($staff);
            foreach ($asks as $key => $ask) {
                [$isRead, $line] = CarefulRead::of($ask);
                if (! $isRead || $line instanceof DeskLine) {
                    $lines[] = ['key' => $key, 'isUnread' => ! $isRead, 'count' => $line?->count, 'hasMore' => $line->hasMore ?? false,
                        'since' => $line?->since->toIso8601ZuluString(), 'isDue' => $line->isDue ?? false, 'late' => $line->late ?? 0, 'url' => $line?->url];
                }
            }
        }
        usort($lines, static fn (array $a, array $b): int => [! $a['isUnread'], $a['late'] === 0, $a['since'], $a['key']] <=> [! $b['isUnread'], $b['late'] === 0, $b['since'], $b['key']]);

        return $lines;
    }
}
