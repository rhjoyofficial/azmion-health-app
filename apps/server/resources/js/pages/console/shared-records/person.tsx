// The papers one patient shares with this doctor (plan-WP-18 decision 42). The page never says that
// there are others. When the server says that the share is over, every name leaves the screen.
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DataTable } from '@/kit/data/data-table';
import { DateText, NumberText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { SharedPersonPageProps } from '@/types/vault-pages';
import { CONSOLE, SharedColumn, SharingOver } from './parts/frame';
import { PaperKind } from './parts/paper-kind';
import { useListCheck } from './parts/share-check';

export default function SharedPerson({
    personName,
    items,
    backUrl,
}: SharedPersonPageProps) {
    const { t } = useI18n();
    const { refusal, lost } = useListCheck('items', 'personName');
    const tab = t('console_vault.papers.tab');
    const back = { href: backUrl, label: t('console_vault.papers.back') };

    if (refusal) {
        return (
            <AuthWorkArea {...CONSOLE} title={tab}>
                <SharingOver
                    refusal={refusal}
                    what="person"
                    tab={tab}
                    back={back}
                />
            </AuthWorkArea>
        );
    }

    return (
        <AuthWorkArea
            {...CONSOLE}
            title={t('console_vault.papers.title', { name: personName })}
        >
            <SharedColumn
                tab={tab}
                back={back}
                intro={t('console_vault.papers.intro')}
            >
                {lost ? (
                    <Alert
                        tone="info"
                        announce
                        title={t('console_vault.papers.lost')}
                    >
                        {t('console_vault.papers.lost_hint')}
                    </Alert>
                ) : null}
                <DataTable
                    prop="items"
                    data={items}
                    caption={t('console_vault.papers.caption')}
                    captionHidden
                    getRowId={(row) => row.url}
                    rowHref={(row) => row.url}
                    columns={[
                        {
                            key: 'title',
                            header: t('console_vault.papers.name'),
                            priority: 1,
                            cell: ({ title }) => (
                                <span className="flex min-h-touch items-center">
                                    <span className="min-w-0 text-body-strong break-words">
                                        {title}
                                    </span>
                                </span>
                            ),
                        },
                        {
                            key: 'kind',
                            header: t('console_vault.papers.kind'),
                            priority: 2,
                            cell: ({ kind }) => <PaperKind kind={kind} />,
                        },
                        {
                            key: 'date',
                            header: t('console_vault.papers.date'),
                            priority: 3,
                            cell: ({ occurredOn }) => (
                                <DateText value={occurredOn} />
                            ),
                        },
                        {
                            key: 'pages',
                            header: t('console_vault.papers.pages'),
                            priority: 4,
                            cell: ({ pageCount }) => (
                                <NumberText value={pageCount} />
                            ),
                        },
                    ]}
                />
            </SharedColumn>
        </AuthWorkArea>
    );
}
