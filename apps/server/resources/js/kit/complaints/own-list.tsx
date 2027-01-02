// The complaints of a login (PA-101, plan-WP-15 decisions 22 and 26), for patients and doctors: what they wrote, and the form for a new
// one. What we are not stands above the field. The frame around it is the one of the website.
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { NotEmergency } from '@/kit/support/not-emergency';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import type {
    ComplaintVisit,
    OwnComplaintRow,
    OwnComplaintsPage,
} from '@/types/complaint-pages';
import { OwnState } from './own-state';

const MOST_LETTERS = 2000;
const CARD =
    'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4';

export function OwnComplaintList({ page }: { page: OwnComplaintsPage }) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<OwnComplaintRow>[] = [
        {
            key: 'number',
            header: t('complaints.column.number'),
            priority: 1,
            cell: (row) => (
                <Link
                    href={row.url}
                    className="inline-flex min-h-touch items-center text-body-strong whitespace-nowrap text-text-link underline-offset-4 hover:underline"
                >
                    {row.number}
                </Link>
            ),
        },
        {
            key: 'topic',
            header: t('complaints.column.topic'),
            priority: 2,
            cell: (row) => t(`complaints.topic.${row.topic}`),
        },
        {
            key: 'state',
            header: t('complaints.column.state'),
            priority: 3,
            cell: (row) => <OwnState state={row.state} />,
        },
        {
            key: 'date',
            header: t('complaints.column.date'),
            priority: 4,
            cell: (row) => format.date(row.createdAt),
        },
    ];

    return (
        <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
            <p className="text-body text-text-secondary">
                {t('complaints.description')}
            </p>
            {/* The table has the name; a second one around it would be read out twice. */}
            <div className={CARD}>
                <DataTable
                    prop="list"
                    data={page.list}
                    columns={columns}
                    caption={t('complaints.list')}
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('complaints.empty.title'),
                        message: t('complaints.empty.message'),
                    }}
                />
            </div>
            <NewComplaint page={page} />
        </div>
    );
}

function NewComplaint({ page }: { page: OwnComplaintsPage }) {
    const { t } = useI18n();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const visitWords = useVisitWords();
    const [topic, setTopic] = useState('');
    const [visit, setVisit] = useState('');
    const [isClinical, setClinical] = useState(false);
    const [body, setBody] = useState('');
    const [isAsked, setAsked] = useState(false);
    const { send, busy, errors } = useKeyedSend();
    const missing = (value: string) =>
        isAsked && value.trim() === '' ? t('forms.required') : undefined;

    return (
        <section aria-labelledby="new-complaint" className={CARD}>
            <h2 id="new-complaint" className="text-h2 text-text-primary">
                {t('complaints.new')}
            </h2>
            <NotEmergency {...page} />
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    setAsked(true);

                    if (topic !== '' && body.trim() !== '') {
                        send({
                            url: page.fileUrl,
                            data: {
                                topic,
                                body: body.trim(),
                                clinical: isClinical,
                                visit: visit || null,
                            },
                            doneAt: path,
                            onDone: () => {
                                setTopic('');
                                setVisit('');
                                setClinical(false);
                                setBody('');
                                setAsked(false);
                            },
                        });
                    }
                }}
            >
                <OtherErrors
                    errors={errors}
                    fields={['topic', 'body', 'visit']}
                />
                <LimitLine sending={busy} />
                <FormField
                    label={t('complaints.topic')}
                    error={missing(topic) ?? errors.topic}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={topic}
                            disabled={busy}
                            placeholder={t('complaints.topic_choose')}
                            options={page.topics.map((value) => ({
                                value,
                                label: t(`complaints.topic.${value}`),
                            }))}
                            onChange={(event) => setTopic(event.target.value)}
                        />
                    )}
                </FormField>
                {page.visits.length === 0 ? null : (
                    <FormField
                        label={t('complaints.visit')}
                        error={errors.visit}
                        optional
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={visit}
                                disabled={busy}
                                options={[
                                    {
                                        value: '',
                                        label: t('complaints.visit.none'),
                                    },
                                    ...page.visits.map((one) => ({
                                        value: one.id,
                                        label: visitWords(one),
                                    })),
                                ]}
                                onChange={(event) =>
                                    setVisit(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                )}
                <Checkbox
                    label={t('complaints.clinical')}
                    hint={t('complaints.clinical_hint')}
                    checked={isClinical}
                    disabled={busy}
                    onCheckedChange={(checked) => setClinical(checked === true)}
                />
                <FormField
                    label={t('complaints.words')}
                    hint={t('complaints.words_hint')}
                    error={missing(body) ?? errors.body}
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            value={body}
                            maxLength={MOST_LETTERS}
                            disabled={busy}
                            onChange={(event) => setBody(event.target.value)}
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    loading={busy}
                    className={`${wrapButton} self-start`}
                >
                    {t('complaints.send')}
                </Button>
            </form>
        </section>
    );
}

function useVisitWords(): (visit: ComplaintVisit) => string {
    const { t } = useI18n();
    const format = useFormat();

    return ({ at, doctor, person }) => {
        const words = {
            time: at === null ? t('complaints.visit.now') : format.dateTime(at),
            doctor: doctor ?? '',
        };

        return person === null
            ? t('complaints.visit.one', words)
            : t('complaints.visit.for', { ...words, person });
    };
}
