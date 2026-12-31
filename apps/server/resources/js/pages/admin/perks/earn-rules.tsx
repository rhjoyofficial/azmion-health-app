// The rules for earning tokens (WP-14c). A rule is born off; on needs a second person, off does not. What a rule
// gives never changes: other terms are another rule. Every press sends the version of the page it was made on.
import { Coins, Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { EarnRuleRow, EarnRulesPage } from '@/types/perks-pages';
import {
    DecideNews,
    DecisionDialog,
    Fact,
    cardClass,
    useDecide,
} from '../money/parts';
import { NewEarnRule } from './cards/new-earn-rule';
import { PerkTabs } from './parts';

const ALLOWED = { filters: [], sorts: [] } as const;

type Way = 'on' | 'off';

export default function EarnRules({
    rules,
    makeUrl,
    today,
    defaultPerTaka,
    mostBp,
    specialities,
}: EarnRulesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const decide = useDecide();
    const { run, dialog } = useAdminRun();
    const [isMaking, setMaking] = useState(false);
    const [asked, setAsked] = useState<{ id: string; way: Way }>();
    const list = useCursorList<EarnRuleRow>(
        'rules',
        { ...rules, links: {} },
        ALLOWED,
    );
    // By its id: after "somebody else changed this" the window works on the row as it is now.
    const row = list.rows.find((one) => one.id === asked?.id);

    return (
        <AdminPage
            title={t('perks_admin.rules.title')}
            description={t('perks_admin.rules.description')}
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
                        {t('perks_admin.rules.new')}
                    </Button>
                )
            }
        >
            <DecideNews decide={decide} />
            <PerkTabs current="earn_rules" />
            <p className="text-body text-text-secondary">
                {t('perks_admin.rules.default', {
                    tokens: format.number(defaultPerTaka),
                    share: format.share(mostBp),
                })}
            </p>
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={Coins}
                    title={t('perks_admin.rules.none_title')}
                    message={t('perks_admin.rules.none')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((one) => (
                        <li key={one.id}>
                            <RuleCard
                                row={one}
                                onAsk={(way) => {
                                    decide.reset();
                                    setAsked({ id: one.id, way });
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
            {asked === undefined || row === undefined ? null : (
                <DecisionDialog
                    key={`${asked.id}-${asked.way}`}
                    decide={decide}
                    open
                    onOpenChange={(open) => (open ? null : setAsked(undefined))}
                    tone={asked.way === 'off' ? 'danger' : 'confirm'}
                    title={t(`perks_admin.press.${asked.way}_of`, {
                        name: row.name,
                    })}
                    description={t(`perks_admin.press.rule_${asked.way}_body`)}
                    confirmLabel={t(`perks_admin.press.${asked.way}`)}
                    onConfirm={(note) =>
                        decide.send(
                            row[`${asked.way}Url`] ?? '',
                            { note: note ?? '', version: row.version },
                            () => setAsked(undefined),
                        )
                    }
                />
            )}
            {isMaking && makeUrl !== null ? (
                <NewEarnRule
                    url={makeUrl}
                    today={today}
                    specialities={specialities}
                    run={run}
                    onClose={() => setMaking(false)}
                />
            ) : null}
        </AdminPage>
    );
}

function RuleCard({
    row,
    onAsk,
}: {
    row: EarnRuleRow;
    onAsk: (way: Way) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const state = row.isOver ? 'over' : row.isOn ? 'on' : 'off';
    const whom = [
        row.bookingKind === null
            ? null
            : t(`perks_admin.booking_kind.${row.bookingKind}`),
        row.mode === null ? null : t(`perks_admin.mode.${row.mode}`),
        row.speciality,
        row.isForDoctor ? (row.doctor ?? t('perks_admin.rules.gone')) : null,
    ].filter((one) => one !== null);
    const [min, max] = [row.minTaka, row.maxTaka];

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h2 className="text-h3 wrap-anywhere text-text-primary">
                    {row.name}
                </h2>
                <Badge
                    tone={
                        row.isWaiting
                            ? 'warning'
                            : state === 'on'
                              ? 'success'
                              : 'neutral'
                    }
                >
                    {t(
                        row.isWaiting
                            ? 'perks_admin.waits'
                            : `perks_admin.state.${state}`,
                    )}
                </Badge>
            </div>
            <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <Fact label={t('perks_admin.field.gives')}>
                    {row.fixedTokens === null
                        ? t('perks_admin.gives.rate', {
                              tokens: format.number(row.tokensPerTaka ?? 0),
                          })
                        : t('perks_admin.gives.fixed', {
                              tokens: format.number(row.fixedTokens),
                          })}
                </Fact>
                <Fact label={t('perks_admin.field.example')}>
                    {t('perks_admin.rules.example', {
                        taka: format.money(row.exampleTaka),
                        tokens: format.number(row.exampleTokens),
                    })}
                </Fact>
                <Fact label={t('perks_admin.field.for_whom')}>
                    {whom.length === 0
                        ? t('perks_admin.rules.for_all')
                        : whom.join(', ')}
                </Fact>
                <Fact label={t('perks_admin.field.paid')}>
                    {min === null && max === null
                        ? t('perks_admin.rules.any_price')
                        : max === null
                          ? t('perks_admin.rules.from_price', {
                                from: format.money(min ?? 0),
                            })
                          : t('perks_admin.rules.price_between', {
                                from: format.money(min ?? 0),
                                to: format.money(max),
                            })}
                </Fact>
                <Fact label={t('perks_admin.field.days')}>
                    {row.until === null
                        ? t('perks_admin.rules.from_day', {
                              from: format.date(row.from),
                          })
                        : t('perks_admin.from_until', {
                              from: format.date(row.from),
                              until: format.date(row.until),
                          })}
                </Fact>
                <Fact label={t('perks_admin.field.priority')}>
                    {format.number(row.priority)}
                </Fact>
            </dl>
            {row.isWaiting ? (
                <p className="text-body text-text-primary">
                    {t('perks_admin.waits_body')}
                </p>
            ) : null}
            <div className="flex flex-wrap gap-3 empty:hidden">
                {(['on', 'off'] as const)
                    .filter((way) => row[`${way}Url`] !== null)
                    .map((way) => (
                        <Button
                            key={way}
                            variant="secondary"
                            className="max-sm:w-full"
                            aria-label={t(`perks_admin.press.${way}_of`, {
                                name: row.name,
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
