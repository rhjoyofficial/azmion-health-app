// What is left when the doctor did not come (plan-WP-13 decision 37): nobody earned it, so a person says who
// gets it, and a second one agrees.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { LeftShareList, LeftShareRow } from '@/types/payout-pages';
import { DecisionDialog, cardClass } from './parts';
import type { Decide } from './parts';

const WAYS = ['patient', 'doctor'] as const;

type Way = (typeof WAYS)[number];

export function LeftShares({
    list,
    decide,
}: {
    list: LeftShareList;
    decide: Decide;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [asked, setAsked] = useState<{
        row: LeftShareRow;
        to: Way;
    } | null>(null);

    if (list.rows.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('money_office.left_share.title')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('money_office.left_share.description')}
            </p>
            <ul className="flex flex-col gap-3">
                {list.rows.map((row) => (
                    <li key={row.id} className={cardClass}>
                        <h3 className="text-h3 wrap-anywhere text-text-primary">
                            {t('money_office.left_share.of', {
                                taka: format.money(row.leftTaka),
                                name: row.doctorName,
                            })}
                        </h3>
                        <p className="text-body text-text-secondary">
                            {t('money_office.left_share.since', {
                                at: format.dateTime(row.since),
                            })}
                        </p>
                        {row.whyNot === null ? null : (
                            <p className="text-body text-text-primary">
                                {t(
                                    row.whyNot === 'waits'
                                        ? 'money_office.left_share.waits'
                                        : 'money_office.why_not.own_side',
                                )}
                            </p>
                        )}
                        <div className="flex flex-wrap items-center gap-3 empty:hidden">
                            {row.askUrl === null
                                ? null
                                : WAYS.map((to) => (
                                      <Button
                                          key={to}
                                          variant="secondary"
                                          className="max-sm:w-full"
                                          aria-label={t(
                                              `money_office.left_share.to_${to}_of`,
                                              { name: row.doctorName },
                                          )}
                                          onClick={() => {
                                              decide.reset();
                                              setAsked({ row, to });
                                          }}
                                      >
                                          {t(
                                              `money_office.left_share.to_${to}`,
                                          )}
                                      </Button>
                                  ))}
                            {row.paymentUrl === null ? null : (
                                <Link
                                    href={row.paymentUrl}
                                    className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                                >
                                    {t('money_office.left_share.payment')}
                                </Link>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
            {list.hasMore ? (
                <p className="text-body-strong text-text-primary">
                    {t('money_office.waiting.more')}
                </p>
            ) : null}
            {asked === null ? null : (
                <DecisionDialog
                    decide={decide}
                    open
                    title={t(`money_office.left_share.to_${asked.to}`)}
                    description={t(
                        asked.to === 'patient' && asked.row.hasDiscount
                            ? 'money_office.left_share.patient_body_discount'
                            : `money_office.left_share.${asked.to}_body`,
                        {
                            taka: format.money(asked.row.leftTaka),
                            name: asked.row.doctorName,
                        },
                    )}
                    confirmLabel={t('money_office.left_share.ask')}
                    noteHint={t('money_office.left_share.hint')}
                    onOpenChange={(open) => (open ? null : setAsked(null))}
                    onConfirm={(note) =>
                        decide.send(
                            asked.row.askUrl ?? '',
                            { to: asked.to, note: note ?? '' },
                            () => setAsked(null),
                        )
                    }
                />
            )}
        </section>
    );
}
