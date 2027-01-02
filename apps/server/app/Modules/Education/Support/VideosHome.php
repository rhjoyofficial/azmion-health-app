<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomePart;

/** The way to the health videos, on the home page (PA-15, CR-11, WP-26): while they are switched on. */
final readonly class VideosHome implements HomePart
{
    public function __construct(private SettingsService $settings) {}

    public function for(HomeAsk $ask): array
    {
        return [self::WAYS => fn (): array => $ask->viewer->can(VideoKeys::WATCH) && $this->settings->bool('videos.enabled') ? ['videos' => '/app/videos'] : []];
    }
}
