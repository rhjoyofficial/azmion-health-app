// "Shared with me" (plan-WP-18 decision 42): the patients whose papers this doctor may open now, the
// soonest end first. A patient whose share has ended is not in the answer, and the page says nothing
// about that; only a row the doctor pressed gets a word (`lost`).
import { Lock } from 'lucide-react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DataTable } from '@/kit/data/data-table';
import { Avatar } from '@/kit/display/avatar';
import { DateText, NumberText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { WithdrawnPapers } from '@/kit/vault/withdrawn';
import type { SharedRecordsIndexPageProps } from '@/types/vault-pages';
import { CONSOLE, InPlace, SharedColumn, SharingOver } from './parts/frame';
import { useListCheck } from './parts/share-check';

export default function SharedRecordsIndex({
    people,
    mayRead,
    withdrawn,
}: SharedRecordsIndexPageProps) {
    const { t, digits } = useI18n();
    const { refusal, lost } = useListCheck('people');
    const title = t('console_vault.people.title');

    if (refusal) {
        return (
            <AuthWorkArea {...CONSOLE} title={title}>
                <SharingOver refusal={refusal} tab={title} />
            </AuthWorkArea>
        );
    }

    // Not approved now (suspended). "Nobody shares" would be untrue, so the list and its empty words go.
    if (!mayRead) {
        return (
            <AuthWorkArea {...CONSOLE} title={title}>
                <InPlace
                    tab={title}
                    icon={Lock}
                    title={t('console_vault.people.closed')}
                    message={t('console_vault.people.closed_hint')}
                />
            </AuthWorkArea>
        );
    }

    return (
        <AuthWorkArea {...CONSOLE} title={title}>
            <SharedColumn tab={title} intro={t('console_vault.people.intro')}>
                {lost ? (
                    <Alert
                        tone="info"
                        announce
                        title={t('console_vault.people.lost')}
                    />
                ) : null}
                <WithdrawnPapers
                    title={t('console_vault.withdrawn.title')}
                    why={t('console_vault.withdrawn.why')}
                    lines={withdrawn.map((paper) =>
                        t('console_vault.withdrawn.line', {
                            person: paper.person,
                            title: paper.title,
                            lab: paper.lab ?? t('console_vault.withdrawn.lab'),
                            date: formatDate(paper.withdrawnAt, { digits }),
                        }),
                    )}
                />
                <DataTable
                    prop="people"
                    data={people}
                    caption={t('console_vault.people.caption')}
                    captionHidden
                    getRowId={(row) => row.url}
                    rowHref={(row) => row.url}
                    columns={[
                        {
                            key: 'name',
                            header: t('console_vault.people.name'),
                            priority: 1,
                            cell: ({ name }) => (
                                <span className="flex min-h-touch items-center gap-3">
                                    <Avatar name={name} />
                                    <span className="min-w-0 text-body-strong break-words">
                                        {name}
                                    </span>
                                </span>
                            ),
                        },
                        {
                            key: 'papers',
                            header: t('console_vault.people.papers'),
                            priority: 2,
                            cell: ({ itemCount }) => (
                                <NumberText value={itemCount} />
                            ),
                        },
                        {
                            key: 'until',
                            header: t('console_vault.people.until'),
                            priority: 3,
                            cell: ({ endsAt }) => (
                                <>
                                    <DateText
                                        value={endsAt}
                                        className="whitespace-nowrap"
                                    />{' '}
                                    <DateText
                                        value={endsAt}
                                        mode="time"
                                        className="whitespace-nowrap"
                                    />
                                </>
                            ),
                        },
                    ]}
                    empty={{
                        title: t('console_vault.people.empty'),
                        message: t('console_vault.people.empty_hint'),
                    }}
                />
            </SharedColumn>
        </AuthWorkArea>
    );
}
