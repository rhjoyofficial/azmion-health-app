// The discount codes (plan-WP-14 decision 8): what each one gives, how often it was used, what it can cost. A
// code is never changed: it goes on and off, gets more uses or another last day. No name of a patient stands here.
import { Plus, TicketPercent } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { CouponRow, CouponState, CouponsPage } from '@/types/perks-pages';
import {
    DecideNews,
    DecisionDialog,
    Fact,
    cardClass,
    useDecide,
} from '../money/parts';
import type { Decide } from '../money/parts';
import { NewCoupon } from './cards/new-coupon';
import {
    PerkTabs,
    WholeField,
    useDiscountWords,
    usePurposes,
    wholeOf,
} from './parts';

const ALLOWED = { filters: [], sorts: [] } as const;

const tones: Record<CouponState, BadgeTone> = {
    on: 'success',
    off: 'neutral',
    over: 'neutral',
};

type Way = 'on' | 'off' | 'uses' | 'end';

export default function Coupons({
    coupons,
    makeUrl,
    isPaused,
    today,
    aloneUpToTaka,
    example,
}: CouponsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const decide = useDecide();
    const { run, dialog } = useAdminRun();
    const [isMaking, setMaking] = useState(false);
    const [asked, setAsked] = useState<{ row: CouponRow; way: Way } | null>(
        null,
    );
    const list = useCursorList<CouponRow>(
        'coupons',
        { ...coupons, links: {} },
        ALLOWED,
    );

    return (
        <AdminPage
            title={t('perks_admin.coupons.title')}
            description={t('perks_admin.coupons.description')}
            activeKey="perks"
            dialog={
                <>
                    {decide.dialog}
                    {dialog}
                </>
            }
            actions={
                makeUrl === null ? undefined : (
                    <Button icon={Plus} onClick={() => setMaking(true)}>
                        {t('perks_admin.coupons.new')}
                    </Button>
                )
            }
        >
            <DecideNews decide={decide} />
            <PerkTabs current="coupons" />
            {isPaused ? (
                <Alert tone="warning" title={t('perks_admin.coupons.paused')} />
            ) : null}
            <p className="text-body text-text-secondary">
                {t('perks_admin.coupons.alone_up_to', {
                    taka: format.money(aloneUpToTaka),
                })}
            </p>
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={TicketPercent}
                    title={t('perks_admin.coupons.none_title')}
                    message={t('perks_admin.coupons.none')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((row) => (
                        <li key={row.id}>
                            <CouponCard
                                row={row}
                                onAsk={(way) => {
                                    decide.reset();
                                    setAsked({ row, way });
                                }}
                            />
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
            {asked === null ? null : (
                <AskDialog
                    key={`${asked.row.id}-${asked.way}`}
                    {...asked}
                    today={today}
                    decide={decide}
                    onClose={() => setAsked(null)}
                />
            )}
            {isMaking && makeUrl !== null ? (
                <NewCoupon
                    url={makeUrl}
                    today={today}
                    example={example}
                    aloneUpToTaka={aloneUpToTaka}
                    run={run}
                    onClose={() => setMaking(false)}
                />
            ) : null}
        </AdminPage>
    );
}

function CouponCard({
    row,
    onAsk,
}: {
    row: CouponRow;
    onAsk: (way: Way) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const discount = useDiscountWords();
    const purposes = usePurposes();
    const buttons = (
        [
            ['on', row.onUrl],
            ['uses', row.usesUrl],
            ['end', row.endUrl],
            ['off', row.offUrl],
        ] as const
    ).filter(([, url]) => url !== null);

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h2 className="text-h3 wrap-anywhere text-text-primary">
                    {row.code}
                </h2>
                <Badge tone={row.isWaiting ? 'warning' : tones[row.state]}>
                    {t(
                        row.isWaiting
                            ? 'perks_admin.waits'
                            : `perks_admin.state.${row.state}`,
                    )}
                </Badge>
            </div>
            <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <Fact label={t('perks_admin.field.discount')}>
                    {discount(row.percentBp, row.takaOff ?? row.mostTaka)}
                </Fact>
                <Fact label={t('perks_admin.field.applies_to')}>
                    {purposes(row.appliesTo)}
                </Fact>
                <Fact label={t('perks_admin.field.min_spend')}>
                    {row.minSpendTaka === 0
                        ? t('perks_admin.no_min_spend')
                        : format.money(row.minSpendTaka)}
                </Fact>
                <Fact label={t('perks_admin.field.days')}>
                    {t('perks_admin.from_until', {
                        from: format.date(row.from),
                        until: format.date(row.until),
                    })}
                </Fact>
                <Fact label={t('perks_admin.field.used')}>
                    {row.mostUses === null
                        ? format.number(row.uses)
                        : t('perks_admin.used_of', {
                              uses: format.number(row.uses),
                              most: format.number(row.mostUses),
                          })}
                </Fact>
                <Fact label={t('perks_admin.field.given')}>
                    {row.canCostTaka === null
                        ? format.money(row.givenTaka)
                        : t('perks_admin.given_of', {
                              given: format.money(row.givenTaka),
                              most: format.money(row.canCostTaka),
                          })}
                </Fact>
            </dl>
            {row.isWaiting ? (
                <p className="text-body text-text-primary">
                    {t('perks_admin.waits_body')}
                </p>
            ) : null}
            <div className="flex flex-wrap gap-3 empty:hidden">
                {buttons.map(([way]) => (
                    <Button
                        key={way}
                        variant="secondary"
                        className="max-sm:w-full"
                        aria-label={t(`perks_admin.press.${way}_of`, {
                            name: row.code,
                        })}
                        onClick={() => onAsk(way)}
                    >
                        {t(`perks_admin.press.${way}`)}
                    </Button>
                ))}
            </div>
        </article>
    );
}

function AskDialog({
    row,
    way,
    today,
    decide,
    onClose,
}: {
    row: CouponRow;
    way: Way;
    today: string;
    decide: Decide;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [uses, setUses] = useState('');
    const [day, setDay] = useState<string | null>(row.until);
    const [wrong, setWrong] = useState<string>();
    const name = row.code;
    const confirm = (note: string | undefined) => {
        const more = wholeOf(uses, (row.mostUses ?? 0) + 1, 1000000);

        if (way === 'uses' && (more === null || Number.isNaN(more))) {
            setWrong(
                t('perks_admin.wrong.more_uses', {
                    uses: format.number(row.mostUses ?? 0),
                }),
            );

            return;
        }

        if (way === 'end' && day === null) {
            setWrong(t('perks_admin.wrong.day'));

            return;
        }

        decide.send(
            row[`${way}Url`] ?? '',
            {
                note: note ?? '',
                ...(way === 'uses' ? { max_uses: more } : {}),
                ...(way === 'end' ? { valid_to: day } : {}),
            },
            onClose,
        );
    };

    return (
        <DecisionDialog
            decide={decide}
            open
            onOpenChange={(open) => (open ? null : onClose())}
            tone={way === 'off' ? 'danger' : 'confirm'}
            title={t(`perks_admin.press.${way}_of`, { name })}
            description={t(`perks_admin.press.${way}_body`, {
                taka: format.money(row.canCostTaka ?? 0),
            })}
            confirmLabel={t(`perks_admin.press.${way}`)}
            onConfirm={confirm}
        >
            {way === 'uses' ? (
                <WholeField
                    label={t('perks_admin.field.max_uses')}
                    value={uses}
                    onChange={setUses}
                    error={wrong}
                    required
                />
            ) : null}
            {way === 'end' ? (
                <FormField
                    label={t('perks_admin.field.valid_to')}
                    error={wrong}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            today={today}
                            value={day}
                            min={row.from}
                            onValueChange={(result) => setDay(result.value)}
                        />
                    )}
                </FormField>
            ) : null}
        </DecisionDialog>
    );
}
