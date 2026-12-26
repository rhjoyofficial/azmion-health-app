// Help in danger on the booking pages (BR-10, FR-NTF-07, FR-NTF-08): the thin line with 999 on top of
// every page before a booking, the helplines and the hospitals. Everything here is a plain link the
// phone itself opens, so a call works while our server or the line is down.
import { Link } from '@inertiajs/react';
import { Hospital, MapPin, Phone, Siren } from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { EMERGENCY_TEL, EmergencyButton } from '@/kit/feedback/emergency';
import { formatPhoneLocal } from '@/kit/forms/parse';
import { applyDigits } from '@/kit/i18n/format';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { HelpHospital, HelpLine } from '@/types/booking-pages';

const kinds = ['government', 'private', 'clinic'];

/** What the phone dials: digits and a leading plus, whatever the row holds. */
function telOf(number: string): string {
    return `tel:${number.replace(/[^\d+]/g, '')}`;
}

/** How a stored number stands on the page: the local form, in the digits of the page. 999 is always 999. */
function useShownNumber(): (number: string) => string {
    const { digits } = usePrefs();

    return (number) =>
        number.trim() === '999'
            ? '999'
            : applyDigits(formatPhoneLocal(number), digits);
}

/** The map of the phone at the hospital. Only the place of the hospital goes there, never whose page this is. */
function mapOf(hospital: HelpHospital): string | null {
    return hospital.lat === null || hospital.lng === null
        ? null
        : `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${hospital.lat},${hospital.lng}`)}`;
}

/** 999 and the emergency page in one line, above everything else of a page. */
export function DangerLine({
    emergencyUrl,
    className,
}: {
    emergencyUrl: string;
    className?: string;
}) {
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
                {t('booking_find.danger_line.title')}
            </p>
            <Button
                asChild
                variant="danger"
                className={cn(wrapButton, 'grow sm:grow-0')}
            >
                <a href={EMERGENCY_TEL}>{t('booking_find.danger_line.call')}</a>
            </Button>
            <Button
                asChild
                variant="secondary"
                className={cn(wrapButton, 'grow sm:grow-0')}
            >
                <Link href={emergencyUrl}>
                    {t('booking_find.danger_line.help')}
                </Link>
            </Button>
        </section>
    );
}

/** 999, and the helplines where the page has them, for a window that covers the page: `sessionWindow` of AuthWorkArea. */
export function HelpInWindow({ lines = [] }: { lines?: HelpLine[] }) {
    return (
        <div className="flex flex-col gap-3">
            <EmergencyButton block className={wrapButton} />
            {/* The list has 999 too; here it stands on the button already, and the window is small. */}
            <Helplines
                lines={lines.filter((line) => line.number.trim() !== '999')}
            />
        </div>
    );
}

function HelpCard({ title, children }: { title: string; children: ReactNode }) {
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className="flex flex-col gap-2 rounded-md border border-border-default bg-surface-card p-4"
        >
            <h2 id={id} className="text-h2 break-words text-text-primary">
                {title}
            </h2>
            {children}
        </section>
    );
}

export function Helplines({ lines }: { lines: HelpLine[] }) {
    const { t, locale } = useI18n();
    const shown = useShownNumber();

    if (lines.length === 0) {
        return null;
    }

    return (
        <HelpCard title={t('booking_find.help.helplines')}>
            <ul className="divide-y divide-border-default">
                {lines.map((line) => {
                    const name = locale === 'bn' ? line.nameBn : line.nameEn;

                    return (
                        <li key={line.id}>
                            <a
                                href={telOf(line.number)}
                                className="flex min-h-touch items-center gap-3 rounded-sm py-2 hover:bg-surface-sunken"
                            >
                                <Icon
                                    icon={Phone}
                                    className="shrink-0 text-text-link"
                                />
                                <span className="min-w-0 flex-1 break-words">
                                    <span className="block text-body-strong text-text-primary">
                                        {name}
                                    </span>
                                    {line.available ? (
                                        <span className="block text-caption text-text-secondary">
                                            {line.available}
                                        </span>
                                    ) : null}
                                </span>
                                <span className="shrink-0 text-body-strong text-text-link">
                                    {shown(line.number)}
                                </span>
                            </a>
                        </li>
                    );
                })}
            </ul>
        </HelpCard>
    );
}

export function Hospitals({
    hospitals,
    place,
}: {
    hospitals: HelpHospital[];
    /** The name of the place that is shown; null = no place is known, so nothing is said about it. */
    place: string | null;
}) {
    const { t, locale } = useI18n();
    const shown = useShownNumber();

    return (
        <HelpCard
            title={
                place === null
                    ? t('booking_find.help.hospitals')
                    : t('booking_find.help.hospitals_of', { place })
            }
        >
            {hospitals.length === 0 ? (
                <p className="text-body text-text-primary">
                    {t(
                        place === null
                            ? 'booking_find.help.pick_place'
                            : 'booking_find.help.no_hospitals',
                    )}
                </p>
            ) : (
                <ul className="divide-y divide-border-default">
                    {hospitals.map((hospital) => {
                        const name =
                            locale === 'bn' ? hospital.nameBn : hospital.nameEn;
                        const map = mapOf(hospital);

                        return (
                            <li
                                key={hospital.id}
                                className="flex flex-col gap-2 py-3"
                            >
                                <div className="flex items-start gap-3">
                                    <Icon
                                        icon={Hospital}
                                        className="mt-0.5 shrink-0 text-text-link"
                                    />
                                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                                        <h3 className="text-body-strong break-words text-text-primary">
                                            {name}
                                        </h3>
                                        <p className="text-caption break-words text-text-secondary">
                                            {[
                                                kinds.includes(hospital.kind)
                                                    ? t(
                                                          `booking_find.help.kind.${hospital.kind}`,
                                                      )
                                                    : null,
                                                hospital.address,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                        {hospital.hasEmergency ? (
                                            <Badge
                                                tone="danger"
                                                className="self-start"
                                            >
                                                {t(
                                                    'booking_find.help.emergency_room',
                                                )}
                                            </Badge>
                                        ) : null}
                                    </div>
                                </div>
                                {hospital.phone !== null || map !== null ? (
                                    <div className="flex flex-wrap gap-2">
                                        {hospital.phone !== null ? (
                                            <Button
                                                asChild
                                                variant="secondary"
                                                className={wrapButton}
                                            >
                                                <a
                                                    href={telOf(hospital.phone)}
                                                    aria-label={`${t('booking_find.help.call_of', { name })}, ${shown(hospital.phone)}`}
                                                >
                                                    <Icon
                                                        icon={Phone}
                                                        size="sm"
                                                    />
                                                    {shown(hospital.phone)}
                                                </a>
                                            </Button>
                                        ) : null}
                                        {map !== null ? (
                                            <Button
                                                asChild
                                                variant="secondary"
                                                className={wrapButton}
                                            >
                                                <a
                                                    href={map}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    aria-label={t(
                                                        'booking_find.help.map_of',
                                                        { name },
                                                    )}
                                                >
                                                    <Icon
                                                        icon={MapPin}
                                                        size="sm"
                                                    />
                                                    {t('booking_find.help.map')}
                                                </a>
                                            </Button>
                                        ) : null}
                                    </div>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            )}
        </HelpCard>
    );
}
