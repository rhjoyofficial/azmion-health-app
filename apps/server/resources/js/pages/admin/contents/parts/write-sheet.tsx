// The one form of the contents page: forbid (works at once), ask a second person, answer. The server decides everything; what it
// refuses stands under its field, also when the second step came in between.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import type {
    RxContent,
    RxContentQuestion,
    RxContentRow,
    RxContentsPageProps,
    RxQuestionKind,
} from '@/types/prescriptions-pages';

export type ContentWrite =
    | { what: 'forbid'; content: NonNullable<RxContentsPageProps['opened']> }
    | { what: 'ask_new'; url: string }
    | { what: 'ask_about'; url: string; content: RxContentRow }
    | { what: 'take_off'; url: string; content: RxContentRow }
    | { what: 'answer'; question: RxContentQuestion };

const ABOUT: RxQuestionKind[] = ['other_name', 'group_add', 'group_end'];

export function aboutOf(question: RxContentQuestion): string {
    return (
        [question.content, question.name, question.group]
            .filter((word) => word !== null)
            .join(', ') || question.id
    );
}

function contentOf(write: ContentWrite): RxContent | null {
    return write.what === 'ask_new' || write.what === 'answer'
        ? null
        : write.content;
}

export function WriteSheet({
    write,
    run,
    onClose,
}: {
    write: ContentWrite;
    run: ReturnType<typeof useAdminRun>['run'];
    onClose: () => void;
}) {
    const { t } = useI18n();
    // Closed while the second step is asked, open again when something was refused.
    const [open, setOpen] = useState(true);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [kind, setKind] = useState<RxQuestionKind>(
        write.what === 'take_off'
            ? 'take_off'
            : write.what === 'ask_new'
              ? 'new_content'
              : 'other_name',
    );
    const [form, setForm] = useState({
        name: '',
        group: '',
        source: '',
        reason: '',
        answer: '',
    });
    const set = (field: keyof typeof form) => (value: string) =>
        setForm((current) => ({ ...current, [field]: value }));

    const content = contentOf(write);
    const asks = write.what !== 'forbid' && write.what !== 'answer';
    const withName = asks && (kind === 'new_content' || kind === 'other_name');
    const withGroup = asks && (kind === 'group_add' || kind === 'group_end');

    const send = () => {
        if (busy) {
            return;
        }

        const { source, reason } = form;
        const [url, data] =
            write.what === 'forbid'
                ? [write.content.forbidUrl, { source, reason }]
                : write.what === 'answer'
                  ? [write.question.answerUrl, { answer: form.answer, reason }]
                  : [
                        write.url,
                        {
                            kind,
                            source,
                            reason,
                            ...(content ? { ingredientId: content.id } : {}),
                            ...(withName ? { name: form.name } : {}),
                            ...(withGroup ? { group: form.group } : {}),
                        },
                    ];

        setBusy(true);
        run(
            { method: 'post', url, data },
            {
                onSuccess: onClose,
                onDeferred: () => setOpen(false),
                onError: (failed) => {
                    setOpen(true);
                    setErrors(errorWords(failed));
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const title =
        write.what === 'forbid'
            ? t('rx_contents.forbid.title', { name: write.content.name })
            : write.what === 'answer'
              ? t('rx_contents.answer.title')
              : t('rx_contents.ask.title');

    return (
        <Sheet
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                }
            }}
            title={title}
            description={
                write.what === 'forbid'
                    ? t('rx_contents.forbid.at_once')
                    : write.what === 'answer'
                      ? t('rx_contents.questions.of', {
                            name: aboutOf(write.question),
                        })
                      : t('rx_contents.ask.description')
            }
            footer={
                <Button
                    loading={busy}
                    variant={write.what === 'forbid' ? 'danger' : 'primary'}
                    onClick={send}
                >
                    {t(
                        write.what === 'forbid'
                            ? 'rx_contents.forbid.send'
                            : write.what === 'answer'
                              ? 'rx_contents.answer.send'
                              : 'rx_contents.ask.send',
                    )}
                </Button>
            }
        >
            <form
                noValidate
                className="flex flex-col gap-4 px-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    send();
                }}
            >
                <OtherErrors
                    errors={errors}
                    fields={[
                        'kind',
                        'name',
                        'group',
                        'source',
                        'reason',
                        'answer',
                    ]}
                />
                {write.what === 'forbid' &&
                write.content.goesAlong.length > 0 ? (
                    <Alert tone="warning" title={t('rx_contents.forbid.along')}>
                        <ul className="list-disc pl-5">
                            {write.content.goesAlong.map((name) => (
                                <li key={name}>{name}</li>
                            ))}
                        </ul>
                    </Alert>
                ) : null}
                {write.what === 'take_off' && write.content.ofTheLaw ? (
                    <Alert
                        tone="warning"
                        title={t('rx_contents.take_off.law')}
                    />
                ) : null}
                {asks && content ? (
                    <p className="text-body">
                        {t('rx_contents.ask.content', { name: content.name })}
                    </p>
                ) : null}
                {write.what === 'ask_about' ? (
                    <FormField
                        label={t('rx_contents.ask.kind')}
                        error={errors.kind}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={kind}
                                onChange={(event) =>
                                    setKind(
                                        event.target.value as RxQuestionKind,
                                    )
                                }
                                options={ABOUT.map((value) => ({
                                    value,
                                    label: t(`rx_contents.kind.${value}`),
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                {withName ? (
                    <FormField
                        label={t('rx_contents.ask.name')}
                        error={errors.name}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                autoComplete="off"
                                maxLength={120}
                                value={form.name}
                                onChange={(event) =>
                                    set('name')(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                {withGroup ? (
                    <FormField
                        label={t('rx_contents.ask.group')}
                        error={errors.group}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                autoComplete="off"
                                maxLength={80}
                                value={form.group}
                                onChange={(event) =>
                                    set('group')(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                {write.what === 'answer' ? (
                    <>
                        {write.question.holdsForbiddenName ? (
                            <Alert
                                tone="warning"
                                title={t(
                                    'rx_contents.questions.holds_forbidden',
                                )}
                            />
                        ) : null}
                        <RadioGroup
                            label={t('rx_contents.answer.title')}
                            name="answer"
                            required
                            error={errors.answer}
                            value={form.answer}
                            onChange={set('answer')}
                            options={[
                                {
                                    value: 'yes',
                                    label: t('rx_contents.answer.yes'),
                                },
                                {
                                    value: 'no',
                                    label: t('rx_contents.answer.no'),
                                },
                            ]}
                        />
                    </>
                ) : (
                    <FormField
                        label={t('rx_contents.field.source')}
                        hint={t('rx_contents.field.source_hint')}
                        error={errors.source}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoComplete="off"
                                maxLength={300}
                                value={form.source}
                                onChange={(event) =>
                                    set('source')(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                )}
                <FormField
                    label={t('admin_common.reason.label')}
                    hint={t('admin_common.reason.hint')}
                    error={errors.reason}
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={500}
                            value={form.reason}
                            onChange={(event) =>
                                set('reason')(event.target.value)
                            }
                        />
                    )}
                </FormField>
            </form>
        </Sheet>
    );
}
