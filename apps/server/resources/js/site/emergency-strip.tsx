// The emergency line of the website (lead decision G3; BR-10, help first): the kit's own words and the
// call to 999, in the red strip of Figma WB-01, at every width. No list of signs and no page of
// hospitals: those need a doctor's word (WP-15).
import { Phone, Siren } from 'lucide-react';
import { buttonVariants } from '@/kit/actions/button';
import { EMERGENCY_TEL } from '@/kit/feedback/emergency-number';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { PAGE_EDGES } from './section';

export function EmergencyStrip() {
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
                <a
                    href={EMERGENCY_TEL}
                    className={buttonVariants({ variant: 'danger' })}
                >
                    <Icon icon={Phone} size="sm" />
                    {t('feedback.emergency.call')}
                </a>
            </div>
        </div>
    );
}
