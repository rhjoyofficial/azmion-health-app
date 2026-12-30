// The emergency line of the website (lead decision G3; BR-10, help first): the kit's own words and the
// call to 999, in the red strip of Figma WB-01, at every width, and the way to the hospitals (WB-11). No list
// of signs: that needs a doctor's word.
import { Link } from '@inertiajs/react';
import { Phone, Siren } from 'lucide-react';
import { buttonVariants } from '@/kit/actions/button';
import { EMERGENCY_TEL } from '@/kit/feedback/emergency-number';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { PAGE_EDGES } from './section';

export function EmergencyStrip({
    hospitalsHref,
}: {
    /** The emergency page of this language; left out on that page itself. */
    hospitalsHref?: string;
}) {
    const { t } = useI18n();

    return (
        <div className="bg-surface-danger-subtle">
            <div
                className={cn(
                    PAGE_EDGES,
                    'flex items-center justify-between gap-x-6 gap-y-3 py-4 max-md:flex-col max-md:items-stretch',
                )}
            >
                <p className="flex min-w-0 items-center gap-3 text-body-strong text-text-danger">
                    <Icon icon={Siren} />
                    <span className="min-w-0 break-words">
                        {t('feedback.emergency.title')}
                    </span>
                </p>
                <div className="flex shrink-0 gap-3 max-md:flex-col">
                    {hospitalsHref === undefined ? null : (
                        <Link
                            href={hospitalsHref}
                            className={buttonVariants({ variant: 'secondary' })}
                        >
                            {t('feedback.emergency.hospitals')}
                        </Link>
                    )}
                    <a
                        href={EMERGENCY_TEL}
                        className={cn(
                            buttonVariants({ variant: 'danger' }),
                            // 999 is always the first thing to press.
                            'max-md:order-first',
                        )}
                    >
                        <Icon icon={Phone} size="sm" />
                        {t('feedback.emergency.call')}
                    </a>
                </div>
            </div>
        </div>
    );
}
