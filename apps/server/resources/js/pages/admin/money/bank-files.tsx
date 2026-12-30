// The files of the payment company (plan-WP-13 decision 43): a new one, and those that were read. A file goes
// in as a whole or not at all, and it has to add up to the sum on our own bank statement.
import { Link, useForm } from '@inertiajs/react';
import { FileSpreadsheet } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { DateInput } from '@/kit/forms/date-input';
import { FilePicker } from '@/kit/forms/file-picker';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    BankFileRow,
    BankFilesPage,
    BankHeadings,
} from '@/types/bank-pages';
import { DIFFERENCES, Fact, MoneyTabs, cardClass } from './parts';
import { usePaisa } from './paisa';

const ALLOWED = { filters: [], sorts: [] } as const;

const HEADINGS = ['number', 'amount', 'fee', 'day'] as const;

export default function BankFiles({
    files,
    headings,
    today,
    mostBytes,
    uploadUrl,
}: BankFilesPage) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const list = useCursorList<BankFileRow>(
        'files',
        { ...files, links: {} },
        ALLOWED,
    );

    return (
        <AdminPage
            title={t('money_office.bank_files.title')}
            description={t('money_office.bank_files.description')}
            activeKey="money"
            dialog={dialog}
        >
            <MoneyTabs current="bank_files" />
            <NewFile
                // The headings of a file that was read just now stand in the form for the next one.
                key={files.data[0]?.id ?? 'first'}
                headings={headings}
                today={today}
                mostBytes={mostBytes}
                url={uploadUrl}
                run={run}
            />
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.bank_files.read')}
                </h2>
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={FileSpreadsheet}
                        title={t('money_office.bank_files.none')}
                        message={t('money_office.bank_files.none_hint')}
                    />
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.rows.map((row) => (
                            <li key={row.id}>
                                <FileCard row={row} />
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
            </section>
        </AdminPage>
    );
}

type NewFileForm = BankHeadings & {
    file: File | null;
    from: string;
    to: string;
    paid: string;
};

function NewFile({
    headings,
    today,
    mostBytes,
    url,
    run,
}: {
    headings: BankHeadings;
    today: string;
    mostBytes: number;
    url: string;
    run: ReturnType<typeof useAdminRun>['run'];
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [isTooBig, setTooBig] = useState(false);
    const [isBusy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string>();
    const form = useForm<NewFileForm>({
        file: null,
        from: '',
        to: '',
        paid: '',
        ...headings,
    });
    const megabytes = format.number(Math.floor(mostBytes / 1024 / 1024));
    const tooBig = t('money_office.bank_files.too_big', { most: megabytes });
    const send = (event: FormEvent) => {
        event.preventDefault();

        if (isTooBig || isBusy) {
            return;
        }

        setBusy(true);
        setFailure(undefined);
        form.clearErrors();
        // It writes to the books: the PIN comes first when the last one is old, and then the same file goes again.
        run(
            { method: 'post', url, data: form.data },
            {
                onError: (errors) => form.setError(errors),
                onServerFailed: () =>
                    setFailure(t('money_office.server_failed')),
                onLineDead: () => setFailure(t('money_office.line_dead')),
                onFinish: () => setBusy(false),
            },
        );
    };
    const other =
        failure ??
        Object.entries(form.errors as Record<string, string>).find(
            ([name]) => name === 'form' || name === 'general',
        )?.[1];

    return (
        <form noValidate onSubmit={send} className={cardClass}>
            <h2 className="text-h2 text-text-primary">
                {t('money_office.bank_files.new')}
            </h2>
            {other === undefined ? null : (
                <Alert tone="danger" title={other} announce />
            )}
            <FormField
                label={t('money_office.bank_files.file')}
                hint={t('money_office.bank_files.file_hint', {
                    most: megabytes,
                })}
                error={isTooBig ? tooBig : form.errors.file}
                required
            >
                {(control) => (
                    <FilePicker
                        {...control}
                        accept=".csv,.xlsx"
                        onChange={(event) => {
                            const file = event.target.files?.[0] ?? null;
                            setTooBig(file !== null && file.size > mostBytes);
                            form.setData('file', file);
                        }}
                    />
                )}
            </FormField>
            <div className="grid gap-3 sm:grid-cols-3">
                {(['from', 'to'] as const).map((name) => (
                    <FormField
                        key={name}
                        label={t(`money_office.bank_files.${name}`)}
                        error={form.errors[name]}
                        required
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                max={today}
                                today={today}
                                defaultValue={null}
                                onValueChange={({ value }) =>
                                    form.setData(name, value ?? '')
                                }
                            />
                        )}
                    </FormField>
                ))}
                <FormField
                    label={t('money_office.bank_files.paid')}
                    hint={t('money_office.bank_files.paid_hint')}
                    error={form.errors.paid}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            inputMode="decimal"
                            autoComplete="off"
                            maxLength={24}
                            value={form.data.paid}
                            onChange={(event) =>
                                form.setData('paid', event.target.value)
                            }
                        />
                    )}
                </FormField>
            </div>
            <fieldset className="flex flex-col gap-3">
                <legend className="text-h3 text-text-primary">
                    {t('money_office.bank_files.headings')}
                </legend>
                <p className="text-body text-text-secondary">
                    {t('money_office.bank_files.headings_hint')}
                </p>
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {HEADINGS.map((name) => (
                        <FormField
                            key={name}
                            label={t(`money_office.bank_files.of_${name}`)}
                            error={form.errors[name]}
                            required={name !== 'day'}
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    autoComplete="off"
                                    maxLength={100}
                                    value={form.data[name]}
                                    onChange={(event) =>
                                        form.setData(name, event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                    ))}
                </div>
            </fieldset>
            <Button
                type="submit"
                loading={isBusy}
                className="self-start max-sm:w-full"
            >
                {t('money_office.bank_files.send')}
            </Button>
        </form>
    );
}

function FileCard({ row }: { row: BankFileRow }) {
    const { t } = useI18n();
    const format = useFormat();
    const paisa = usePaisa();
    const days =
        row.from === row.to
            ? format.date(row.from)
            : t('money_office.bank_files.days', {
                  from: format.date(row.from),
                  to: format.date(row.to),
              });

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h3 className="text-h3 text-text-primary">{days}</h3>
                {row.netPaisa === null ? null : (
                    <p className="text-h3 text-text-primary tabular-nums">
                        {paisa(row.netPaisa)}
                    </p>
                )}
            </div>
            <dl className="grid gap-3 sm:grid-cols-3">
                <Fact label={t('money_office.bank_files.read_at')}>
                    {row.importedBy === null
                        ? format.dateTime(row.importedAt)
                        : `${format.dateTime(row.importedAt)}, ${row.importedBy}`}
                </Fact>
                <Fact label={t('money_office.bank_files.lines')}>
                    {t('money_office.bank_files.matched', {
                        matched: format.number(row.matchedCount),
                        all: format.number(row.rowCount),
                    })}
                </Fact>
                {row.roundedPaisa === null || row.roundedPaisa === 0 ? null : (
                    <Fact label={t('money_office.bank_files.rounded')}>
                        {paisa(row.roundedPaisa)}
                    </Fact>
                )}
            </dl>
            {row.openCount === 0 ? null : (
                <Link
                    href={DIFFERENCES}
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('money_office.bank_files.open', {
                        count: format.number(row.openCount),
                    })}
                </Link>
            )}
        </article>
    );
}
