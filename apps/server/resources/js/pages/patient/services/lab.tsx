// PA-65: tests at a lab. Place, lab and kind stand in the address, so the server says what is on offer; the tests, the address and the
// time are chosen here and go with the order. The sum that is shown is sent too: at another price the server orders nothing.
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { MoneyText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { formatDate, formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import type { LabOrderPage } from '@/types/service-pages';

export default function LabOrder(props: LabOrderPage) {
    const { t, locale, digits, grouping } = useI18n();
    const errors = usePage().props.errors as Record<string, string>;
    const visit = useBookingVisit();
    const nextPage = useNextPage();
    const title = t('services.lab.title');
    const [districtId, setDistrictId] = useState(
        () =>
            props.places.upazilas.find((one) => one.id === props.upazilaId)
                ?.districtId ?? '',
    );
    const [chosen, setChosen] = useState<string[]>([]);
    const [address, setAddress] = useState('');
    const [day, setDay] = useState('');
    const [window, setWindow] = useState('');
    const isHome = props.kind === 'lab_home_collection';
    const tests = props.lab?.tests ?? [];
    // Another lab has another list: what is not on it any more does not count.
    const picked = tests.filter((test) => chosen.includes(test.id));
    const total = picked.reduce((sum, test) => sum + test.taka, 0);
    const windows = props.days.find((one) => one.day === day)?.windows ?? [];
    const isReady =
        picked.length > 0 &&
        (!isHome || (address.trim().length >= 5 && windows.includes(window)));

    /** Another choice of place, lab or kind: the server answers with what is on offer there. */
    const look = (change: Record<string, string>) =>
        router.get(
            props.url,
            {
                ...(props.kind === null ? {} : { kind: props.kind }),
                ...(props.upazilaId === null
                    ? {}
                    : { upazila: props.upazilaId }),
                ...change,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const send = () => {
        if (visit.busy || props.lab === null || !isReady) {
            return;
        }

        router.post(
            props.url,
            {
                kind: props.kind,
                partner_id: props.lab.id,
                service_ids: picked.map((test) => test.id),
                total_taka: total,
                form_id: props.formId,
                ...(isHome
                    ? { upazila_id: props.upazilaId, address, day, window }
                    : {}),
            },
            nextPage(visit.options({ preserveState: true })),
        );
    };
    const refused = [
        ...new Set(
            Object.entries(errors ?? {})
                .filter(([field]) => !['address', 'window'].includes(field))
                .map(([, words]) => words),
        ),
    ];

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="orders"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {props.kind === null ? (
                    <StateBlock
                        kind="empty"
                        title={t('services.start.closed')}
                        message={t('services.start.closed_hint')}
                    />
                ) : (
                    <>
                        <AccountCard>
                            <RadioGroup
                                label={t('services.lab.kind')}
                                value={props.kind}
                                options={props.kinds.map((kind) => ({
                                    value: kind,
                                    label: t(`services.lab.kind.${kind}`),
                                }))}
                                onChange={(kind) => look({ kind })}
                            />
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
                                            look({
                                                upazila: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                        </AccountCard>
                        {props.labs === null ? null : props.labs.length ===
                          0 ? (
                            <StateBlock
                                kind="empty"
                                title={t('services.lab.none')}
                                message={t('services.lab.none_hint')}
                            />
                        ) : (
                            <AccountCard>
                                <RadioGroup
                                    label={t('services.lab.labs')}
                                    value={props.lab?.id ?? null}
                                    options={props.labs.map((lab) => ({
                                        value: lab.id,
                                        label: lab.name,
                                        hint: lab.address ?? undefined,
                                    }))}
                                    onChange={(lab) => look({ lab })}
                                />
                            </AccountCard>
                        )}
                        {props.lab === null ? null : (
                            <AccountCard>
                                <h2 className="text-h2 text-text-primary">
                                    {t('services.lab.tests')}
                                </h2>
                                {tests.length === 0 ? (
                                    <p className="text-body text-text-secondary">
                                        {t('services.lab.no_tests')}
                                    </p>
                                ) : (
                                    <div
                                        role="group"
                                        aria-label={t('services.lab.tests')}
                                        className="flex flex-col"
                                    >
                                        {tests.map((test) => (
                                            <Checkbox
                                                key={test.id}
                                                label={
                                                    <span className="flex flex-wrap justify-between gap-x-4">
                                                        <span>
                                                            {locale === 'bn'
                                                                ? test.nameBn
                                                                : test.nameEn}
                                                        </span>
                                                        <MoneyText
                                                            taka={test.taka}
                                                        />
                                                    </span>
                                                }
                                                checked={chosen.includes(
                                                    test.id,
                                                )}
                                                onCheckedChange={(on) =>
                                                    setChosen((before) =>
                                                        on === true
                                                            ? [
                                                                  ...before,
                                                                  test.id,
                                                              ]
                                                            : before.filter(
                                                                  (one) =>
                                                                      one !==
                                                                      test.id,
                                                              ),
                                                    )
                                                }
                                            />
                                        ))}
                                    </div>
                                )}
                            </AccountCard>
                        )}
                        {props.lab === null || !isHome ? null : (
                            <AccountCard>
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
                                                setAddress(event.target.value)
                                            }
                                        />
                                    )}
                                </FormField>
                                {props.days.length === 0 ? (
                                    <Alert
                                        tone="info"
                                        title={t('services.lab.no_days')}
                                    />
                                ) : (
                                    <>
                                        <FormField
                                            label={t('services.lab.day')}
                                            required
                                        >
                                            {(control) => (
                                                <Select
                                                    {...control}
                                                    value={day}
                                                    placeholder={t(
                                                        'services.lab.choose',
                                                    )}
                                                    options={props.days.map(
                                                        (one) => ({
                                                            value: one.day,
                                                            label: formatDate(
                                                                one.day,
                                                                { digits },
                                                            ),
                                                        }),
                                                    )}
                                                    onChange={(event) => {
                                                        setDay(
                                                            event.target.value,
                                                        );
                                                        setWindow('');
                                                    }}
                                                />
                                            )}
                                        </FormField>
                                        <FormField
                                            label={t('services.lab.window')}
                                            error={errors?.window}
                                            required
                                        >
                                            {(control) => (
                                                <Select
                                                    {...control}
                                                    value={window}
                                                    placeholder={t(
                                                        'services.lab.choose',
                                                    )}
                                                    options={windows.map(
                                                        (one) => ({
                                                            value: one,
                                                            label: one,
                                                        }),
                                                    )}
                                                    onChange={(event) =>
                                                        setWindow(
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                            )}
                                        </FormField>
                                    </>
                                )}
                            </AccountCard>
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
                        {props.lab === null ? null : (
                            <AccountCard>
                                <p className="flex justify-between gap-4 text-body-strong text-text-primary">
                                    <span>{t('services.lab.total')}</span>
                                    <span aria-live="polite">
                                        {formatMoney(total, {
                                            digits,
                                            grouping,
                                        })}
                                    </span>
                                </p>
                                <p className="text-body text-text-secondary">
                                    {t('services.lab.private')}
                                </p>
                                <Button
                                    block
                                    className={wrapButton}
                                    disabled={!isReady}
                                    loading={visit.busy}
                                    onClick={send}
                                >
                                    {t('services.lab.order')}
                                </Button>
                            </AccountCard>
                        )}
                    </>
                )}
            </div>
        </AuthWorkArea>
    );
}
