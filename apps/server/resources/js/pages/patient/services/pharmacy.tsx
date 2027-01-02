// PA-62: medicines of a prescription for a pharmacy. The place stands in the address, so the server says who brings medicines there; which
// medicines go, the address and the yes are chosen here. Nothing is ticked beforehand but the medicines themselves.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { ConsentTextBlock, useConsentTicks } from '@/kit/accounts/consent-text';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import type { PharmacyOrderPage } from '@/types/service-pages';

export default function PharmacyOrder(props: PharmacyOrderPage) {
    const { t, digits } = useI18n();
    const errors = usePage().props.errors as Record<string, string>;
    const visit = useBookingVisit();
    const nextPage = useNextPage();
    const title = t('services.pharmacy.title');
    const [districtId, setDistrictId] = useState(
        () =>
            props.places.upazilas.find((one) => one.id === props.upazilaId)
                ?.districtId ?? '',
    );
    const [left, setLeft] = useState<string[]>([]);
    const [partner, setPartner] = useState<string | null>(null);
    const [address, setAddress] = useState('');
    const { ticks, setTick } = useConsentTicks(
        props.text === null ? [] : [props.text],
    );
    const chosen = props.medicines.filter((one) => !left.includes(one.id));
    const partnerId =
        (props.pharmacies ?? []).find((one) => one.id === partner)?.id ?? null;
    const isAgreed = props.text !== null && ticks[props.text.key] === true;
    const isReady =
        chosen.length > 0 &&
        partnerId !== null &&
        address.trim().length >= 5 &&
        isAgreed;

    const send = () => {
        if (visit.busy || !isReady || props.text === null) {
            return;
        }

        router.post(
            props.url,
            {
                version_id: props.versionId,
                partner_id: partnerId,
                item_ids: chosen.map((one) => one.id),
                upazila_id: props.upazilaId,
                address,
                agree: isAgreed,
                text_version: props.text.version,
                text_locale: props.text.locale,
                form_id: props.formId,
            },
            nextPage(visit.options({ preserveState: true })),
        );
    };
    const refused = [
        ...new Set(
            Object.entries(errors ?? {})
                .filter(([field]) => field !== 'address')
                .map(([, words]) => words),
        ),
    ];

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="prescriptions"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {props.deliveredOn === null ? null : (
                    <Alert
                        tone="info"
                        title={t('services.pharmacy.delivered_before', {
                            date: formatDate(props.deliveredOn, { digits }),
                        })}
                    />
                )}
                {props.whyNot === null ? (
                    <>
                        <AccountCard>
                            <h2 className="text-h2 text-text-primary">
                                {t('services.pharmacy.which')}
                            </h2>
                            <p className="text-body text-text-secondary">
                                {t('services.pharmacy.which_hint')}
                            </p>
                            <div
                                role="group"
                                aria-label={t('services.pharmacy.which')}
                                className="flex flex-col"
                            >
                                {props.medicines.map((one) => (
                                    <Checkbox
                                        key={one.id}
                                        label={one.name}
                                        hint={one.dose}
                                        checked={!left.includes(one.id)}
                                        onCheckedChange={(on) =>
                                            setLeft((before) =>
                                                on === true
                                                    ? before.filter(
                                                          (id) => id !== one.id,
                                                      )
                                                    : [...before, one.id],
                                            )
                                        }
                                    />
                                ))}
                            </div>
                        </AccountCard>
                        <AccountCard>
                            <FormField label={t('services.lab.district')}>
                                {(control) => (
                                    <Select
                                        {...control}
                                        value={districtId}
                                        placeholder={t('services.lab.choose')}
                                        options={props.places.districts.map(
                                            (one) => ({
                                                value: one.id,
                                                label: one.name,
                                            }),
                                        )}
                                        onChange={(event) =>
                                            setDistrictId(event.target.value)
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField label={t('services.lab.upazila')}>
                                {(control) => (
                                    <Select
                                        {...control}
                                        value={
                                            props.places.upazilas.some(
                                                (one) =>
                                                    one.id ===
                                                        props.upazilaId &&
                                                    one.districtId ===
                                                        districtId,
                                            )
                                                ? (props.upazilaId ?? '')
                                                : ''
                                        }
                                        placeholder={t('services.lab.choose')}
                                        options={props.places.upazilas
                                            .filter(
                                                (one) =>
                                                    one.districtId ===
                                                    districtId,
                                            )
                                            .map((one) => ({
                                                value: one.id,
                                                label: one.name,
                                            }))}
                                        onChange={(event) =>
                                            router.get(
                                                props.url,
                                                {
                                                    upazila: event.target.value,
                                                },
                                                {
                                                    preserveState: true,
                                                    preserveScroll: true,
                                                    replace: true,
                                                },
                                            )
                                        }
                                    />
                                )}
                            </FormField>
                            {props.pharmacies === null ? null : props.pharmacies
                                  .length === 0 ? (
                                <StateBlock
                                    kind="empty"
                                    title={t('services.pharmacy.none')}
                                    message={t('services.pharmacy.none_hint')}
                                />
                            ) : (
                                <>
                                    <RadioGroup
                                        label={t('services.pharmacy.whom')}
                                        value={partnerId}
                                        required
                                        options={props.pharmacies.map(
                                            (one) => ({
                                                value: one.id,
                                                label: one.name,
                                                hint: one.address ?? undefined,
                                            }),
                                        )}
                                        onChange={setPartner}
                                    />
                                    <FormField
                                        label={t('services.lab.address')}
                                        error={errors?.address}
                                        required
                                    >
                                        {(control) => (
                                            <TextInput
                                                {...control}
                                                value={address}
                                                maxLength={300}
                                                autoComplete="street-address"
                                                onChange={(event) =>
                                                    setAddress(
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        )}
                                    </FormField>
                                </>
                            )}
                        </AccountCard>
                        {props.text === null ? null : (
                            <ConsentTextBlock
                                text={props.text}
                                checked={isAgreed}
                                onCheckedChange={(on) =>
                                    props.text === null
                                        ? undefined
                                        : setTick(props.text, on)
                                }
                                error={errors?.agree}
                            />
                        )}
                        <div role="alert" className="empty:hidden">
                            {refused.map((words) => (
                                <Alert
                                    key={words}
                                    tone="warning"
                                    title={words}
                                />
                            ))}
                            {visit.failure === null ? null : (
                                <Alert
                                    tone="danger"
                                    title={t('services.lab.failed')}
                                />
                            )}
                        </div>
                        <p className="text-body text-text-secondary">
                            {t('services.pharmacy.next')}
                        </p>
                        <Button
                            block
                            className={wrapButton}
                            disabled={!isReady}
                            loading={visit.busy}
                            onClick={send}
                        >
                            {t('services.pharmacy.send')}
                        </Button>
                    </>
                ) : (
                    <StateBlock
                        kind="empty"
                        title={t(`services.pharmacy.not.${props.whyNot}`)}
                        message={t(
                            `services.pharmacy.not.${props.whyNot}_hint`,
                        )}
                    />
                )}
                {props.orderUrl === null ? null : (
                    <Button asChild className={`${wrapButton} self-start`}>
                        <Link href={props.orderUrl}>
                            {t('services.pharmacy.to_order')}
                        </Link>
                    </Button>
                )}
                <Button
                    asChild
                    variant="secondary"
                    className={`${wrapButton} self-start`}
                >
                    <Link href={props.paperUrl}>
                        {t('services.pharmacy.back')}
                    </Link>
                </Button>
            </div>
        </AuthWorkArea>
    );
}
