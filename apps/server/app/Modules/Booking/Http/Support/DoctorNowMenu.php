<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Directory\DoctorNow;
use App\Core\Ui\RecoveryCodeNotice;
use App\Models\User;
use Inertia\Inertia;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;
use Inertia\Support\Header;

/**
 * The shared prop `doctorNow`: the menu of a signed-in patient has the entry "a doctor now". It is there only while that is sold; every
 * other page has no such key. A page that asks for some of its props again keeps what it has, as the bell does (BellCount).
 *
 * A question that fails is reported and leaves the entry out: no page may fall over its menu.
 */
final class DoctorNowMenu implements ProvidesInertiaProperties
{
    public const string PROP = 'doctorNow';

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

    /** @return array{doctorNow?: true} */
    public function toInertiaProperties(RenderContext $context): array
    {
        $isPart = $context->request->header(Header::PARTIAL_COMPONENT) === $context->component;
        if ($isPart || ! $context->request->user() instanceof User || ! self::hasMenu($context->component)) {
            return [];
        }

        return rescue(static fn (): bool => app(DoctorNow::class)->isOffered(), false) ? [self::PROP => true] : [];
    }

    /** The pages with the frame of a signed-in page, less those of staff and doctors: `patient/...`, and `shared/<part>/patient...`. */
    private static function hasMenu(string $component): bool
    {
        return in_array($component, RecoveryCodeNotice::PAGES, true) && preg_match('#\Apatient/|\Ashared/[^/]+/patient#', $component) === 1;
    }
}
