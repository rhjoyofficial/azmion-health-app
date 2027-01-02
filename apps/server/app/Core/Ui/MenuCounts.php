<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Models\User;
use Illuminate\Routing\Route;
use Inertia\Inertia;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;

/**
 * The shared prop `menuCounts` of the admin and the console pages: the numbers of WaitingWork that stand in the menu. The prop is there only while
 * something waits; every other page has no such key. A provider and not a closure, because a closure always leaves its key. A page that asks
 * again gets the numbers only when it names them, and then also none at all.
 */
final class MenuCounts implements ProvidesInertiaProperties
{
    public const string PROP = 'menuCounts';

    /** Once per response factory, as RecoveryCodeNotice::share(). */
    public static function share(): void
    {
        foreach (Inertia::getShared() as $shared) {
            if ($shared instanceof self) {
                return;
            }
        }

        Inertia::share(new self);
    }

    /** @return array{menuCounts?: array<string, int>|object} */
    public function toInertiaProperties(RenderContext $context): array
    {
        $staff = $context->request->user();
        $isNamed = AskedAgain::names($context, self::PROP);
        if (! $staff instanceof User || $isNamed === false || ! self::hasCounts($context->request->route())) {
            return [];
        }

        $counts = [];
        foreach (app()->tagged(WaitingWork::TAG) as $work) {
            /** @var WaitingWork $work */
            $counts += array_filter($work->waitingFor($staff), static fn (int $count): bool => $count > 0);
        }

        return $counts === [] && $isNamed === null ? [] : [self::PROP => $counts === [] ? (object) [] : $counts];
    }

    /** The doors of the pages people work on; a page of a patient has no numbers in its menu. */
    private static function hasCounts(mixed $route): bool
    {
        return $route instanceof Route && array_intersect(['surface:admin', 'surface:console'], $route->gatherMiddleware()) !== [];
    }
}
