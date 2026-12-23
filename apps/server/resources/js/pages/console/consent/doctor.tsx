// The onboarding text after the approval (plan-WP-11 decisions 9, 46): a new version is read and
// agreed to here. The answer is kept with its date; there is nothing to take back on this page.
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { ConsentText, ConsentTick } from '@/kit/doctors/consent-text';
import { OwnCard, useOwnForm } from '@/kit/doctors/own-parts';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { DoctorConsentPageProps } from '@/types/doctors-pages';

export default function DoctorConsent({
    consent,
    given,
    isCurrent,
    actions,
}: DoctorConsentPageProps) {
    const { t, digits, grouping } = useI18n();
    const { busy, submits, errors, send } = useOwnForm();
    const [ticked, setTicked] = useState<number | null>(null);
    const isTicked = ticked === consent.version;

    return (
        <AuthWorkArea
            surface="console"
            title={t('doctors.consent.title')}
            activeKey="home"
        >
            <Head title={t('doctors.consent.title')} />
            {consent.version === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('doctors.consent.none_title')}
                    message={t('doctors.consent.none_text')}
                />
            ) : (
                <OwnCard
                    title={t('doctors.consent.heading')}
                    description={
                        isCurrent ? undefined : t('doctors.consent.due_message')
                    }
                >
                    {given ? (
                        <Alert
                            tone={isCurrent ? 'success' : 'info'}
                            announce={isCurrent && submits > 0}
                            title={t(
                                isCurrent
                                    ? 'doctors.consent.given'
                                    : 'doctors.consent.given_old',
                                {
                                    n: given.version,
                                    time: formatDateTime(given.at, {
                                        digits,
                                        grouping,
                                    }),
                                },
                            )}
                        />
                    ) : null}
                    <ErrorSummary errors={errors} focusKey={submits} />
                    <ConsentText consent={consent} />
                    {isCurrent ? null : (
                        <form
                            noValidate
                            className="flex flex-col gap-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                send('post', actions.give, {
                                    consent: isTicked,
                                    consent_version: consent.version,
                                });
                            }}
                        >
                            <ConsentTick
                                key={consent.version}
                                checked={isTicked}
                                onChange={(checked) =>
                                    setTicked(checked ? consent.version : null)
                                }
                                error={errors.consent}
                            />
                            <Button
                                type="submit"
                                loading={busy}
                                className="self-start"
                            >
                                {t('doctors.consent.button')}
                            </Button>
                        </form>
                    )}
                </OwnCard>
            )}
        </AuthWorkArea>
    );
}
