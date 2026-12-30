// WB-11, who to call and where to go (plan-WP-15 decision 33): 999 first, from the page itself, then the helplines and the hospitals of one
// place. Everything is a plain link that the phone opens, so a call works while our server or the line is down.
import { router } from '@inertiajs/react';
import { MapPin, Phone } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { formatPhoneLocal } from '@/kit/forms/parse';
import { Select } from '@/kit/forms/select';
import { applyDigits } from '@/kit/i18n/format';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { ContentPage } from '@/site/content-page';
import { EmergencyStrip } from '@/site/emergency-strip';
import { Band, PageHeader } from '@/site/section';
import type { SiteEmergencyPageProps, SiteHospital } from '@/types/site-pages';

/** The numbers of a list; 999 stands on the button above it. */
const isOther = (number: string) => number.trim() !== '999';

function CallLink({ number }: { number: string }) {
    const { digits } = usePrefs();

    return (
        <a
            href={`tel:${number.replace(/[^\d+]/g, '')}`}
            className="inline-flex min-h-touch items-center gap-2 text-body-strong whitespace-nowrap text-text-link underline underline-offset-4"
        >
            <Icon icon={Phone} size="sm" />
            {applyDigits(formatPhoneLocal(number), digits)}
        </a>
    );
}

function Row({ children }: { children: ReactNode }) {
    return (
        <li className="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 border-b border-border-default py-3 last:border-b-0">
            {children}
        </li>
    );
}

export default function Emergency({
    site,
    seo,
    helplines,
    hospitals,
    districts,
    upazilas,
    district,
    upazila,
}: SiteEmergencyPageProps) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const others = helplines.filter(({ number }) => isOther(number));

    // What is on the page stays when the line is down.
    const show = (place: { district: string } | { upazila: string }) =>
        router.get(window.location.pathname, place, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => {
                setBusy(true);
                setFailed(false);
            },
            onFinish: () => setBusy(false),
            onHttpException: () => {
                setFailed(true);

                return false;
            },
            onNetworkError: () => {
                setFailed(true);

                return false;
            },
        });

    return (
        <ContentPage site={site} seo={seo}>
            <EmergencyStrip />
            <Band className="flex flex-col gap-8 pt-10 max-md:gap-6 max-md:pt-6">
                <PageHeader
                    title={t('site.emergency.title')}
                    summary={t('site.emergency.lead')}
                />
                <div className="grid items-start gap-10 lg:grid-cols-2">
                    <section className="flex min-w-0 flex-col gap-4">
                        <h2 className="text-h1 text-text-primary">
                            {t('feedback.emergency.hospitals')}
                        </h2>
                        <div className="grid min-w-0 gap-4 sm:grid-cols-2">
                            <FormField label={t('site.emergency.district')}>
                                {(control) => (
                                    <Select
                                        {...control}
                                        value={district ?? ''}
                                        disabled={busy}
                                        options={districts.map(
                                            ({ id, name }) => ({
                                                value: id,
                                                label: name,
                                            }),
                                        )}
                                        onChange={(event) =>
                                            show({
                                                district: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField label={t('site.emergency.upazila')}>
                                {(control) => (
                                    <Select
                                        {...control}
                                        value={upazila ?? ''}
                                        disabled={busy || upazilas.length === 0}
                                        options={upazilas.map(
                                            ({ id, name }) => ({
                                                value: id,
                                                label: name,
                                            }),
                                        )}
                                        onChange={(event) =>
                                            show({
                                                upazila: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                        </div>
                        {failed ? (
                            <Alert
                                tone="danger"
                                announce
                                title={t('site.emergency.failed')}
                            />
                        ) : null}
                        <div role="status">
                            {hospitals === null || hospitals.length === 0 ? (
                                <p className="text-body text-text-secondary">
                                    {t(
                                        hospitals === null
                                            ? 'site.emergency.pick'
                                            : 'site.emergency.none',
                                    )}
                                </p>
                            ) : (
                                <ul>
                                    {hospitals.map((one, place) => (
                                        <HospitalRow key={place} one={one} />
                                    ))}
                                </ul>
                            )}
                        </div>
                    </section>
                    {others.length === 0 ? null : (
                        <section className="flex min-w-0 flex-col gap-4">
                            <h2 className="text-h1 text-text-primary">
                                {t('site.emergency.helplines')}
                            </h2>
                            <ul>
                                {others.map((line, place) => (
                                    <Row key={place}>
                                        <span className="min-w-0 break-words">
                                            <span className="block text-body-strong text-text-primary">
                                                {line.name}
                                            </span>
                                            {line.available === null ? null : (
                                                <span className="block text-caption-regular text-text-secondary">
                                                    {line.available}
                                                </span>
                                            )}
                                        </span>
                                        <CallLink number={line.number} />
                                    </Row>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>
            </Band>
        </ContentPage>
    );
}

function HospitalRow({ one }: { one: SiteHospital }) {
    const { t } = useI18n();

    return (
        <Row>
            <span className="min-w-0 break-words">
                <span className="block text-body-strong text-text-primary">
                    {one.name}
                </span>
                {one.address === null ? null : (
                    <span className="block text-body text-text-secondary">
                        {one.address}
                    </span>
                )}
                {one.hasEmergency ? (
                    <span className="block text-label text-text-success">
                        {t('site.emergency.open_room')}
                    </span>
                ) : null}
            </span>
            <span className="flex flex-wrap gap-x-6">
                {one.phone === null ? null : <CallLink number={one.phone} />}
                {one.lat === null || one.lng === null ? null : (
                    // Only the place of the hospital goes there.
                    <a
                        href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${one.lat},${one.lng}`)}`}
                        rel="noreferrer"
                        className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline underline-offset-4"
                    >
                        <Icon icon={MapPin} size="sm" />
                        {t('site.emergency.map')}
                    </a>
                )}
            </span>
        </Row>
    );
}
