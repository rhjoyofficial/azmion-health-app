// The loyalty steps and the tiers of the shop (plan-WP-14 decision 9). A step goes on, or gives more, only when a
// second person agrees; off, and less, one person does alone.
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    StepKind,
    StepList,
    StepRow,
    StepsPage,
} from '@/types/perks-pages';
import {
    DecideNews,
    DecisionDialog,
    Fact,
    cardClass,
    useDecide,
} from '../money/parts';
import type { Decide } from '../money/parts';
import { NamesOfStep, NewStep } from './cards/step-form';
import {
    PerkTabs,
    WholeField,
    useDiscountWords,
    usePurposes,
    wholeOf,
} from './parts';

type Way = 'on' | 'off' | 'terms';

export default function Steps({ loyalty, shop }: StepsPage) {
    const { t } = useI18n();
    const decide = useDecide();
    const { run, dialog } = useAdminRun();
    const [making, setMaking] = useState<{ kind: StepKind; url: string }>();
    const [naming, setNaming] = useState<StepRow>();
    const [asked, setAsked] = useState<{ row: StepRow; way: Way }>();
    const section = (kind: StepKind, list: StepList) => (
        <section className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t(`perks_admin.steps.${kind}`)}
                </h2>
                {list.makeUrl === null ? null : (
                    <Button
                        variant="secondary"
                        icon={Plus}
                        className="max-sm:w-full"
                        onClick={() =>
                            setMaking({ kind, url: list.makeUrl ?? '' })
                        }
                    >
                        {t(`perks_admin.steps.new_${kind}`)}
                    </Button>
                )}
            </div>
            <p className="text-body text-text-secondary">
                {t(`perks_admin.steps.${kind}_body`)}
            </p>
            {list.isPaused ? (
                <Alert
                    tone="warning"
                    title={t(`perks_admin.steps.${kind}_paused`)}
                />
            ) : null}
            {list.rows.length === 0 ? (
                <p className="text-body text-text-primary">
                    {t('perks_admin.steps.none')}
                </p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((row) => (
                        <li key={row.id}>
                            <StepCard
                                row={row}
                                onName={() => setNaming(row)}
                                onAsk={(way) => {
                                    decide.reset();
                                    setAsked({ row, way });
                                }}
                            />
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );

    return (
        <AdminPage
            title={t('perks_admin.steps.title')}
            description={t('perks_admin.steps.description')}
            activeKey="perks"
            dialog={
                <>
                    {decide.dialog}
                    {dialog}
                </>
            }
        >
            <DecideNews decide={decide} />
            <PerkTabs current="steps" />
            {section('loyalty', loyalty)}
            {section('shop', shop)}
            {asked === undefined ? null : (
                <AskDialog
                    key={`${asked.row.id}-${asked.way}`}
                    {...asked}
                    decide={decide}
                    onClose={() => setAsked(undefined)}
                />
            )}
            {making === undefined ? null : (
                <NewStep
                    {...making}
                    run={run}
                    onClose={() => setMaking(undefined)}
                />
            )}
            {naming === undefined ? null : (
                <NamesOfStep
                    row={naming}
                    run={run}
                    onClose={() => setNaming(undefined)}
                />
            )}
        </AdminPage>
    );
}

function StepCard({
    row,
    onAsk,
    onName,
}: {
    row: StepRow;
    onAsk: (way: Way) => void;
    onName: () => void;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const discount = useDiscountWords();
    const purposes = usePurposes();
    const name = locale === 'bn' ? row.nameBn : row.nameEn;
    const buttons = (
        [
            ['on', row.onUrl],
            ['terms', row.termsUrl],
            ['off', row.offUrl],
        ] as const
    ).filter(([, url]) => url !== null);

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h3 className="text-h3 wrap-anywhere text-text-primary">
                    {name}
                </h3>
                <Badge
                    tone={
                        row.isWaiting
                            ? 'warning'
                            : row.isOn
                              ? 'success'
                              : 'neutral'
                    }
                >
                    {t(
                        row.isWaiting
                            ? 'perks_admin.waits'
                            : `perks_admin.state.${row.isOn ? 'on' : 'off'}`,
                    )}
                </Badge>
            </div>
            <dl className="grid gap-3 sm:grid-cols-3">
                <Fact label={t('perks_admin.field.discount')}>
                    {discount(row.percentBp, row.mostTaka)}
                </Fact>
                <Fact label={t('perks_admin.field.applies_to')}>
                    {purposes(row.appliesTo)}
                </Fact>
                {row.measure === null ? null : (
                    <Fact label={t('perks_admin.field.who')}>
                        {t(`perks_admin.measure.${row.measure}_from`, {
                            from:
                                row.measure === 'spend_taka'
                                    ? format.money(row.threshold ?? 0)
                                    : format.number(row.threshold ?? 0),
                        })}
                    </Fact>
                )}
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
                        aria-label={t(`perks_admin.press.${way}_of`, { name })}
                        onClick={() => onAsk(way)}
                    >
                        {t(`perks_admin.press.${way}`)}
                    </Button>
                ))}
                {row.namesUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        aria-label={t('perks_admin.press.names_of', { name })}
                        onClick={onName}
                    >
                        {t('perks_admin.press.names')}
                    </Button>
                )}
            </div>
        </article>
    );
}

function AskDialog({
    row,
    way,
    decide,
    onClose,
}: {
    row: StepRow;
    way: Way;
    decide: Decide;
    onClose: () => void;
}) {
    const { t, locale } = useI18n();
    const [percent, setPercent] = useState(String(row.percentBp / 100));
    const [most, setMost] = useState(String(row.mostTaka ?? ''));
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const name = locale === 'bn' ? row.nameBn : row.nameEn;
    const confirm = (note: string | undefined) => {
        const part = wholeOf(percent, 1, 100);
        const taka = wholeOf(most, 1, 100000);

        if (way === 'terms') {
            const found = {
                ...(part === null || Number.isNaN(part)
                    ? { percent: t('perks_admin.wrong.percent') }
                    : {}),
                ...(taka !== null && Number.isNaN(taka)
                    ? { most: t('perks_admin.wrong.whole') }
                    : {}),
            };
            setWrong(found);

            if (Object.keys(found).length > 0) {
                return;
            }
        }

        decide.send(
            row[`${way}Url`] ?? '',
            {
                note: note ?? '',
                ...(way === 'terms'
                    ? {
                          discount_bp: (part ?? 0) * 100,
                          max_discount_taka: taka,
                      }
                    : {}),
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
            description={t(`perks_admin.press.step_${way}_body`)}
            confirmLabel={t(`perks_admin.press.${way}`)}
            onConfirm={confirm}
        >
            {way === 'terms' ? (
                <>
                    <WholeField
                        label={t('perks_admin.field.percent')}
                        value={percent}
                        onChange={setPercent}
                        error={wrong.percent}
                        required
                    />
                    <WholeField
                        label={t('perks_admin.field.max_discount')}
                        hint={t('perks_admin.hint.max_discount')}
                        value={most}
                        onChange={setMost}
                        error={wrong.most}
                    />
                </>
            ) : null}
        </DecisionDialog>
    );
}
