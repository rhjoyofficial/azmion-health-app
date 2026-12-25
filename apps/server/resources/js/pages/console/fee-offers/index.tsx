// The own fee of an applicant or a doctor (plan-WP-11 decision 30, DC-02 and the console): what was
// offered and answered, and the one step that is possible now. The server names the speciality, the
// ways and the bounds; a button without an address is not there.
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { sendAction } from '@/kit/auth/step-up-dialog';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { AmountSheet } from '@/kit/fees/amount-sheet';
import { useFeeWords } from '@/kit/fees/fee-words';
import { OfferAnswer, openStep } from '@/kit/fees/offer-answer';
import { OfferThreads } from '@/kit/fees/offer-threads';
import { useKeptRefusal } from '@/kit/fees/use-kept-refusal';
import { Alert } from '@/kit/feedback/alert';
import { Banner } from '@/kit/feedback/banner';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { FeeOffersPageProps } from '@/types/doctors-pages';

/** The doctor's side asks for no second step. */
const send: RunAction = (action, options = {}) =>
    sendAction(action, {
        onSuccess: options.onSuccess,
        onError: options.onError,
        onFinish: () => options.onFinish?.(),
    });

export default function FeeOffers({
    consentDueUrl,
    threads,
    speciality,
    modes,
    bounds,
    canAccept,
    actions,
}: FeeOffersPageProps) {
    const { t } = useI18n();
    const { nameOf } = useFeeWords();
    const [isProposing, setProposing] = useState(false);
    const open = openStep(threads);
    const { run, words } = useKeptRefusal(send, open?.id ?? null);
    const title = t('fees.own.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="fee-offers">
            <Head title={title} />
            <div className="flex max-w-2xl flex-col gap-5">
                {consentDueUrl === null ? null : (
                    <Banner
                        kind="info"
                        title={t('fees.consent.title')}
                        message={t('fees.consent.text')}
                        action={{
                            label: t('fees.consent.action'),
                            onClick: () => router.visit(consentDueUrl),
                        }}
                    />
                )}
                <p className="text-body text-text-secondary">
                    {t('fees.own.text')}
                </p>
                {speciality === null ? (
                    <Alert
                        tone="warning"
                        title={t('fees.problem.speciality_first')}
                    />
                ) : null}
                <AdminCard
                    title={t('fees.offers.title')}
                    description={
                        speciality === null
                            ? undefined
                            : t('fees.own.speciality', {
                                  name: nameOf(speciality),
                              })
                    }
                >
                    {words === null ? null : (
                        <Alert tone="danger" title={words} announce />
                    )}
                    {actions.propose === null || speciality === null ? null : (
                        <Button
                            className="self-start"
                            onClick={() => setProposing(true)}
                        >
                            {t('fees.offers.make')}
                        </Button>
                    )}
                    <OfferThreads threads={threads} reader="doctor">
                        {open === null ? null : (
                            <OfferAnswer
                                key={open.id}
                                reader="doctor"
                                open={open}
                                answerUrl={actions.answer}
                                withdrawUrl={actions.withdraw}
                                canAccept={canAccept}
                                canCounter={modes.length > 0}
                                bounds={bounds}
                                run={run}
                            />
                        )}
                    </OfferThreads>
                </AdminCard>
            </div>
            {isProposing && actions.propose !== null ? (
                <AmountSheet
                    title={t('fees.offers.make')}
                    description={t('fees.own.make_text')}
                    submitLabel={t('fees.offers.send')}
                    bounds={bounds}
                    modes={modes}
                    note={{
                        name: 'note',
                        label: t('fees.field.note_office'),
                        hint: t('fees.field.note_office_hint'),
                    }}
                    asksReason={false}
                    url={actions.propose}
                    run={run}
                    onClose={() => setProposing(false)}
                />
            ) : null}
        </AuthWorkArea>
    );
}
