// One batch for the bank (plan-WP-13 decision 40): what was made is approved by another person, and then each
// line is marked as the bank did it. "Not paid" and "sent back" wait for a second person.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type {
    BatchItemRow,
    BatchPage,
    WholePayoutAccount,
} from '@/types/payout-pages';
import {
    DecideNews,
    DecisionDialog,
    Fact,
    MoneyTabs,
    cardClass,
    useDecide,
} from './parts';
import { AccountLines } from './account-lines';
import { BankList } from './bank-list';
import type { Decide } from './parts';
import { BatchBadge, useWholeAccount } from './payout-parts';

type Way = 'paid' | 'failed' | 'returned';

const tones: Record<BatchItemRow['status'], BadgeTone> = {
    pending: 'info',
    paid: 'success',
    failed: 'danger',
};

export default function Batch({
    batch,
    items,
    isOwnSide,
    isMaker,
    approveUrl,
    cancelUrl,
    bankListUrl,
    listUrl,
}: BatchPage) {
    const { t } = useI18n();
    const format = useFormat();
    const decide = useDecide();
    const [asks, setAsks] = useState<'approve' | 'cancel' | null>(null);
    const [open, setOpen] = useState<{ item: BatchItemRow; way: Way } | null>(
        null,
    );
    const total = format.money(batch.totalTaka);
    const url = asks === 'approve' ? approveUrl : cancelUrl;
    const ask = (what: 'approve' | 'cancel') => {
        decide.reset();
        setAsks(what);
    };

    return (
        <AdminPage
            title={t('money_office.batch.title')}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="batches" />
            <Link
                href={listUrl}
                className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
            >
                {t('money_office.batch.back')}
            </Link>
            <section className={cardClass}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <h2 className="text-h2 text-text-primary tabular-nums">
                        {total}
                    </h2>
                    <BatchBadge status={batch.status} />
                </div>
                <dl className="grid gap-3 sm:grid-cols-3">
                    <Fact label={t('money_office.batch.day')}>
                        {format.date(`${batch.scheduledFor}T00:00:00+06:00`)}
                    </Fact>
                    <Fact label={t('money_office.batch.made_by')}>
                        {batch.madeBy ?? t('money_office.batch.nobody')}
                    </Fact>
                    <Fact label={t('money_office.batch.approved_by')}>
                        {batch.approvedBy ?? t('money_office.batch.nobody')}
                    </Fact>
                </dl>
                {isOwnSide ? (
                    <p className="text-body text-text-primary">
                        {t('money_office.batch.own_side')}
                    </p>
                ) : batch.status === 'draft' && isMaker ? (
                    <p className="text-body text-text-primary">
                        {t('money_office.batch.is_maker')}
                    </p>
                ) : null}
                <div className="flex flex-wrap gap-3 empty:hidden">
                    {approveUrl === null ? null : (
                        <Button
                            className="max-sm:w-full"
                            onClick={() => ask('approve')}
                        >
                            {t('money_office.batch.approve')}
                        </Button>
                    )}
                    {cancelUrl === null ? null : (
                        <Button
                            variant="secondary"
                            className="max-sm:w-full"
                            onClick={() => ask('cancel')}
                        >
                            {t('money_office.batch.cancel')}
                        </Button>
                    )}
                </div>
            </section>
            {bankListUrl === null ? null : (
                <BankList url={bankListUrl} decide={decide} />
            )}
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.batch.lines')}
                </h2>
                {items.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.batch.no_lines')}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {items.map((item) => (
                            <li key={item.id}>
                                <ItemCard
                                    item={item}
                                    decide={decide}
                                    onWay={(way) => {
                                        decide.reset();
                                        setOpen({ item, way });
                                    }}
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <DecisionDialog
                decide={decide}
                note={false}
                open={asks !== null}
                onOpenChange={() => setAsks(null)}
                tone={asks === 'cancel' ? 'danger' : 'confirm'}
                title={t(
                    asks === 'cancel'
                        ? 'money_office.batch.cancel_title'
                        : 'money_office.batch.approve_title',
                )}
                description={t(
                    asks === 'cancel'
                        ? 'money_office.batch.cancel_body'
                        : 'money_office.batch.approve_body',
                    { total, count: format.number(items.length) },
                )}
                confirmLabel={t(
                    asks === 'cancel'
                        ? 'money_office.batch.cancel'
                        : 'money_office.batch.approve',
                )}
                onConfirm={() => {
                    if (url !== null) {
                        decide.send(url, {}, () => setAsks(null));
                    }
                }}
            />
            {open === null ? null : (
                <MarkItem
                    key={`${open.item.id}-${open.way}`}
                    {...open}
                    decide={decide}
                    onClose={() => setOpen(null)}
                />
            )}
        </AdminPage>
    );
}

function ItemCard({
    item,
    decide,
    onWay,
}: {
    item: BatchItemRow;
    decide: Decide;
    onWay: (way: Way) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const ways: [Way, string | null][] = [
        ['paid', item.paidUrl],
        ['failed', item.failedUrl],
        ['returned', item.returnedUrl],
    ];
    const whole = useWholeAccount<WholePayoutAccount>(item.accountUrl, decide);
    const state = item.returnedAt === null ? item.status : 'returned';

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col">
                    <h3 className="text-h3 wrap-anywhere text-text-primary">
                        {item.doctorName}
                    </h3>
                    <p className="text-h3 text-text-primary tabular-nums">
                        {format.money(item.amountTaka)}
                    </p>
                </div>
                <Badge
                    tone={state === 'returned' ? 'danger' : tones[item.status]}
                >
                    {t(`money_office.item_state.${state}`)}
                </Badge>
            </div>
            <div className="text-body text-text-primary">
                {item.account === null && item.last4 !== null ? (
                    <p>
                        {t('money_office.account.ends_with', {
                            last4: item.last4,
                        })}
                    </p>
                ) : (
                    <AccountLines
                        account={item.account}
                        number={whole.facts?.number}
                    />
                )}
            </div>
            {item.reference === null ? null : (
                <p className="text-body wrap-anywhere text-text-secondary">
                    {t('money_office.batch.reference_line', {
                        reference: item.reference,
                    })}
                </p>
            )}
            {item.markedAt === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('money_office.batch.marked', {
                        at: format.dateTime(item.markedAt),
                    })}
                </p>
            )}
            {item.waitsSince === null ? null : (
                <Alert
                    tone="info"
                    title={t('money_office.batch.waits_since', {
                        time: format.dateTime(item.waitsSince),
                    })}
                />
            )}
            {item.notices.map((notice) => (
                <Alert
                    key={notice}
                    tone="warning"
                    title={t(`money_office.item_notice.${notice}`)}
                />
            ))}
            {whole.problem === null ? null : (
                <Alert tone="danger" title={whole.problem} />
            )}
            <div className="flex flex-wrap gap-3 empty:hidden">
                {item.accountUrl === null || whole.facts !== null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        loading={whole.isAsking}
                        aria-label={t('money_office.batch.show_number_of', {
                            name: item.doctorName,
                        })}
                        onClick={whole.ask}
                    >
                        {t('money_office.account.show_number')}
                    </Button>
                )}
                {ways.map(([way, url]) =>
                    url === null ? null : (
                        <Button
                            key={way}
                            variant={way === 'paid' ? 'primary' : 'secondary'}
                            className="max-sm:w-full"
                            aria-label={t(`money_office.way.${way}.button_of`, {
                                name: item.doctorName,
                            })}
                            onClick={() => onWay(way)}
                        >
                            {t(`money_office.way.${way}.button`)}
                        </Button>
                    ),
                )}
            </div>
        </article>
    );
}

function MarkItem({
    item,
    way,
    decide,
    onClose,
}: {
    item: BatchItemRow;
    way: Way;
    decide: Decide;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [reference, setReference] = useState('');
    const [isMissing, setMissing] = useState(false);
    const url =
        way === 'paid'
            ? item.paidUrl
            : way === 'failed'
              ? item.failedUrl
              : item.returnedUrl;

    return (
        <DecisionDialog
            decide={decide}
            note={way !== 'paid'}
            noteLabel={t('money_office.way.note')}
            noteHint={t('money_office.way.note_hint')}
            open
            onOpenChange={onClose}
            tone={way === 'paid' ? 'confirm' : 'danger'}
            title={t(`money_office.way.${way}.title`)}
            description={t(`money_office.way.${way}.body`)}
            confirmLabel={t(`money_office.way.${way}.button`)}
            onConfirm={(note) => {
                if (way === 'paid' && reference.trim() === '') {
                    setMissing(true);
                } else if (url !== null) {
                    decide.send(
                        url,
                        way === 'paid'
                            ? { reference: reference.trim() }
                            : { note: note ?? '' },
                        onClose,
                    );
                }
            }}
        >
            <p className="text-body-strong wrap-anywhere text-text-primary">
                {item.doctorName}, {format.money(item.amountTaka)}
            </p>
            {way === 'paid' ? (
                <FormField
                    label={t('money_office.batch.reference')}
                    hint={t('money_office.batch.reference_hint')}
                    error={isMissing ? t('forms.required') : undefined}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            value={reference}
                            maxLength={100}
                            autoComplete="off"
                            onChange={(event) => {
                                setReference(event.target.value);
                                setMissing(false);
                            }}
                        />
                    )}
                </FormField>
            ) : null}
        </DecisionDialog>
    );
}
