<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Ui\AskedAgain;
use App\Core\Ui\RecoveryCodeNotice;
use App\Models\User;
use App\Modules\Support\Support\SupportPermissions;
use Inertia\Inertia;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;

/**
 * The shared prop `unreadNotices`: the number on the bell of a signed-in page (plan-WP-15 decision 16). It is there only while
 * something is unread; every other page has no such key, and the public website never. A page that asks for some of its props again
 * gets it only when it names it, and then also a 0, because the old number would stay otherwise.
 *
 * A count that fails is reported and leaves the number out: no page may fall over its bell.
 */
final class BellCount implements ProvidesInertiaProperties
{
    public const string PROP = 'unreadNotices';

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

    /** @return array{unreadNotices?: int} */
    public function toInertiaProperties(RenderContext $context): array
    {
        $reader = $context->request->user();
        $isNamed = AskedAgain::names($context, self::PROP);
        // The pages with the frame of a signed-in page are the ones that draw a bell.
        if (! $reader instanceof User || ! in_array($context->component, RecoveryCodeNotice::PAGES, true) || $isNamed === false) {
            return [];
        }

        $count = rescue(fn (): int => $reader->can(SupportPermissions::NOTICES) ? app(UnreadNotices::class)->count($reader) : 0, 0);

        return $count === 0 && $isNamed === null ? [] : [self::PROP => $count];
    }
}
