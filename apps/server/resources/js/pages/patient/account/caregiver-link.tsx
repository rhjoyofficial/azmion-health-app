// PA-90 link a caregiver, or change a link (plan-WP-08 decisions 14, 21, 22 and 46, FL-40).
// Invite (`link` is null): the number, the ticks, how long, and the `caregiver_link` text to agree
// to. The number is confirmed once, in a dialog that says what will happen; the write names the
// version of the text the form showed. The invitation code comes back once and is only printed.
// Change (`link` is set): the ticks and the end of a live link, and "Remove link" after a confirm.
// Creating a link and widening one ask for a fresh second step (the server decides; the dialog
// opens and the same write is sent again); narrowing and removing never do.
import { useId, useState } from 'react';
import {
    AccountCard,
    AccountPage,
    useAccountRun,
    useBusy,
} from '@/kit/accounts/account-page';
import { ConsentTextBlock, useConsentTicks } from '@/kit/accounts/consent-text';
import {
    IssuedCode,
    NumberConfirmDialog,
} from '@/kit/accounts/invitation-parts';
import { ScopePicker } from '@/kit/accounts/scope-picker';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    CaregiverLinkPageProps,
    CaregiverScope,
} from '@/types/accounts-pages';

/** "keep" = leave the end of the link as it is; "none" = no end date; else the days of a preset. */
type EndChoice = 'keep' | 'none' | `days:${number}`;

const TICK_ID = 'consent-caregiver_link';

export default function CaregiverLink(props: CaregiverLinkPageProps) {
    const { t, digits } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const link = props.link;
    const [phone, setPhone] = useState<FieldResult<string>>({
        value: null,
        text: '',
    });
    const [scopes, setScopes] = useState<CaregiverScope[]>(link?.scopes ?? []);
    const [end, setEnd] = useState<EndChoice | null>(
        link === null ? null : link.validUntil === null ? 'none' : 'keep',
    );
    // The tick belongs to the version of the text shown (useConsentTicks says why).
    const { ticks, setTick, clearTicks } = useConsentTicks(
        props.document === null ? [] : [props.document],
    );
    const agreed =
        props.document !== null && ticks[props.document.key] === true;
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const [submits, setSubmits] = useState(0);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [removeOpen, setRemoveOpen] = useState(false);
    const givenId = useId();
    const day = (moment: string) => formatDate(moment, { digits });

    // What the server refused, by field; the whole-form refusal is the frame's.
    const shown: FieldErrors = {
        phone: clientErrors.phone ?? errors.phone ?? errors.confirmed,
        scopes: errors.scopes,
        end_preset_days: clientErrors.end_preset_days ?? errors.end_preset_days,
        versions: clientErrors.versions ?? errors.versions,
    };

    const endOptions: { value: EndChoice; label: string }[] = [
        ...(link !== null && link.validUntil !== null
            ? [
                  {
                      value: 'keep' as const,
                      label: t('accounts.caregiver_link.end.keep', {
                          date: day(link.validUntil),
                      }),
                  },
              ]
            : []),
        ...props.endPresetsDays.map((days) => ({
            value: `days:${days}` as const,
            label: t('accounts.caregiver_link.end.days', { count: days }),
        })),
        { value: 'none', label: t('accounts.caregiver_link.end.none') },
    ];

    /** `end_preset_days` as the server takes it; left out when the end is kept as it is. */
    const endPayload = (): { end_preset_days?: number | null } => {
        if (end === null || end === 'keep') {
            return {};
        }

        return {
            end_preset_days: end === 'none' ? null : Number(end.slice(5)),
        };
    };

    const checkInvite = (): boolean => {
        const found: FieldErrors = {};

        if (phone.value === null) {
            found.phone = phone.error ?? t('forms.required');
        }

        if (end === null) {
            found.end_preset_days = t('accounts.caregiver_link.end.required');
        }

        if (props.document !== null && !agreed) {
            found.versions = t('accounts.caregiver_link.agree_required');
        }

        setClientErrors(found);
        setSubmits((count) => count + 1);

        return Object.keys(found).length === 0;
    };

    const sendInvite = () => {
        send(
            {
                method: 'post',
                url: props.actions.submit,
                data: {
                    phone: phone.value,
                    confirmed: true,
                    scopes,
                    ...endPayload(),
                    ...(props.document === null
                        ? {}
                        : {
                              versions: {
                                  caregiver_link: props.document.version,
                              },
                              shownLocale: props.document.locale,
                          }),
                },
            },
            {
                onSuccess: () => {
                    // Sent: the form starts clean, so the same number is not sent twice.
                    setConfirmOpen(false);
                    // The next caregiver gets what is ticked for them, not what the last one got.
                    setPhone({ value: null, text: '' });
                    setScopes([]);
                    setEnd(null);
                    clearTicks();
                },
                onError: () => setConfirmOpen(false),
                // The second step takes over: its dialog must be the only one open.
                onDeferred: () => setConfirmOpen(false),
            },
        );
    };

    const saveChange = () => {
        setClientErrors({});
        setSubmits((count) => count + 1);
        send({
            method: 'put',
            url: props.actions.submit,
            data: { scopes, ...endPayload() },
        });
    };

    const removeUrl = props.actions.remove;

    return (
        <AccountPage
            failedWrite={link === null ? 'create' : 'change'}
            title={
                link === null
                    ? t('accounts.caregiver_link.title_new')
                    : t('accounts.caregiver_link.title_change')
            }
            intro={
                link === null
                    ? t('accounts.caregiver_link.intro_new', {
                          name: props.person.name,
                      })
                    : t('accounts.caregiver_link.intro_change', {
                          caregiver: link.caregiverName,
                          person: props.person.name,
                          date: day(link.acceptedAt),
                      })
            }
            back={{
                href: props.actions.back,
                label: t('accounts.caregiver_link.back'),
            }}
            problem={props.problem}
            dialog={dialog}
        >
            <IssuedCode code={props.issuedCode} />
            <AccountCard
                title={
                    link === null
                        ? t('accounts.caregiver_link.card_new')
                        : t('accounts.caregiver_link.card_change')
                }
            >
                <ErrorSummary
                    errors={shown}
                    fieldIds={{ versions: TICK_ID }}
                    focusKey={submits}
                />
                <form
                    noValidate
                    className="flex flex-col gap-6"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (busy) {
                            return;
                        }

                        if (link !== null) {
                            saveChange();
                        } else if (checkInvite()) {
                            setConfirmOpen(true);
                        }
                    }}
                >
                    {link === null ? (
                        <FormField
                            id="phone"
                            label={t('accounts.caregiver_link.phone')}
                            hint={t('accounts.caregiver_link.phone_hint')}
                            error={shown.phone}
                            required
                        >
                            {(control) => (
                                <PhoneInput
                                    {...control}
                                    value={phone.value}
                                    onValueChange={setPhone}
                                />
                            )}
                        </FormField>
                    ) : null}
                    {/* The ids are where the error summary's links land. */}
                    <div id="scopes">
                        <ScopePicker<CaregiverScope>
                            legend={t('accounts.caregiver_link.scopes')}
                            hint={t('accounts.caregiver_link.scopes_hint')}
                            offered={props.scopesOffered}
                            value={scopes}
                            onChange={setScopes}
                            error={shown.scopes}
                        />
                        {link?.formClosed && scopes.includes('bookings') ? (
                            <p className="mt-2 text-body text-text-primary">
                                {t('accounts.caregivers.form_closed', {
                                    caregiver: link.caregiverName,
                                })}
                            </p>
                        ) : null}
                    </div>
                    <div id="end_preset_days">
                        <RadioGroup<EndChoice>
                            label={t('accounts.caregiver_link.end.label')}
                            hint={
                                link === null
                                    ? undefined
                                    : t('accounts.caregiver_link.more_hint')
                            }
                            options={endOptions}
                            value={end}
                            onChange={setEnd}
                            error={shown.end_preset_days}
                            required
                        />
                    </div>
                    {props.document !== null && link === null ? (
                        <ConsentTextBlock
                            text={props.document}
                            checked={agreed}
                            onCheckedChange={(checked) => {
                                if (props.document !== null) {
                                    setTick(props.document, checked);
                                }
                            }}
                            error={shown.versions}
                        />
                    ) : null}
                    <LimitLine sending={busy && !confirmOpen && !removeOpen} />
                    <Button type="submit" block loading={busy && !confirmOpen}>
                        {link === null
                            ? t('accounts.caregiver_link.send')
                            : t('accounts.caregiver_link.save')}
                    </Button>
                </form>
            </AccountCard>

            {link !== null && removeUrl !== null ? (
                <AccountCard
                    title={t('accounts.caregiver_link.remove_section')}
                    description={t('accounts.caregiver_link.remove_hint')}
                >
                    <Button
                        variant="danger"
                        className="self-start"
                        onClick={() => setRemoveOpen(true)}
                    >
                        {t('accounts.caregiver_link.remove')}
                    </Button>
                    <ConfirmDialog
                        open={removeOpen}
                        onOpenChange={setRemoveOpen}
                        tone="danger"
                        title={t('accounts.caregiver_link.remove_title', {
                            name: link.caregiverName,
                        })}
                        description={t('accounts.caregiver_link.remove_body', {
                            caregiver: link.caregiverName,
                            person: props.person.name,
                        })}
                        confirmLabel={t('accounts.caregiver_link.remove')}
                        cancelLabel={t('accounts.caregiver_link.keep')}
                        busy={busy}
                        onConfirm={() =>
                            send(
                                { method: 'delete', url: removeUrl },
                                {
                                    onSuccess: () => setRemoveOpen(false),
                                    // The words of a refusal stand at the top of the page.
                                    onError: () => setRemoveOpen(false),
                                },
                            )
                        }
                    >
                        <LimitLine sending={busy} />
                    </ConfirmDialog>
                </AccountCard>
            ) : null}

            <NumberConfirmDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                phone={phone.value}
                description={t('accounts.caregiver_link.confirm_body')}
                confirmLabel={t('accounts.caregiver_link.send')}
                busy={busy}
                onConfirm={sendInvite}
            >
                <LimitLine sending={busy} />
                {scopes.length === 0 ? (
                    <p>{t('accounts.caregivers.only_profile')}</p>
                ) : (
                    <>
                        <p id={givenId}>
                            {t('accounts.caregiver_link.scopes')}
                        </p>
                        <ul
                            aria-labelledby={givenId}
                            className="flex list-disc flex-col gap-1 pl-6 text-left"
                        >
                            {scopes.map((scope) => (
                                <li key={scope}>
                                    {t(`accounts.scopes.${scope}`)}
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </NumberConfirmDialog>
        </AccountPage>
    );
}
