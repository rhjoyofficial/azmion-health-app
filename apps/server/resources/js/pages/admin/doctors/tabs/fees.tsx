// AD-12, tab "fees" (plan-WP-11 decisions 29, 30). Owner: group C. What a patient pays for this doctor
// in each speciality, the own fees that wait for their day, and the talk about the fee. Every write
// asks for a reason and for the second step again. An applicant has the talk and no fee.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { AmountSheet } from '@/kit/fees/amount-sheet';
import { FeeTable } from '@/kit/fees/fee-table';
import { FEE_KINDS, FEE_MODES, useFeeWords } from '@/kit/fees/fee-words';
import { OfferAnswer, openStep } from '@/kit/fees/offer-answer';
import { OfferThreads } from '@/kit/fees/offer-threads';
import { useKeptRefusal } from '@/kit/fees/use-kept-refusal';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { DoctorTabProps } from './registry';

export default function FeesTab({ data, page }: DoctorTabProps<'fees'>) {
    const { specialities, bounds, startDays, threads, actions } = data;
    const { t } = useI18n();
    const { nameOf } = useFeeWords();
    const { run, dialog } = useAdminRun();
    const [setting, setSetting] = useState<string | null>(null);
    const [isOffering, setOffering] = useState(false);
    const open = openStep(threads);
    const offers = useKeptRefusal(run, open?.id ?? null);
    const chosen = specialities.find((item) => item.id === setting);

    return (
        <div className="flex flex-col gap-6">
            {specialities.every((item) => !item.isCurrent) ? (
                <p className="text-body text-text-secondary">
                    {t('fees.doctor.no_speciality')}
                </p>
            ) : null}
            {specialities.map((speciality) => {
                const name = nameOf(speciality.name);

                return (
                    <AdminCard
                        key={speciality.id}
                        title={name}
                        description={
                            speciality.isCurrent
                                ? undefined
                                : t('fees.doctor.not_theirs')
                        }
                        actions={
                            <>
                                {speciality.isPrimary ? (
                                    <Badge tone="primary">
                                        {t('fees.doctor.primary')}
                                    </Badge>
                                ) : null}
                                {actions.setFee && speciality.isCurrent ? (
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        aria-label={t('fees.set_of', { name })}
                                        onClick={() =>
                                            setSetting(speciality.id)
                                        }
                                    >
                                        {t('fees.set')}
                                    </Button>
                                ) : null}
                            </>
                        }
                    >
                        <FeeTable
                            name={name}
                            fees={speciality.ownFees}
                            fallback={speciality.specialityFees}
                            run={run}
                        />
                    </AdminCard>
                );
            })}
            <AdminCard
                title={t('fees.offers.title')}
                description={t('fees.offers.text')}
                actions={
                    actions.makeOffer ? (
                        <Button
                            size="sm"
                            variant="secondary"
                            onClick={() => setOffering(true)}
                        >
                            {t('fees.offers.make')}
                        </Button>
                    ) : null
                }
            >
                {offers.words === null ? null : (
                    <Alert tone="danger" title={offers.words} announce />
                )}
                <OfferThreads threads={threads} reader="admin">
                    {open === null ? null : (
                        <OfferAnswer
                            key={open.id}
                            reader="admin"
                            open={open}
                            answerUrl={actions.answerOffer?.url ?? null}
                            withdrawUrl={actions.withdrawOffer?.url ?? null}
                            canAccept={page.doctor.status === 'approved'}
                            canCounter={
                                page.doctor.status !== 'suspended' &&
                                page.doctor.status !== 'left'
                            }
                            bounds={bounds}
                            days={startDays}
                            run={offers.run}
                        />
                    )}
                </OfferThreads>
            </AdminCard>
            {chosen && actions.setFee ? (
                <AmountSheet
                    title={t('fees.set_of', { name: nameOf(chosen.name) })}
                    description={t('fees.doctor.set_text')}
                    submitLabel={t('fees.save')}
                    bounds={bounds}
                    kinds={FEE_KINDS}
                    modes={FEE_MODES}
                    day={{
                        name: 'starts_on',
                        required: false,
                        days: startDays,
                    }}
                    asksReason
                    data={{ speciality_id: chosen.id }}
                    url={actions.setFee.url}
                    run={run}
                    onClose={() => setSetting(null)}
                />
            ) : null}
            {isOffering && actions.makeOffer ? (
                <AmountSheet
                    title={t('fees.offers.make')}
                    description={t('fees.offers.make_text')}
                    submitLabel={t('fees.offers.send')}
                    bounds={bounds}
                    modes={FEE_MODES}
                    day={{
                        name: 'applies_from',
                        required: true,
                        days: startDays,
                    }}
                    note={{
                        name: 'note',
                        label: t('fees.field.note_doctor'),
                        hint: t('fees.field.note_doctor_hint'),
                    }}
                    asksReason
                    url={actions.makeOffer.url}
                    run={offers.run}
                    onClose={() => setOffering(false)}
                />
            ) : null}
            {dialog}
        </div>
    );
}
