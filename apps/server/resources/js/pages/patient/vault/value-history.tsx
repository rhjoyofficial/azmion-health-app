// One kind of value through time (plan-WP-18 decision 29), the newest first, each with its marks and the range its own report prints.
// There is no chart: that is a later question.
import { Link } from '@inertiajs/react';
import { Activity } from 'lucide-react';
import { useState } from 'react';
import { useBusy, usePlainRun, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { ValueView } from '@/kit/vault/value-view';
import { VaultFrame } from '@/kit/vault/vault-frame';
import type { ValueRow, VaultValueHistoryPageProps } from '@/types/vault-pages';
import { AlertBanner } from './parts/alert-banner';

const ALLOWED = { filters: [], sorts: [] };

export default function VaultValueHistory(props: VaultValueHistoryPageProps) {
    const { t } = useI18n();
    const list = useCursorList<ValueRow>('values', props.values, ALLOWED);
    const { busy, send } = useBusy(usePlainRun());
    const [deleteUrl, setDeleteUrl] = useState<string | null>(null);

    return (
        <VaultFrame
            title={t('vault_pages.values.history_of', {
                value: props.name,
                name: props.personName,
            })}
            documentTitle={t('vault_pages.values.history_title')}
            barName={props.barName}
            backUrl={props.backUrl}
            backLabel={t('vault_pages.values.back')}
        >
            <AlertBanner alertUrl={props.alertUrl} />
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={Activity}
                    title={t('vault_pages.values.empty')}
                    message={t('vault_pages.values.empty_hint')}
                />
            ) : (
                <ul aria-label={props.name} className="flex flex-col gap-3">
                    {list.rows.map((value, index) => (
                        <li
                            key={
                                value.deleteUrl ??
                                `${value.observedAt} ${value.number} ${index}`
                            }
                            className="min-w-0 rounded-lg border border-border-default bg-surface-card p-4"
                        >
                            <ValueView value={value}>
                                {value.paperUrl || value.deleteUrl ? (
                                    <div className="flex flex-wrap gap-3">
                                        {value.paperUrl ? (
                                            <Button
                                                asChild
                                                variant="secondary"
                                                className={wrapButton}
                                            >
                                                <Link href={value.paperUrl}>
                                                    {t(
                                                        'vault_pages.values.open_paper',
                                                    )}
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {value.deleteUrl ? (
                                            <Button
                                                variant="secondary"
                                                className={wrapButton}
                                                onClick={() =>
                                                    setDeleteUrl(
                                                        value.deleteUrl,
                                                    )
                                                }
                                            >
                                                {t('vault_pages.values.delete')}
                                            </Button>
                                        ) : null}
                                    </div>
                                ) : null}
                            </ValueView>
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
            <ConfirmDialog
                open={deleteUrl !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleteUrl(null);
                    }
                }}
                tone="danger"
                title={t('vault_pages.values.delete_title')}
                description={t('vault_pages.values.delete_body')}
                confirmLabel={t('vault_pages.values.delete_confirm')}
                cancelLabel={t('vault_pages.values.delete_cancel')}
                busy={busy}
                onConfirm={() => {
                    if (deleteUrl !== null) {
                        send(
                            { method: 'delete', url: deleteUrl },
                            { onFinish: () => setDeleteUrl(null) },
                        );
                    }
                }}
            />
        </VaultFrame>
    );
}
