// What stands above every field in which somebody can write to us (plan-WP-15 decision 22): we are no emergency service, 999, and when
// we read. With a danger word in what was written it is the red block. It never says that somebody of ours was told.
import { Siren } from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { EMERGENCY_TEL, EmergencyBlock } from '@/kit/feedback/emergency';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { formatPhoneLocal } from '@/kit/forms/parse';
import { applyDigits } from '@/kit/i18n/format';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { NotAnEmergencyService } from '@/types/support-pages';

/** What the phone dials: digits and a leading plus, whatever the row holds. */
const telOf = (number: string) => `tel:${number.replace(/[^\d+]/g, '')}`;

export function NotEmergency({
    hours,
    isOpen,
    phone,
    help,
    isDanger = false,
    hospitalsHref,
}: NotAnEmergencyService & {
    isDanger?: boolean;
    /** The page with the hospitals, where there is one. */
    hospitalsHref?: string;
}) {
    const { t, locale } = useI18n();
    const { digits } = usePrefs();
    const id = useId();
    const block = useFocusOnNews(isDanger ? 'danger' : null);
    const reading = (
        <>
            {t('support.not_emergency.hours', {
                from: applyDigits(hours.from, digits),
                to: applyDigits(hours.to, digits),
            })}{' '}
            {isOpen ? null : t('support.not_emergency.closed')}
        </>
    );
    const helplines =
        help.helplines.length === 0 ? null : (
            <section
                aria-labelledby={`${id}-lines`}
                className="flex flex-col gap-1"
            >
                <h2
                    id={`${id}-lines`}
                    className="text-body-strong text-text-primary"
                >
                    {t('support.helplines')}
                </h2>
                <ul className="flex flex-col">
                    {help.helplines.map((line) => (
                        <li key={line.id}>
                            <PhoneLink number={line.number}>
                                {locale === 'bn' ? line.nameBn : line.nameEn}
                            </PhoneLink>
                        </li>
                    ))}
                </ul>
            </section>
        );

    if (isDanger) {
        return (
            <div
                ref={block}
                tabIndex={-1}
                className="flex scroll-mt-24 flex-col gap-3 outline-none"
            >
                <EmergencyBlock hospitalsHref={hospitalsHref} />
                <p className="text-body-strong text-text-primary">
                    {t('support.danger.after')}
                </p>
                <p className="text-body text-text-secondary">{reading}</p>
                {helplines}
            </div>
        );
    }

    return (
        <section
            aria-labelledby={id}
            className="flex flex-col gap-2 rounded-md border-[1.5px] border-border-danger bg-surface-danger-subtle p-4"
        >
            <h2
                id={id}
                className="flex items-start gap-2 text-body-strong text-text-danger"
            >
                <Icon icon={Siren} className="mt-0.5 shrink-0" />
                {t('support.not_emergency.title')}
            </h2>
            <p className="text-body text-text-primary">{reading}</p>
            {phone === null ? null : (
                <PhoneLink number={phone}>
                    {t('support.not_emergency.phone')}
                </PhoneLink>
            )}
            <Button
                asChild
                variant="danger"
                className="self-start max-sm:w-full"
            >
                <a href={EMERGENCY_TEL}>{t('feedback.emergency.call')}</a>
            </Button>
        </section>
    );
}

function PhoneLink({
    number,
    children,
}: {
    number: string;
    children: ReactNode;
}) {
    const { digits } = usePrefs();

    return (
        <a
            href={telOf(number)}
            className="inline-flex min-h-touch flex-wrap items-center gap-x-2 py-1 text-body text-text-primary"
        >
            <span className="min-w-0 break-words">{children}</span>
            <span className="text-body-strong whitespace-nowrap text-text-link underline underline-offset-4">
                {number.trim() === '999'
                    ? '999'
                    : applyDigits(formatPhoneLocal(number), digits)}
            </span>
        </a>
    );
}
