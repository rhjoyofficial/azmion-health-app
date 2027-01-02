// Doctors who have left and are still owed something (plan-WP-13, "Departures of WP-13c"): one person of finance
// starts the last payout, a second person agrees on the first page of finance.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { LeftDoctorRow, WithdrawalsPage } from '@/types/payout-pages';
import { AccountLines } from './account-lines';
import { LeftAccount } from './left-account';
import { DecisionDialog, Fact, cardClass } from './parts';
import type { Decide } from './parts';

export function LeftDoctors({
    left,
    decide,
}: {
    left: WithdrawalsPage['left'];
    decide: Decide;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [open, setOpen] = useState<LeftDoctorRow | null>(null);
    const [changes, setChanges] = useState<LeftDoctorRow | null>(null);

    // Most days nobody has left: then nothing about it stands on the page.
    if (left.rows.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('money_office.left.title')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('money_office.left.description')}
            </p>
            <ul className="flex flex-col gap-3">
                {left.rows.map((row) => (
                    <li key={row.id}>
                        <article className={cardClass}>
                            <h3 className="text-h3 wrap-anywhere text-text-primary">
                                {row.doctorName}
                            </h3>
                            <dl className="grid gap-3 sm:grid-cols-3">
                                <Fact label={t('money_office.left.ready')}>
                                    {row.readyTaka < 0
                                        ? t('money_office.owes_us', {
                                              taka: format.money(
                                                  -row.readyTaka,
                                              ),
                                          })
                                        : format.money(row.readyTaka)}
                                </Fact>
                                <Fact label={t('money_office.left.waiting')}>
                                    {format.money(row.waitingTaka)}
                                </Fact>
                                <Fact
                                    label={t(
                                        'money_office.withdrawals.account',
                                    )}
                                >
                                    <AccountLines account={row.account} />
                                </Fact>
                            </dl>
                            {row.isAsked ? (
                                <p className="text-body text-text-primary">
                                    {t('money_office.left.is_asked')}
                                </p>
                            ) : row.problem === null ? null : (
                                <p className="text-body text-text-primary">
                                    {t(
                                        `money_office.payout_problem.${row.problem}`,
                                    )}
                                </p>
                            )}
                            {row.isOwnSide ? (
                                <p className="text-body text-text-primary">
                                    {t('money_office.why_not.own_side')}
                                </p>
                            ) : null}
                            {row.accountProblem === null ? null : (
                                <p className="text-body text-text-primary">
                                    {t(
                                        `money_office.account_problem.${row.accountProblem}`,
                                    )}
                                </p>
                            )}
                            {row.isAccountAsked ? (
                                <p className="text-body text-text-primary">
                                    {t('money_office.left_account.is_asked')}
                                </p>
                            ) : null}
                            {row.changeAccountUrl === null ? null : (
                                <Button
                                    variant="secondary"
                                    className="self-start max-sm:w-full"
                                    aria-label={t(
                                        'money_office.left_account.change_of',
                                        { name: row.doctorName },
                                    )}
                                    onClick={() => {
                                        decide.reset();
                                        setChanges(row);
                                    }}
                                >
                                    {t('money_office.left_account.change')}
                                </Button>
                            )}
                            {row.askUrl === null ? null : (
                                <Button
                                    className="self-start max-sm:w-full"
                                    aria-label={t('money_office.left.pay_of', {
                                        name: row.doctorName,
                                    })}
                                    onClick={() => {
                                        decide.reset();
                                        setOpen(row);
                                    }}
                                >
                                    {t('money_office.left.pay')}
                                </Button>
                            )}
                        </article>
                    </li>
                ))}
            </ul>
            {left.hasMore ? (
                <p className="text-body-strong text-text-primary">
                    {t('money_office.waiting.more')}
                </p>
            ) : null}
            {changes === null ? null : (
                <LeftAccount
                    key={changes.id}
                    row={changes}
                    decide={decide}
                    onClose={() => setChanges(null)}
                />
            )}
            {open === null ? null : (
                <DecisionDialog
                    key={open.id}
                    decide={decide}
                    note
                    noteLabel={t('money_office.left.note')}
                    noteHint={t('money_office.left.note_hint')}
                    open
                    onOpenChange={() => setOpen(null)}
                    tone="confirm"
                    title={t('money_office.left.ask_title')}
                    description={t('money_office.left.ask_body')}
                    confirmLabel={t('money_office.left.pay')}
                    onConfirm={(note) => {
                        if (open.askUrl !== null) {
                            decide.send(open.askUrl, { note: note ?? '' }, () =>
                                setOpen(null),
                            );
                        }
                    }}
                >
                    <p className="text-body-strong wrap-anywhere text-text-primary">
                        {open.doctorName}, {format.money(open.readyTaka)}
                    </p>
                </DecisionDialog>
            )}
        </section>
    );
}
