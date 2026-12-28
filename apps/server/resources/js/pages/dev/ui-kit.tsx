// /dev/ui-kit (plan-WP-06 decision 29): every kit component in every state. The switches are plain
// links (no Wayfinder helper for /dev, R11); the server applies them to the real shared props.
import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import BasicsSection from './ui-kit/sections/basics';
import BookingFindSection from './ui-kit/sections/booking-find';
import BookingStepsSection from './ui-kit/sections/booking-steps';
import DataSection from './ui-kit/sections/data';
import DoctorsSection from './ui-kit/sections/doctors';
import FeedbackSection from './ui-kit/sections/feedback';
import FormsSection from './ui-kit/sections/forms';
import NavigationSection from './ui-kit/sections/navigation';
import PaymentsSection from './ui-kit/sections/payments';
import ScheduleSection from './ui-kit/sections/schedule';

type Switches = Record<
    'lang' | 'theme' | 'digits' | 'large' | 'low' | 'brand',
    string | null
>;

function href(switches: Switches, change: Partial<Switches>): string {
    const query = new URLSearchParams();

    for (const [key, value] of Object.entries({ ...switches, ...change })) {
        if (value) {
            query.set(key, value);
        }
    }

    const text = query.toString();

    return text ? `/dev/ui-kit?${text}` : '/dev/ui-kit';
}

function SwitchGroup({
    label,
    name,
    switches,
    options,
    current = switches[name],
}: {
    label: string;
    name: keyof Switches;
    switches: Switches;
    options: { value: string | null; label: string }[];
    /** The value in effect; default the switch in the URL. */
    current?: string | null;
}) {
    return (
        <div className="flex flex-col gap-1">
            <span className="text-caption text-text-secondary">{label}</span>
            <div className="flex gap-1">
                {options.map((option) => {
                    const active = current === option.value;

                    return (
                        <Link
                            key={option.label}
                            href={href(switches, { [name]: option.value })}
                            aria-current={active ? 'true' : undefined}
                            className={cn(
                                'rounded-sm px-2.5 py-1 text-label',
                                active
                                    ? 'bg-surface-primary text-text-on-primary'
                                    : 'bg-surface-sunken text-text-primary',
                            )}
                        >
                            {option.label}
                        </Link>
                    );
                })}
            </div>
        </div>
    );
}

function Section({
    id,
    title,
    children,
}: {
    id: string;
    title: string;
    children: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className="flex flex-col gap-2 rounded-lg bg-surface-card p-6 shadow-card"
        >
            <h2 id={id} className="text-h1 text-text-primary">
                {title}
            </h2>
            {children}
        </section>
    );
}

export default function UiKit({ switches }: { switches: Switches }) {
    const { t } = useI18n();
    // Language, theme and digits mark what the page really uses (the server settings), also
    // before any switch is followed (round 1 bug 2).
    const { prefs } = usePage().props;
    const theme =
        prefs.theme === 'dark'
            ? 'night'
            : prefs.theme === 'system'
              ? 'device'
              : 'light';

    return (
        <>
            <Head title={t('dev.gallery.title')} />
            <main
                id="main"
                className="mx-auto flex max-w-6xl flex-col gap-6 p-6"
            >
                <header className="flex flex-col gap-2">
                    <h1 className="text-title text-text-primary">
                        {t('dev.gallery.title')}
                    </h1>
                    <p className="text-body text-text-secondary">
                        {t('dev.gallery.intro')}
                    </p>
                </header>
                <nav
                    aria-label={t('dev.gallery.switches')}
                    className="flex flex-wrap gap-4 rounded-lg bg-surface-card p-4 shadow-card"
                >
                    <SwitchGroup
                        label={t('dev.switch.lang')}
                        name="lang"
                        switches={switches}
                        current={prefs.locale}
                        options={[
                            { value: 'bn', label: 'বাংলা' },
                            { value: 'en', label: 'English' },
                        ]}
                    />
                    <SwitchGroup
                        label={t('dev.switch.theme')}
                        name="theme"
                        switches={switches}
                        current={theme}
                        options={[
                            { value: 'light', label: t('common.theme.light') },
                            { value: 'night', label: t('common.theme.night') },
                            {
                                value: 'device',
                                label: t('common.theme.system'),
                            },
                        ]}
                    />
                    <SwitchGroup
                        label={t('dev.switch.digits')}
                        name="digits"
                        switches={switches}
                        current={prefs.digits}
                        options={[
                            { value: 'latin', label: t('dev.switch.latin') },
                            { value: 'bangla', label: t('dev.switch.bangla') },
                        ]}
                    />
                    <SwitchGroup
                        label={t('dev.switch.large')}
                        name="large"
                        switches={switches}
                        options={[
                            { value: null, label: t('dev.switch.off') },
                            { value: '1', label: t('dev.switch.on') },
                        ]}
                    />
                    <SwitchGroup
                        label={t('dev.switch.low')}
                        name="low"
                        switches={switches}
                        options={[
                            { value: null, label: t('dev.switch.off') },
                            { value: '1', label: t('dev.switch.on') },
                        ]}
                    />
                    <SwitchGroup
                        label={t('dev.switch.brand')}
                        name="brand"
                        switches={switches}
                        options={[
                            { value: null, label: t('dev.switch.design') },
                            { value: 'alt', label: t('dev.switch.alt') },
                        ]}
                    />
                </nav>
                <nav
                    aria-label={t('dev.gallery.layouts')}
                    className="flex flex-wrap gap-2"
                >
                    {['website', 'patient', 'console', 'admin', 'lite'].map(
                        (layout) => (
                            <Link
                                key={layout}
                                href={`/dev/ui-kit/layouts/${layout}`}
                                className="text-body text-text-link underline"
                            >
                                {layout}
                            </Link>
                        ),
                    )}
                </nav>
                <Section id="basics" title={t('dev.sections.basics')}>
                    <BasicsSection />
                </Section>
                <Section id="forms" title={t('dev.sections.forms')}>
                    <FormsSection />
                </Section>
                <Section id="feedback" title={t('dev.sections.feedback')}>
                    <FeedbackSection />
                </Section>
                <Section id="data" title={t('dev.sections.data')}>
                    <DataSection />
                </Section>
                <Section id="doctors" title={t('dev.sections.doctors')}>
                    <DoctorsSection />
                </Section>
                <Section
                    id="booking-find"
                    title={t('dev.sections.booking_find')}
                >
                    <BookingFindSection />
                </Section>
                <Section
                    id="booking-steps"
                    title={t('dev.sections.booking_steps')}
                >
                    <BookingStepsSection />
                </Section>
                <Section id="payments" title={t('dev.sections.payments')}>
                    <PaymentsSection />
                </Section>
                <Section id="navigation" title={t('dev.sections.navigation')}>
                    <NavigationSection />
                </Section>
                <Section id="schedule" title={t('dev.sections.schedule')}>
                    <ScheduleSection />
                </Section>
            </main>
        </>
    );
}
