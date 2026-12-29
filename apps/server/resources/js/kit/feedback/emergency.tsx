// Emergency block 53:1282 and the emergency button (spec/06 section 0, BR-10): danger signs always
// show emergency help first. 999 is the national emergency number; it stays in Latin digits also on
// Bangla pages and with Bangla digits on (DR-15, R18: t() never touches digits written in the text).
// The block carries one short line in the other language (marked with its own lang), so a family
// member who reads only the other language still sees what to do. Works without sign-in.
import { Siren } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/kit/actions/button';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { EMERGENCY_TEL } from './emergency-number';

export { EMERGENCY_TEL };

export function EmergencyButton({
    block = false,
    className,
}: {
    block?: boolean;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <Button asChild variant="danger" block={block} className={className}>
            <a href={EMERGENCY_TEL}>
                <Icon icon={Siren} size="sm" className="size-5" />
                {t('feedback.emergency.button')}
            </a>
        </Button>
    );
}

/** 999 in one line, for a page that is about something else but may be met on the way to help. */
export function EmergencyLine({ className }: { className?: string }) {
    const { t } = useI18n();
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className={cn(
                'flex flex-wrap items-center gap-2 rounded-md border-[1.5px] border-border-danger bg-surface-danger-subtle px-3 py-2',
                className,
            )}
        >
            <p
                id={id}
                className="flex min-w-0 grow items-center gap-2 text-body-strong text-text-danger"
            >
                <Icon icon={Siren} className="shrink-0" />
                {t('feedback.emergency.title')}
            </p>
            <Button asChild variant="danger" className="grow">
                <a href={EMERGENCY_TEL}>{t('feedback.emergency.call')}</a>
            </Button>
        </section>
    );
}

export function EmergencyBlock({
    hospitalsHref,
    className,
}: {
    /** Where "Nearest hospitals" goes; the button is left out until a page exists. */
    hospitalsHref?: string;
    className?: string;
}) {
    const { t, locale } = useI18n();
    const headingId = useId();

    return (
        <section
            aria-labelledby={headingId}
            className={cn(
                'flex w-full flex-col gap-3 rounded-md border-[1.5px] border-border-danger bg-surface-danger-subtle p-4',
                className,
            )}
        >
            <div className="flex items-center gap-3">
                <Icon icon={Siren} className="size-7 text-text-danger" />
                <h2 id={headingId} className="text-h2 text-text-danger">
                    {t('feedback.emergency.title')}
                </h2>
            </div>
            <p className="text-body text-text-primary">
                {t('feedback.emergency.body')}
            </p>
            <p
                lang={locale === 'bn' ? 'en' : 'bn'}
                className="text-body text-text-primary"
            >
                {t('feedback.emergency.other_language')}
            </p>
            <Button asChild variant="danger" block>
                <a href={EMERGENCY_TEL}>{t('feedback.emergency.call')}</a>
            </Button>
            {hospitalsHref ? (
                <Button asChild variant="secondary" block>
                    <a href={hospitalsHref}>
                        {t('feedback.emergency.hospitals')}
                    </a>
                </Button>
            ) : null}
        </section>
    );
}
