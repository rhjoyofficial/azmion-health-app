// One line of the list of misuse with the people behind it (plan-WP-25, AD-24). A decision needs a note and does nothing else: no button
// here locks anybody.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { FraudDecision, FraudLine, FraudSignalPage } from './types';

type Decision = 'dismissed' | 'confirmed';

export default function FraudSignal({
    line,
    people,
    morePeople,
    isOwnSide,
    isNobodyFound,
    decision,
    decideUrl,
    noteMin,
    quietDays,
}: FraudSignalPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [asking, setAsking] = useState<Decision | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    const households = [...new Set(people.map((one) => one.household))];

    const decide = (note?: string) => {
        if (asking === null || decideUrl === null || busy) {
            return;
        }

        setBusy(true);
        setFailure(null);
        run(
            {
                method: 'post',
                url: decideUrl,
                data: { as: asking, note: note ?? '' },
            },
            {
                onSuccess: () => setAsking(null),
                onDeferred: () => setAsking(null),
                onError: (failed) => {
                    setAsking(null);
                    setFailure(
                        String(
                            Object.values(failed)[0] ??
                                t('admin_fraud.not_done'),
                        ),
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <AdminPage
            title={t(`admin_fraud.signal.${line.signal}`)}
            description={t(
                line.signal === 'otp_flood'
                    ? `admin_fraud.text.otp_flood.${line.kind ?? 'number'}`
                    : `admin_fraud.text.${line.signal}`,
            )}
            back={{ href: '/admin/fraud', label: t('admin_fraud.back') }}
            activeKey="fraud"
            dialog={dialog}
        >
            {failure ? <Alert tone="danger" title={failure} announce /> : null}
            {line.isAboutDevice ? (
                <Alert tone="info" title={t('admin_fraud.hint')} />
            ) : null}
            <Found line={line} />
            <AdminCard title={t('admin_fraud.people')}>
                {isOwnSide ? <p>{t('admin_fraud.own_side')}</p> : null}
                {isNobodyFound ? (
                    <Alert
                        tone="warning"
                        title={t('admin_fraud.people.not_found')}
                    />
                ) : null}
                {!isOwnSide && !isNobodyFound && people.length === 0 ? (
                    <p>{t('admin_fraud.people.none')}</p>
                ) : null}
                {people.length > 0 ? (
                    <ul className="flex flex-col gap-4">
                        {households.map((household) => (
                            <li key={household} className="flex flex-col gap-1">
                                <span className="text-small text-text-secondary">
                                    {t('admin_fraud.household', {
                                        number: format.number(household),
                                    })}
                                </span>
                                {people
                                    .filter(
                                        (one) => one.household === household,
                                    )
                                    .map((one, place) => (
                                        <span
                                            key={`${one.name}-${String(place)}`}
                                            className="break-words"
                                        >
                                            {one.name}
                                        </span>
                                    ))}
                            </li>
                        ))}
                    </ul>
                ) : null}
                {morePeople > 0 ? (
                    <p>
                        {t('admin_fraud.more', {
                            count: format.number(morePeople),
                        })}
                    </p>
                ) : null}
            </AdminCard>
            {decision ? (
                <Decided decision={decision} status={line.status} />
            ) : null}
            {decideUrl ? (
                <AdminCard
                    title={t('admin_fraud.decide.title')}
                    description={t('admin_fraud.decide.body')}
                >
                    <div className="flex flex-wrap gap-3">
                        <Button
                            variant="secondary"
                            onClick={() => setAsking('dismissed')}
                        >
                            {t('admin_fraud.decide.dismissed')}
                        </Button>
                        <Button
                            variant="secondary"
                            onClick={() => setAsking('confirmed')}
                        >
                            {t('admin_fraud.decide.confirmed')}
                        </Button>
                    </div>
                </AdminCard>
            ) : null}
            <ConfirmDialog
                open={asking !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setAsking(null);
                    }
                }}
                title={asking ? t(`admin_fraud.dialog.${asking}`) : ''}
                description={t('admin_fraud.dialog.body', {
                    days: format.number(quietDays),
                })}
                confirmLabel={asking ? t(`admin_fraud.decide.${asking}`) : ''}
                reasonRequired={{
                    minLength: noteMin,
                    maxLength: 500,
                    label: t('admin_fraud.note.label'),
                    hint: t('admin_fraud.note.hint'),
                }}
                busy={busy}
                onConfirm={decide}
            />
        </AdminPage>
    );
}

function Found({ line }: { line: FraudLine }) {
    const { t } = useI18n();
    const format = useFormat();
    const rows: [string, string][] = [
        [t('admin_fraud.column.amount'), format.number(line.amount)],
        ...line.facts.map((fact): [string, string] => [
            t(`admin_fraud.fact.${fact.key}`),
            format.number(fact.value),
        ]),
        ...(line.network
            ? [[t('admin_fraud.network'), line.network] as [string, string]]
            : []),
        [
            t('admin_fraud.column.times'),
            t('admin_fraud.times', { count: format.number(line.times) }),
        ],
        [t('admin_fraud.column.first'), format.dateTime(line.firstAt)],
        [t('admin_fraud.column.last'), format.dateTime(line.lastAt)],
    ];

    return (
        <AdminCard title={t('admin_fraud.what')}>
            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                {rows.map(([name, value]) => (
                    <div key={name} className="flex min-w-0 flex-col">
                        <dt className="text-small text-text-secondary">
                            {name}
                        </dt>
                        <dd className="break-words">{value}</dd>
                    </div>
                ))}
            </dl>
        </AdminCard>
    );
}

function Decided({
    decision,
    status,
}: {
    decision: FraudDecision;
    status: FraudLine['status'];
}) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard
            title={`${t('admin_fraud.decided')}: ${t(`admin_fraud.status.${status}`)}`}
        >
            {decision.at ? (
                <p className="text-small text-text-secondary">
                    {t('admin_fraud.decided.by', {
                        who: decision.byName ?? t('admin_fraud.decided.nobody'),
                        when: format.dateTime(decision.at),
                    })}
                </p>
            ) : null}
            {decision.note ? (
                <p className="break-words">{decision.note}</p>
            ) : null}
            {decision.quietUntil ? (
                <p className="text-small text-text-secondary">
                    {t('admin_fraud.decided.quiet', {
                        when: format.dateTime(decision.quietUntil),
                    })}
                </p>
            ) : null}
        </AdminCard>
    );
}
