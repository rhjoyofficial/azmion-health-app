// The page "AI" of the office (AD-31, plan-WP-20): is it there, what is switched on, what it did and cost.
// A switch is changed on its own page under Settings, where the reason, the history and the second step are.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    AdminAiPage,
    AiState,
    AiSwitch,
    AiUsageRow,
} from '@/types/ai-pages';

const KNOWN = [
    'doctor.brief',
    'doctor.drafts',
    'doctor.voice_note_summary',
    'evaluation',
];

const nameOf = (t: Translate, capability: string) =>
    t(
        `admin_ai.capability.${KNOWN.includes(capability) ? capability : 'other'}`,
    );

const linkLook =
    'inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4';

export default function AiOffice({
    month,
    previousUrl,
    nextUrl,
    usage,
    state,
    switches,
    changesUrl,
    testUrl,
}: AdminAiPage) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();

    return (
        <AdminPage
            title={t('admin_ai.title')}
            description={t('admin_ai.description')}
            activeKey="ai"
            dialog={dialog}
        >
            {state === null ? null : <Standing state={state} />}
            {testUrl === null || state === null ? null : (
                <Try
                    last={state.lastTest}
                    send={(onFinish) =>
                        run({ method: 'post', url: testUrl }, { onFinish })
                    }
                />
            )}
            {changesUrl === null ? null : (
                <Link href={changesUrl} className={linkLook}>
                    {t('admin_ai.changes.title')}
                </Link>
            )}
            {switches === null ? null : <Switches switches={switches} />}
            {usage === null ? null : (
                <Usage
                    month={month}
                    previousUrl={previousUrl}
                    nextUrl={nextUrl}
                    rows={usage}
                />
            )}
        </AdminPage>
    );
}

function Standing({ state }: { state: AiState }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('admin_ai.state.title')}>
            <Alert
                tone={state.isThere ? 'success' : 'warning'}
                title={t(
                    state.isThere
                        ? 'admin_ai.state.there'
                        : 'admin_ai.state.away',
                )}
            />
            {state.isPractice ? (
                <Alert tone="info" title={t('admin_ai.state.practice')} />
            ) : null}
            {state.mayAnswer ? null : (
                <Alert tone="warning" title={t('admin_ai.state.not_allowed')} />
            )}
            {state.stopped.length === 0 ? null : (
                <Alert
                    tone="warning"
                    title={t('admin_ai.state.stopped', {
                        what: state.stopped
                            .map((one) => nameOf(t, one))
                            .join(', '),
                    })}
                />
            )}
            <h3 className="text-h3 text-text-primary">
                {t('admin_ai.state.today')}
            </h3>
            <ul className="flex flex-col gap-3">
                {state.today.map((row) => (
                    <li key={row.capability} className="flex flex-col gap-1">
                        <span className="text-label text-text-secondary">
                            {nameOf(t, row.capability)}
                        </span>
                        <span className="text-body text-text-primary tabular-nums">
                            {t('admin_ai.state.spent', {
                                spent: format.money(row.spentTaka),
                                budget: format.money(row.budgetTaka),
                            })}
                        </span>
                        {row.isReached ? (
                            <Badge tone="warning" className="self-start">
                                {t('admin_ai.state.reached')}
                            </Badge>
                        ) : null}
                    </li>
                ))}
            </ul>
        </AdminCard>
    );
}

function Try({
    last,
    send,
}: {
    last: AiState['lastTest'];
    send: (onFinish: () => void) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [isSending, setIsSending] = useState(false);

    return (
        <AdminCard
            title={t('admin_ai.test.title')}
            description={t('admin_ai.test.help')}
        >
            <Button
                variant="secondary"
                className="self-start"
                loading={isSending}
                onClick={() => {
                    setIsSending(true);
                    send(() => setIsSending(false));
                }}
            >
                {t('admin_ai.test.button')}
            </Button>
            {last === null || last.at === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('admin_ai.test.last', {
                        at: format.dateTime(last.at),
                        result: t(`admin_ai.test.result.${last.status}`),
                    })}
                </p>
            )}
        </AdminCard>
    );
}

function Switches({ switches }: { switches: AiSwitch[] }) {
    const { t } = useI18n();

    return (
        <AdminCard title={t('admin_ai.switches.title')}>
            <ul className="flex flex-col divide-y divide-border-default">
                {switches.map((one) => (
                    <li
                        key={one.key}
                        className="flex flex-wrap items-center justify-between gap-3 py-3"
                    >
                        <span className="flex min-w-0 flex-wrap items-center gap-2 text-body text-text-primary">
                            {one.label}
                            {one.isOn === null ? null : (
                                <Badge tone={one.isOn ? 'success' : 'neutral'}>
                                    {t(
                                        one.isOn
                                            ? 'admin_ai.switches.on'
                                            : 'admin_ai.switches.off',
                                    )}
                                </Badge>
                            )}
                        </span>
                        {one.url === null ? null : (
                            <Link
                                href={one.url}
                                aria-label={t('admin_ai.switches.change_what', {
                                    what: one.label,
                                })}
                                className={linkLook}
                            >
                                {t('admin_ai.switches.change')}
                            </Link>
                        )}
                    </li>
                ))}
            </ul>
        </AdminCard>
    );
}

function Usage({
    month,
    previousUrl,
    nextUrl,
    rows,
}: {
    month: string;
    previousUrl: string;
    nextUrl: string | null;
    rows: AiUsageRow[];
}) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const [year = '', number = ''] = month.split('-');
    const total = rows.reduce((sum, row) => sum + row.costTaka, 0);

    return (
        <AdminCard title={t('admin_ai.usage.title')}>
            <div className="flex flex-wrap items-center gap-4">
                <Link href={previousUrl} className={linkLook}>
                    {t('admin_ai.usage.previous')}
                </Link>
                <p className="text-body-strong text-text-primary">
                    {t('admin_ai.usage.month', {
                        month: applyDigits(`${number}/${year}`, digits),
                    })}
                </p>
                {nextUrl === null ? null : (
                    <Link href={nextUrl} className={linkLook}>
                        {t('admin_ai.usage.next')}
                    </Link>
                )}
            </div>
            {rows.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('admin_ai.usage.empty')}
                </p>
            ) : (
                <ul className="flex flex-col divide-y divide-border-default">
                    {rows.map((row) => (
                        <li
                            key={row.capability}
                            className="flex flex-col gap-1 py-3"
                        >
                            <span className="text-body-strong text-text-primary">
                                {nameOf(t, row.capability)}
                            </span>
                            <span className="text-body text-text-secondary tabular-nums">
                                {t('admin_ai.usage.jobs')}:{' '}
                                {format.number(row.jobs)} ·{' '}
                                {t('admin_ai.usage.failed')}:{' '}
                                {format.number(row.failed)} ·{' '}
                                {t('admin_ai.usage.cost')}:{' '}
                                {format.money(row.costTaka)}
                            </span>
                        </li>
                    ))}
                    <li className="py-3 text-body-strong text-text-primary tabular-nums">
                        {t('admin_ai.usage.total')}: {format.money(total)}
                    </li>
                </ul>
            )}
        </AdminCard>
    );
}
