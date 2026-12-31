// AD-48: one partner. What it is and where it goes, its price list, who works there, and our share, which two people decide.
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { OfficePartnerPage, PartnerLogin } from '@/types/service-pages';
import { PartnerFacts, STATUS_TONE } from './parts/facts';
import { LoginSheet } from './parts/login-sheet';
import { PriceList } from './parts/price-list';
import { ShareCard } from './parts/share-card';

type Asks =
    | { does: 'pause' | 'resume' | 'end'; url: string; version: string }
    | { does: 'remove'; url: string; login: PartnerLogin };

export default function Partner(props: OfficePartnerPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [asks, setAsks] = useState<Asks | null>(null);
    const [isAdding, setAdding] = useState(false);
    const [busy, setBusy] = useState(false);
    const { partner, actions } = props;

    const steps = (['pause', 'resume', 'end'] as const).flatMap((does) => {
        const url = actions[does];

        return url === null ? [] : [{ does, url, version: partner.version }];
    });

    return (
        <AdminPage
            title={partner.name}
            description={t(`partners.kind.${partner.kind}`)}
            activeKey="partners"
            back={{ href: props.listUrl, label: t('partners.back') }}
            dialog={dialog}
        >
            {errors.form ? (
                <Alert tone="warning" title={errors.form} announce />
            ) : null}
            <AdminCard title={t('partners.status')}>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge tone={STATUS_TONE[partner.status]}>
                        {t(`partners.status.${partner.status}`)}
                    </Badge>
                    <span className="text-body text-text-primary">
                        {t('partners.open_orders')}:{' '}
                        {format.number(partner.openOrders)}
                    </span>
                </div>
                <p className="text-body text-text-secondary">
                    {t(`partners.status_text.${partner.status}`)}
                </p>
                {steps.length === 0 ? null : (
                    <div className="flex flex-wrap gap-3">
                        {steps.map((step) => (
                            <Button
                                key={step.does}
                                variant={
                                    step.does === 'end' ? 'danger' : 'secondary'
                                }
                                onClick={() => setAsks(step)}
                            >
                                {t(`partners.${step.does}`)}
                            </Button>
                        ))}
                    </div>
                )}
            </AdminCard>
            <PartnerFacts
                partner={partner}
                areas={props.places}
                url={actions.save}
            />
            {props.prices === null ? null : (
                <PriceList
                    prices={props.prices}
                    version={partner.version}
                    addUrl={actions.addPrice}
                />
            )}
            <AdminCard title={t('partners.logins')}>
                {props.logins.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('partners.no_logins')}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {props.logins.map((login, index) => (
                            <li
                                key={login.removeUrl ?? index}
                                className="flex flex-wrap items-center justify-between gap-3"
                            >
                                <span className="text-body wrap-anywhere text-text-primary">
                                    {login.name ?? t('partners.no_name')}
                                    {login.phoneMasked === null
                                        ? null
                                        : `, ${login.phoneMasked}`}
                                    <span className="block text-caption text-text-secondary">
                                        {t('partners.since')}{' '}
                                        {format.date(login.since)}
                                    </span>
                                </span>
                                {login.removeUrl === null ? null : (
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        aria-label={`${t('partners.remove')}: ${login.name ?? login.phoneMasked ?? ''}`}
                                        onClick={() =>
                                            setAsks({
                                                does: 'remove',
                                                url: login.removeUrl ?? '',
                                                login,
                                            })
                                        }
                                    >
                                        {t('partners.remove')}
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {actions.addLogin === null ? null : (
                    <Button
                        variant="secondary"
                        className="self-start"
                        onClick={() => setAdding(true)}
                    >
                        {t('partners.add_login')}
                    </Button>
                )}
            </AdminCard>
            <ShareCard share={props.share} askUrl={actions.askShare} />
            {isAdding && actions.addLogin !== null ? (
                <LoginSheet
                    url={actions.addLogin}
                    onClose={() => setAdding(false)}
                />
            ) : null}
            <ConfirmDialog
                open={asks !== null}
                onOpenChange={(open) => (open ? null : setAsks(null))}
                tone={
                    asks?.does === 'end' || asks?.does === 'remove'
                        ? 'danger'
                        : 'confirm'
                }
                title={asks === null ? '' : t(`partners.${asks.does}_ask`)}
                description={
                    asks === null ? undefined : t(`partners.${asks.does}_text`)
                }
                confirmLabel={asks === null ? '' : t(`partners.${asks.does}`)}
                busy={busy}
                reasonRequired={{
                    minLength: 1,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => {
                    if (asks === null) {
                        return;
                    }

                    setBusy(true);
                    run(
                        {
                            method: 'post',
                            url: asks.url,
                            data:
                                asks.does === 'remove'
                                    ? { reason }
                                    : { reason, version: asks.version },
                        },
                        {
                            onSuccess: () => setAsks(null),
                            onError: () => setAsks(null),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            />
        </AdminPage>
    );
}
