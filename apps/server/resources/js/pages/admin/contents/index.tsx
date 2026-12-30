// The contents of medicines (plan-WP-17 decision 10). What stands here decides what a doctor can sign. To forbid takes one person and works at
// once, and the page says first what is forbidden along with it. Everything that makes the list weaker is a question for a second person.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    RxContentRow,
    RxContentsPageProps,
} from '@/types/prescriptions-pages';
import { WriteSheet, aboutOf } from './parts/write-sheet';
import type { ContentWrite } from './parts/write-sheet';

export default function ContentsIndex({
    contents,
    questions,
    moreQuestions,
    signingWaitsFor,
    actions,
}: RxContentsPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [write, setWrite] = useState<ContentWrite | null>(null);
    const [opening, setOpening] = useState<string | null>(null);

    // What goes along is asked of the server at this moment: the list of names may be hours old on the page.
    const forbid = (row: RxContentRow) =>
        router.get(
            row.openUrl,
            {},
            {
                only: ['opened'],
                preserveState: true,
                preserveScroll: true,
                preserveUrl: true,
                onStart: () => setOpening(row.id),
                onFinish: () => setOpening(null),
                onSuccess: (page) => {
                    const { opened } =
                        page.props as unknown as RxContentsPageProps;

                    if (opened) {
                        setWrite({ what: 'forbid', content: opened });
                    } else {
                        // Somebody else was faster: it is forbidden already.
                        router.reload({ only: ['contents', 'questions'] });
                    }
                },
            },
        );

    const columns: Column<RxContentRow>[] = [
        {
            key: 'name',
            header: t('rx_contents.column.name'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col gap-1">
                    <span className="font-medium" lang="en">
                        {row.name}
                    </span>
                    {row.otherNames.length > 0 ? (
                        <span className="text-small text-text-secondary">
                            {t('rx_contents.other_names', {
                                names: row.otherNames.join(', '),
                            })}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'groups',
            header: t('rx_contents.column.groups'),
            priority: 3,
            isEmpty: (row) => row.groups.length === 0,
            cell: (row) => row.groups.join(', ') || t('admin_common.none'),
        },
        {
            key: 'state',
            header: t('rx_contents.column.state'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    <Badge tone={row.neverRemote ? 'danger' : 'neutral'}>
                        {t(
                            row.neverRemote
                                ? 'rx_contents.never'
                                : 'rx_contents.free',
                        )}
                    </Badge>
                    {row.source ? (
                        <span className="text-small text-text-secondary">
                            {t('rx_contents.source', { source: row.source })}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'action',
            header: t('rx_contents.column.action'),
            align: 'end',
            priority: 4,
            cell: (row) => (
                <span className="flex flex-wrap justify-end gap-2">
                    <Button
                        variant="ghost"
                        size="sm"
                        aria-label={t('rx_contents.ask.more', {
                            name: row.name,
                        })}
                        onClick={() =>
                            setWrite({
                                what: 'ask_about',
                                url: actions.ask,
                                content: row,
                            })
                        }
                    >
                        {t('rx_contents.ask.more_short')}
                    </Button>
                    {row.neverRemote ? (
                        <Button
                            variant="secondary"
                            size="sm"
                            aria-label={t('rx_contents.take_off.of', {
                                name: row.name,
                            })}
                            onClick={() =>
                                setWrite({
                                    what: 'take_off',
                                    url: actions.ask,
                                    content: row,
                                })
                            }
                        >
                            {t('rx_contents.take_off.button')}
                        </Button>
                    ) : (
                        <Button
                            variant="secondary"
                            size="sm"
                            loading={opening === row.id}
                            aria-label={t('rx_contents.forbid.of', {
                                name: row.name,
                            })}
                            onClick={() => forbid(row)}
                        >
                            {t('rx_contents.forbid.button')}
                        </Button>
                    )}
                </span>
            ),
        },
    ];

    return (
        <AdminPage
            title={t('rx_contents.title')}
            description={t('rx_contents.description')}
            dialog={dialog}
            actions={
                <Button
                    onClick={() =>
                        setWrite({ what: 'ask_new', url: actions.ask })
                    }
                >
                    {t('rx_contents.kind.new_content')}
                </Button>
            }
        >
            {signingWaitsFor.length > 0 ? (
                <Alert tone="info" title={t('rx_contents.signing.title')}>
                    <ul className="list-disc pl-5">
                        {signingWaitsFor.map((what) => (
                            <li key={what}>
                                {t(`rx_contents.signing.${what}`)}
                            </li>
                        ))}
                    </ul>
                </Alert>
            ) : null}
            <AdminCard
                title={t('rx_contents.questions.title')}
                description={
                    moreQuestions ? t('rx_contents.questions.more') : undefined
                }
            >
                {questions.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('rx_contents.questions.none')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {questions.map((question) => (
                            <li
                                key={question.id}
                                className="flex flex-wrap items-start justify-between gap-3 py-3"
                            >
                                <div className="flex min-w-0 flex-col gap-1">
                                    <p className="font-medium">
                                        {t(`rx_contents.kind.${question.kind}`)}
                                        : {aboutOf(question)}
                                    </p>
                                    {question.holdsForbiddenName ? (
                                        <p className="text-small text-text-danger">
                                            {t(
                                                'rx_contents.questions.holds_forbidden',
                                            )}
                                        </p>
                                    ) : null}
                                    <p className="text-small whitespace-pre-wrap">
                                        {t('rx_contents.questions.reason', {
                                            reason: question.reason,
                                        })}
                                    </p>
                                    <p className="text-small text-text-secondary">
                                        {t('rx_contents.source', {
                                            source: question.source,
                                        })}
                                    </p>
                                    <p className="text-small text-text-secondary">
                                        {t('rx_contents.questions.asked', {
                                            who:
                                                question.askedBy ??
                                                t(
                                                    'rx_contents.questions.somebody',
                                                ),
                                            when: format.dateTime(
                                                question.askedAt,
                                            ),
                                        })}
                                    </p>
                                </div>
                                {question.mine ? (
                                    <p className="text-small text-text-secondary">
                                        {t('rx_contents.questions.mine')}
                                    </p>
                                ) : (
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        aria-label={t(
                                            'rx_contents.questions.answer',
                                            { what: aboutOf(question) },
                                        )}
                                        onClick={() =>
                                            setWrite({
                                                what: 'answer',
                                                question,
                                            })
                                        }
                                    >
                                        {t(
                                            'rx_contents.questions.answer_short',
                                        )}
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </AdminCard>
            <DataTable
                prop="contents"
                data={contents}
                columns={columns}
                caption={t('rx_contents.list')}
                getRowId={(row) => row.id}
                filters={[
                    {
                        kind: 'search',
                        name: 'q',
                        label: t('rx_contents.filter.search'),
                    },
                    {
                        kind: 'chips',
                        name: 'never',
                        label: t('rx_contents.filter.state'),
                        options: [
                            {
                                value: 'yes',
                                label: t('rx_contents.filter.never'),
                            },
                            {
                                value: 'no',
                                label: t('rx_contents.filter.free'),
                            },
                        ],
                    },
                ]}
                empty={{
                    title: t('rx_contents.empty.title'),
                    message: t('rx_contents.empty.message'),
                }}
            />
            {write ? (
                <WriteSheet
                    write={write}
                    run={run}
                    onClose={() => setWrite(null)}
                />
            ) : null}
        </AdminPage>
    );
}
