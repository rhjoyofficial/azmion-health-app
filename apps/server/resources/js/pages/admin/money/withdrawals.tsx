// The doctors who ask for their money (plan-WP-13 decisions 38 to 40): who asks, what was agreed and goes
// into the next batch, and the doctors whose payouts are stopped.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type {
    OfficeWithdrawalRow,
    PayoutHoldRow,
    WithdrawalsPage,
} from '@/types/payout-pages';
import { AccountLines } from './account-lines';
import { LeftDoctors } from './left-doctors';
import {
    DecideNews,
    DecisionDialog,
    Fact,
    MoneyTabs,
    cardClass,
    useDecide,
} from './parts';
import type { Decide } from './parts';

const ALLOWED = { filters: [], sorts: [] } as const;

type Step =
    | { kind: 'agree' | 'refuse' | 'stop'; row: OfficeWithdrawalRow }
    | { kind: 'lift'; row: PayoutHoldRow };

export default function Withdrawals({
    requests,
    approved,
    holds,
    left,
    today,
    batchUrl,
}: WithdrawalsPage) {
    const { t } = useI18n();
    const decide = useDecide();
    const [step, setStep] = useState<Step | null>(null);
    const list = useCursorList<OfficeWithdrawalRow>(
        'requests',
        { ...requests, links: {} },
        ALLOWED,
    );
    const open = (next: Step) => {
        decide.reset();
        setStep(next);
    };

    return (
        <AdminPage
            title={t('money_office.withdrawals.title')}
            description={t('money_office.withdrawals.description')}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="withdrawals" />
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.withdrawals.asked')}
                </h2>
                {list.rows.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.withdrawals.none_asked')}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.rows.map((row) => (
                            <li key={row.id}>
                                <RequestCard row={row} onStep={open} />
                            </li>
                        ))}
                    </ul>
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore}
                        failed={list.moreFailed}
                    />
                ) : null}
            </section>
            <Approved
                key={approved.rows.map(({ id }) => id).join()}
                approved={approved}
                today={today}
                url={batchUrl}
                decide={decide}
                onStep={open}
            />
            <LeftDoctors left={left} decide={decide} />
            <Holds holds={holds} onStep={open} />
            {step === null ? null : (
                <StepDialog
                    key={`${step.kind}-${step.row.id}`}
                    step={step}
                    decide={decide}
                    onClose={() => setStep(null)}
                />
            )}
        </AdminPage>
    );
}

function WhoAndWhat({ row }: { row: OfficeWithdrawalRow }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h3 className="text-h3 wrap-anywhere text-text-primary">
                    {row.doctorName}
                </h3>
                <p className="text-h3 text-text-primary tabular-nums">
                    {format.money(row.amountTaka)}
                </p>
            </div>
            <dl className="grid gap-3 sm:grid-cols-3">
                <Fact label={t('money_office.withdrawals.asked_at')}>
                    {format.dateTime(row.askedAt)}
                </Fact>
                <Fact label={t('money_office.withdrawals.ready')}>
                    {row.readyTaka < 0
                        ? t('money_office.owes_us', {
                              taka: format.money(-row.readyTaka),
                          })
                        : format.money(row.readyTaka)}
                </Fact>
                <Fact label={t('money_office.withdrawals.account')}>
                    <AccountLines account={row.account} />
                </Fact>
            </dl>
            {row.problem === null ? null : (
                <p className="text-body text-text-primary">
                    {t(`money_office.payout_problem.${row.problem}`)}
                </p>
            )}
            {row.readyTaka < 0 && row.problem !== 'payout_below_zero' ? (
                <p className="text-body text-text-primary">
                    {t('money_office.payout_problem.payout_below_zero')}
                </p>
            ) : null}
            {row.signal === null ? null : (
                <div className="flex flex-wrap items-center gap-3">
                    {row.signal.isRed ? (
                        <Badge tone="danger">
                            {t('money_office.signal.look')}
                        </Badge>
                    ) : null}
                    <p className="text-body text-text-primary">
                        {t('money_office.signal.line', {
                            consults: format.number(row.signal.consults),
                            all: format.number(row.signal.ofConsults),
                            days: format.number(row.signal.days),
                            taka: format.money(row.signal.taka),
                            payers: format.number(row.signal.payers),
                        })}
                    </p>
                </div>
            )}
            {row.isOwnSide ? (
                <p className="text-body text-text-primary">
                    {t('money_office.why_not.own_side')}
                </p>
            ) : null}
        </>
    );
}

function RequestCard({
    row,
    onStep,
}: {
    row: OfficeWithdrawalRow;
    onStep: (step: Step) => void;
}) {
    const { t } = useI18n();
    const name = row.doctorName;

    return (
        <article className={cardClass}>
            <WhoAndWhat row={row} />
            <div className="flex flex-wrap gap-3 empty:hidden">
                {row.decideUrl === null ? null : (
                    <>
                        {row.readyTaka < 0 ? null : (
                            <Button
                                className="max-sm:w-full"
                                aria-label={t(
                                    'money_office.withdrawals.agree_to',
                                    {
                                        name,
                                    },
                                )}
                                onClick={() => onStep({ kind: 'agree', row })}
                            >
                                {t('money_office.withdrawals.agree')}
                            </Button>
                        )}
                        <Button
                            variant="secondary"
                            className="max-sm:w-full"
                            aria-label={t(
                                'money_office.withdrawals.refuse_to',
                                { name },
                            )}
                            onClick={() => onStep({ kind: 'refuse', row })}
                        >
                            {t('money_office.withdrawals.refuse')}
                        </Button>
                    </>
                )}
                {row.stopUrl === null ? null : (
                    <StopButton row={row} onStep={onStep} />
                )}
            </div>
        </article>
    );
}

function StopButton({
    row,
    onStep,
}: {
    row: OfficeWithdrawalRow;
    onStep: (step: Step) => void;
}) {
    const { t } = useI18n();

    return (
        <Button
            variant="secondary"
            className="max-sm:w-full"
            aria-label={t('money_office.holds.stop_of', {
                name: row.doctorName,
            })}
            onClick={() => onStep({ kind: 'stop', row })}
        >
            {t('money_office.holds.stop')}
        </Button>
    );
}

function Approved({
    approved,
    today,
    url,
    decide,
    onStep,
}: {
    approved: WithdrawalsPage['approved'];
    today: string;
    url: string | null;
    decide: Decide;
    onStep: (step: Step) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const possible = approved.rows.filter(
        ({ problem, isOwnSide }) => problem === null && !isOwnSide,
    );
    const [chosen, setChosen] = useState(
        () => new Set(possible.map(({ id }) => id)),
    );
    const [day, setDay] = useState<FieldResult<string>>({
        value: today,
        text: today,
    });
    const [isAsking, setAsking] = useState(false);
    const rows = possible.filter(({ id }) => chosen.has(id));
    const total = format.money(
        rows.reduce((sum, { amountTaka }) => sum + amountTaka, 0),
    );
    const count = format.number(rows.length);

    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('money_office.withdrawals.approved')}
            </h2>
            {approved.rows.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('money_office.withdrawals.none_approved')}
                </p>
            ) : (
                <>
                    <p className="text-body text-text-secondary">
                        {t('money_office.withdrawals.approved_hint')}
                    </p>
                    <ul className="flex flex-col gap-3">
                        {approved.rows.map((row) => (
                            <li key={row.id}>
                                <article className={cardClass}>
                                    <WhoAndWhat row={row} />
                                    <div className="flex flex-wrap items-center gap-3 empty:hidden">
                                        {url !== null &&
                                        possible.includes(row) ? (
                                            <Checkbox
                                                label={t(
                                                    'money_office.withdrawals.take',
                                                    { name: row.doctorName },
                                                )}
                                                checked={chosen.has(row.id)}
                                                onCheckedChange={() =>
                                                    setChosen((now) => {
                                                        const next = new Set(
                                                            now,
                                                        );

                                                        if (
                                                            !next.delete(row.id)
                                                        ) {
                                                            next.add(row.id);
                                                        }

                                                        return next;
                                                    })
                                                }
                                            />
                                        ) : null}
                                        {row.decideUrl === null ? null : (
                                            <Button
                                                variant="secondary"
                                                className="max-sm:w-full"
                                                aria-label={t(
                                                    'money_office.withdrawals.refuse_to',
                                                    { name: row.doctorName },
                                                )}
                                                onClick={() =>
                                                    onStep({
                                                        kind: 'refuse',
                                                        row,
                                                    })
                                                }
                                            >
                                                {t(
                                                    'money_office.withdrawals.refuse',
                                                )}
                                            </Button>
                                        )}
                                        {row.stopUrl === null ? null : (
                                            <StopButton
                                                row={row}
                                                onStep={onStep}
                                            />
                                        )}
                                    </div>
                                </article>
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {approved.hasMore ? (
                <p className="text-body-strong text-text-primary">
                    {t('money_office.waiting.more')}
                </p>
            ) : null}
            {url === null || possible.length === 0 ? null : (
                <div className="flex flex-wrap items-end gap-3">
                    <FormField
                        label={t('money_office.withdrawals.day')}
                        className="min-w-0 basis-48 max-sm:w-full max-sm:basis-full"
                        required
                        error={
                            day.value === null
                                ? (day.error ?? t('forms.required'))
                                : undefined
                        }
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                defaultValue={today}
                                today={today}
                                min={today}
                                onValueChange={setDay}
                            />
                        )}
                    </FormField>
                    <Button
                        className="max-sm:w-full"
                        disabled={rows.length === 0 || day.value === null}
                        onClick={() => {
                            decide.reset();
                            setAsking(true);
                        }}
                    >
                        {t('money_office.withdrawals.make_batch')}
                    </Button>
                    {rows.length > 0 ? null : (
                        <p className="w-full text-body text-text-secondary">
                            {t('money_office.withdrawals.choose_one')}
                        </p>
                    )}
                </div>
            )}
            <DecisionDialog
                decide={decide}
                note={false}
                open={isAsking}
                onOpenChange={() => setAsking(false)}
                title={t('money_office.withdrawals.batch_title')}
                description={t('money_office.withdrawals.batch_body', {
                    count,
                    total,
                    day:
                        day.value === null
                            ? ''
                            : format.date(`${day.value}T00:00:00+06:00`),
                })}
                confirmLabel={t('money_office.withdrawals.make_batch')}
                onConfirm={() => {
                    if (url !== null && day.value !== null) {
                        decide.send(
                            url,
                            {
                                request_ids: rows.map(({ id }) => id),
                                scheduled_for: day.value,
                            },
                            () => setAsking(false),
                        );
                    }
                }}
            />
        </section>
    );
}

function Holds({
    holds,
    onStep,
}: {
    holds: WithdrawalsPage['holds'];
    onStep: (step: Step) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('money_office.holds.title')}
            </h2>
            {holds.rows.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('money_office.holds.none')}
                </p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {holds.rows.map((row) => (
                        <li key={row.id}>
                            <article className={cardClass}>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <h3 className="text-h3 wrap-anywhere text-text-primary">
                                        {row.doctorName}
                                    </h3>
                                    <Badge tone="warning">
                                        {t('money_office.holds.stopped')}
                                    </Badge>
                                </div>
                                <p className="text-body text-text-primary">
                                    {t(
                                        `money_office.holds.reason.${row.reason}`,
                                    )}
                                </p>
                                <p className="text-body text-text-secondary">
                                    {row.openedBy === null
                                        ? t('money_office.holds.since', {
                                              at: format.dateTime(row.since),
                                          })
                                        : t('money_office.holds.since_by', {
                                              at: format.dateTime(row.since),
                                              name: row.openedBy,
                                          })}
                                </p>
                                {row.isAsked ? (
                                    <p className="text-body text-text-primary">
                                        {t('money_office.holds.is_asked')}
                                    </p>
                                ) : null}
                                {row.liftUrl === null ? null : (
                                    <Button
                                        variant="secondary"
                                        className="self-start max-sm:w-full"
                                        aria-label={t(
                                            'money_office.holds.lift_of',
                                            { name: row.doctorName },
                                        )}
                                        onClick={() =>
                                            onStep({ kind: 'lift', row })
                                        }
                                    >
                                        {t('money_office.holds.lift')}
                                    </Button>
                                )}
                            </article>
                        </li>
                    ))}
                </ul>
            )}
            {holds.hasMore ? (
                <Alert tone="info" title={t('money_office.waiting.more')} />
            ) : null}
        </section>
    );
}

function StepDialog({
    step,
    decide,
    onClose,
}: {
    step: Step;
    decide: Decide;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { kind, row } = step;
    const url =
        kind === 'lift'
            ? row.liftUrl
            : kind === 'stop'
              ? row.stopUrl
              : row.decideUrl;

    return (
        <DecisionDialog
            decide={decide}
            {...(kind === 'agree'
                ? { note: false }
                : {
                      noteLabel: t(`money_office.step.${kind}.note`),
                      noteHint: t(`money_office.step.${kind}.note_hint`),
                  })}
            open
            onOpenChange={onClose}
            tone={kind === 'refuse' || kind === 'stop' ? 'danger' : 'confirm'}
            title={t(`money_office.step.${kind}.title`)}
            description={t(`money_office.step.${kind}.body`)}
            confirmLabel={t(`money_office.step.${kind}.button`)}
            onConfirm={(note) => {
                if (url !== null) {
                    decide.send(
                        url,
                        kind === 'agree'
                            ? { agrees: true }
                            : kind === 'refuse'
                              ? { agrees: false, note: note ?? '' }
                              : { note: note ?? '' },
                        onClose,
                    );
                }
            }}
        >
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p className="text-body-strong wrap-anywhere">
                    {row.doctorName}
                </p>
                {'amountTaka' in row && kind !== 'stop' ? (
                    <>
                        <p className="text-h3">
                            {format.money(row.amountTaka)}
                        </p>
                        <AccountLines account={row.account} />
                    </>
                ) : null}
            </div>
        </DecisionDialog>
    );
}
