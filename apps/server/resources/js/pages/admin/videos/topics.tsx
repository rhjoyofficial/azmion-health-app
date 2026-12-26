// AD-71, the topics of the health videos (plan-WP-23, 23a): both names, the order, on or off. The word in the address never changes,
// and a topic is never deleted, because videos stand under it. The edit sheet holds the row it was opened on, so what it sends and
// the version belong together.
import { Pencil, Plus } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useName } from '@/kit/doctors/own-parts';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { StaleVideo } from '@/kit/media/video-parts';
import { useVideoSend } from '@/kit/media/video-send';
import type { VideoTopicRow, VideoTopicsPageProps } from '@/types/admin-videos';

const KEY = /^[a-z][a-z0-9_]{1,63}$/;
const NAME_MAX = 120;
const SORT_MAX = 32767;
/** In the order of the form: the focus goes to the first wrong one. */
const FIELDS = ['key', 'name_bn', 'name_en', 'sort', 'is_active'] as const;
const idOf = (field: string) => `topic-${field}`;

export default function VideoTopics({ topics, actions }: VideoTopicsPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const nameOf = useName();
    // `new`, or the topic that is changed.
    const [open, setOpen] = useState<'new' | VideoTopicRow | null>(null);
    const title = t('admin_videos.topic.title');
    // All of them come at once; the table wants them as a list of one page, the same object while they are the same.
    const rows = useMemo(
        () => ({
            data: topics,
            meta: { limit: 100, has_more: false, next_cursor: null },
            links: { next: null },
        }),
        [topics],
    );

    const columns: Column<VideoTopicRow>[] = [
        {
            key: 'name',
            header: t('admin_videos.topic.column.name'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col">
                    <span className="text-body-strong break-words text-text-primary">
                        {nameOf(row.name)}
                    </span>
                    <span
                        lang={locale === 'bn' ? 'en' : 'bn'}
                        className="text-small font-normal break-words text-text-secondary"
                    >
                        {locale === 'bn' ? row.name.en : row.name.bn}
                    </span>
                </span>
            ),
        },
        {
            key: 'key',
            header: t('admin_videos.topic.column.key'),
            priority: 3,
            cell: (row) => (
                <span className="text-mono break-all text-text-secondary">
                    {row.key}
                </span>
            ),
        },
        {
            key: 'state',
            header: t('admin_videos.topic.column.state'),
            priority: 2,
            cell: (row) => (
                <Badge tone={row.isActive ? 'success' : 'neutral'}>
                    {t(
                        row.isActive
                            ? 'admin_videos.topic.on'
                            : 'admin_videos.topic.off',
                    )}
                </Badge>
            ),
        },
        {
            key: 'sort',
            header: t('admin_videos.topic.column.sort'),
            align: 'end',
            priority: 4,
            cell: (row) => format.number(row.sort),
        },
        {
            key: 'videos',
            header: t('admin_videos.topic.column.videos'),
            align: 'end',
            priority: 5,
            cell: (row) => format.number(row.videos),
        },
        {
            key: 'change',
            header: t('admin_videos.topic.column.change'),
            align: 'end',
            priority: 6,
            cell: (row) => (
                <Button
                    variant="ghost"
                    icon={Pencil}
                    aria-label={t('admin_videos.topic.edit_named', {
                        name: nameOf(row.name),
                    })}
                    onClick={() => setOpen(row)}
                />
            ),
        },
    ];

    return (
        <AdminPage
            title={title}
            description={t('admin_videos.topic.intro')}
            back={{ href: actions.back, label: t('admin_videos.back') }}
            actions={
                <Button icon={Plus} onClick={() => setOpen('new')}>
                    {t('admin_videos.topic.new')}
                </Button>
            }
        >
            <StaleVideo />
            <DataTable
                prop="topics"
                data={rows}
                columns={columns}
                caption={title}
                captionHidden
                getRowId={(row) => row.key}
                empty={{
                    title: t('admin_videos.topic.empty.title'),
                    message: t('admin_videos.topic.empty.message'),
                }}
            />
            <p className="text-small text-text-secondary">
                {t('admin_videos.topic.help')}
            </p>
            {open === null ? null : (
                <TopicSheet
                    topic={open === 'new' ? null : open}
                    createUrl={actions.create}
                    onClose={() => setOpen(null)}
                />
            )}
        </AdminPage>
    );
}

/** Mount it to open it. Without a topic it makes a new one. */
function TopicSheet({
    topic,
    createUrl,
    onClose,
}: {
    topic: VideoTopicRow | null;
    createUrl: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const { send, busy, errors, setErrors } = useVideoSend();
    const formId = useId();
    const [key, setKey] = useState('');
    const [names, setNames] = useState({
        bn: topic?.name.bn ?? '',
        en: topic?.name.en ?? '',
    });
    const [sort, setSort] = useState(String(topic?.sort ?? 0));
    const [isActive, setActive] = useState(topic?.isActive ?? true);

    const show = (found: Record<string, string>) => {
        setErrors(found);
        const first = FIELDS.find((field) => found[field] !== undefined);

        if (first !== undefined) {
            document.getElementById(idOf(first))?.focus();
        }
    };

    const submit = () => {
        const found: Record<string, string> = {};
        const nameError = t('admin_videos.topic.name_error', { max: NAME_MAX });

        if (topic === null && !KEY.test(key)) {
            found.key = t('admin_videos.topic.key_error');
        } else if (topic === null && key.startsWith('sample_')) {
            found.key = t('admin_videos.topic.key_sample');
        }

        if (names.bn.trim() === '') {
            found.name_bn = nameError;
        }

        if (names.en.trim() === '') {
            found.name_en = nameError;
        }

        if (!/^[0-9]{1,5}$/.test(sort) || Number(sort) > SORT_MAX) {
            found.sort = t('admin_videos.topic.sort_error', { max: SORT_MAX });
        }

        if (Object.keys(found).length > 0) {
            show(found);

            return;
        }

        const values = {
            name_bn: names.bn.trim(),
            name_en: names.en.trim(),
            sort: Number(sort),
        };

        send(
            topic === null
                ? {
                      method: 'post',
                      url: createUrl,
                      data: { key, ...values },
                      said: t('admin_videos.topic.created'),
                  }
                : {
                      method: 'patch',
                      url: topic.save,
                      data: {
                          ...values,
                          is_active: isActive,
                          version: topic.version,
                      },
                      said: t('videos_common.form.saved'),
                  },
            { onDone: onClose, onStale: onClose, onRefused: show },
        );
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open && busy === null) {
                    onClose();
                }
            }}
            title={t(
                topic === null
                    ? 'admin_videos.topic.new'
                    : 'admin_videos.topic.edit',
            )}
            description={t('admin_videos.topic.at_once')}
            // The button stays in view while the form scrolls on a phone.
            footer={
                <div className="flex flex-wrap gap-3">
                    <Button type="submit" form={formId} loading={busy !== null}>
                        {t(
                            topic === null
                                ? 'admin_videos.topic.create'
                                : 'admin_videos.topic.save',
                        )}
                    </Button>
                    <Button
                        variant="ghost"
                        disabled={busy !== null}
                        onClick={onClose}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4 pb-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                <OtherErrors errors={errors} fields={FIELDS} />
                {topic === null ? (
                    <FormField
                        id={idOf('key')}
                        label={t('admin_videos.topic.column.key')}
                        hint={t('admin_videos.topic.key_hint')}
                        error={errors.key}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                maxLength={64}
                                autoComplete="off"
                                autoCapitalize="none"
                                spellCheck={false}
                                value={key}
                                onChange={(event) => setKey(event.target.value)}
                            />
                        )}
                    </FormField>
                ) : (
                    <p className="text-small break-words text-text-secondary">
                        {t('admin_videos.topic.key_fixed', { key: topic.key })}
                    </p>
                )}
                {(['bn', 'en'] as const).map((language) => (
                    <FormField
                        key={language}
                        id={idOf(`name_${language}`)}
                        label={t(`admin_videos.topic.name_${language}`)}
                        error={errors[`name_${language}`]}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang={language}
                                maxLength={NAME_MAX}
                                autoComplete="off"
                                value={names[language]}
                                onChange={(event) =>
                                    setNames((now) => ({
                                        ...now,
                                        [language]: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                ))}
                <FormField
                    id={idOf('sort')}
                    label={t('admin_videos.topic.column.sort')}
                    hint={t('admin_videos.topic.sort_hint')}
                    error={errors.sort}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            inputMode="numeric"
                            maxLength={5}
                            value={sort}
                            onChange={(event) => setSort(event.target.value)}
                        />
                    )}
                </FormField>
                {topic === null ? null : (
                    <Checkbox
                        id={idOf('is_active')}
                        label={t('admin_videos.topic.active')}
                        hint={t('admin_videos.topic.active_hint')}
                        error={errors.is_active}
                        checked={isActive}
                        onCheckedChange={(checked) =>
                            setActive(checked === true)
                        }
                    />
                )}
            </form>
        </Sheet>
    );
}
