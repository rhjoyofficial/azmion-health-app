// Requests for a recording after its time (FR-ADM-05, plan-WP-16 decision 36): the medical lead or the admin decides, the office opens
// the recording for the patient's side again. Nobody watches anything here.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    RecordingRequestRow,
    RecordingRequestsPage,
} from '@/types/recording-pages';

const REASON = { minLength: 10, maxLength: 500 };

type Asked = { row: RecordingRequestRow; what: 'yes' | 'no' | 'deliver' };

export default function RecordingRequests({ requests }: RecordingRequestsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [asked, setAsked] = useState<Asked | null>(null);
    const [isBusy, setIsBusy] = useState(false);

    const answer = (reason?: string) => {
        const url =
            asked?.what === 'deliver'
                ? asked.row.deliverUrl
                : asked?.row.decideUrl;

        if (asked === null || url == null || isBusy) {
            return;
        }
        setIsBusy(true);
        run(
            {
                method: 'post',
                url,
                data:
                    asked.what === 'deliver'
                        ? {}
                        : { yes: asked.what === 'yes', reason: reason ?? '' },
            },
            {
                onSuccess: () => setAsked(null),
                onDeferred: () => setAsked(null),
                onError: () => setAsked(null),
                onFinish: () => setIsBusy(false),
            },
        );
    };

    const columns: Column<RecordingRequestRow>[] = [
        {
            key: 'patient',
            header: t('recording_office.requests.patient'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col gap-1">
                    {row.isOwn
                        ? t('recording_office.requests.own')
                        : row.patient}
                    {row.consultAt === null ? null : (
                        <span className="text-small text-text-secondary">
                            {format.dateTime(row.consultAt)}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'reason',
            header: t('recording_office.reason'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-col gap-1 whitespace-pre-wrap">
                    {row.reason}
                    {row.answer === null ? null : (
                        <span className="text-small text-text-secondary">
                            {t('recording_office.requests.answer', {
                                answer: row.answer,
                            })}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'asked',
            header: t('recording_office.requests.asked'),
            priority: 4,
            cell: (row) => format.dateTime(row.askedAt),
        },
        {
            key: 'state',
            header: t('recording_office.state'),
            priority: 3,
            cell: (row) => (
                <Badge
                    tone={
                        row.status === 'requested' || row.status === 'approved'
                            ? 'warning'
                            : 'neutral'
                    }
                >
                    {t(`recording_office.requests.is.${row.status}`)}
                </Badge>
            ),
        },
        {
            key: 'action',
            header: t('recording_office.requests.action'),
            align: 'end',
            priority: 1,
            cell: (row) => (
                <span className="flex flex-wrap justify-end gap-2">
                    {row.decideUrl === null ? null : (
                        <>
                            <Button
                                size="sm"
                                onClick={() => setAsked({ row, what: 'yes' })}
                            >
                                {t('recording_office.requests.yes')}
                            </Button>
                            <Button
                                variant="secondary"
                                size="sm"
                                onClick={() => setAsked({ row, what: 'no' })}
                            >
                                {t('recording_office.requests.no')}
                            </Button>
                        </>
                    )}
                    {row.deliverUrl === null ? null : (
                        <Button
                            size="sm"
                            onClick={() => setAsked({ row, what: 'deliver' })}
                        >
                            {t('recording_office.requests.deliver')}
                        </Button>
                    )}
                </span>
            ),
        },
    ];

    return (
        <AdminPage
            title={t('recording_office.requests.title')}
            description={t('recording_office.requests.description')}
            dialog={dialog}
        >
            <DataTable
                prop="requests"
                data={requests}
                columns={columns}
                caption={t('recording_office.requests.title')}
                captionHidden
                getRowId={(row) => row.requestId}
                empty={{
                    title: t('recording_office.requests.none'),
                    message: t('recording_office.requests.none_message'),
                }}
            />
            <ConfirmDialog
                open={asked !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setAsked(null);
                    }
                }}
                title={t(
                    `recording_office.requests.sure.${asked?.what ?? 'yes'}`,
                )}
                description={asked?.row.patient}
                confirmLabel={t(
                    `recording_office.requests.${asked?.what ?? 'yes'}`,
                )}
                reasonRequired={asked?.what === 'deliver' ? undefined : REASON}
                busy={isBusy}
                onConfirm={answer}
            />
        </AdminPage>
    );
}
