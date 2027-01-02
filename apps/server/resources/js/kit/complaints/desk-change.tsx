// What our people change in a complaint (plan-WP-15 decisions 26 and 30): the topic, whom of us it is about, the mark "about a treatment",
// and once the visit that is found out later. A change can take the case away from whoever makes it, so it is asked for first.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useNextPage } from '@/lib/next-page';
import type { ComplaintPage } from '@/types/complaint-pages';

/** One write behind a question. */
function useAsked(run: RunAction): {
    ask: (url: string, data: Record<string, unknown>) => void;
    errors: Record<string, string>;
    confirm: {
        open: boolean;
        busy: boolean;
        onYes: () => void;
        onNo: () => void;
    };
} {
    const [write, setWrite] = useState<{
        url: string;
        data: Record<string, unknown>;
    } | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    return {
        ask: (url, data) => {
            setErrors({});
            setWrite({ url, data });
        },
        errors,
        confirm: {
            open: write !== null,
            busy,
            onNo: () => setWrite(null),
            onYes: () => {
                if (write === null) {
                    return;
                }

                setBusy(true);
                run(
                    { method: 'post', ...write },
                    {
                        onSuccess: () => setWrite(null),
                        onError: (found) => {
                            setWrite(null);
                            setErrors(found as Record<string, string>);
                        },
                        onFinish: () => setBusy(false),
                    },
                );
            },
        },
    };
}

export function ChangeCase({
    page,
    run,
}: {
    page: ComplaintPage;
    run: RunAction;
}) {
    const { t } = useI18n();
    const { complaint, topics, urls } = page;
    const [topic, setTopic] = useState(complaint.topic);
    const [about, setAbout] = useState(complaint.colleague?.id ?? '');
    const { ask, errors, confirm } = useAsked(run);
    const isAboutOne = topic === 'staff_conduct';
    // The one it is about may have left us since.
    const colleagues =
        complaint.colleague === null ||
        complaint.colleagues.some(({ id }) => id === complaint.colleague?.id)
            ? complaint.colleagues
            : [
                  {
                      id: complaint.colleague.id,
                      name:
                          complaint.colleague.name ??
                          t('complaints_desk.somebody'),
                  },
                  ...complaint.colleagues,
              ];

    return (
        <AdminCard title={t('complaints_desk.change')}>
            <OtherErrors errors={errors} fields={['topic', 'about']} />
            <FormField
                label={t('complaints_desk.change.topic')}
                error={errors.topic}
            >
                {(control) => (
                    <Select
                        {...control}
                        value={topic}
                        options={topics.map((value) => ({
                            value,
                            label: t(`complaints_desk.topic.${value}`),
                        }))}
                        onChange={(event) =>
                            setTopic(
                                topics.find(
                                    (value) => value === event.target.value,
                                ) ?? topic,
                            )
                        }
                    />
                )}
            </FormField>
            {isAboutOne ? (
                <FormField
                    label={t('complaints_desk.change.about')}
                    error={errors.about}
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={about}
                            options={[
                                {
                                    value: '',
                                    label: t(
                                        'complaints_desk.change.about_nobody',
                                    ),
                                },
                                ...colleagues.map(({ id, name }) => ({
                                    value: id,
                                    label: name,
                                })),
                            ]}
                            onChange={(event) => setAbout(event.target.value)}
                        />
                    )}
                </FormField>
            ) : null}
            <Button
                variant="secondary"
                className="self-start"
                onClick={() =>
                    ask(urls.topic, {
                        topic,
                        about: isAboutOne ? about || null : null,
                    })
                }
            >
                {t('complaints_desk.save')}
            </Button>
            {!complaint.isClinical || complaint.may.unmark ? (
                <Button
                    variant="secondary"
                    className="h-auto min-h-touch max-w-full self-start py-2 text-center whitespace-normal"
                    onClick={() =>
                        ask(urls.clinical, { clinical: !complaint.isClinical })
                    }
                >
                    {t(
                        complaint.isClinical
                            ? 'complaints_desk.unmark'
                            : 'complaints_desk.mark',
                    )}
                </Button>
            ) : null}
            <ConfirmDialog
                open={confirm.open}
                onOpenChange={(open) => (open ? undefined : confirm.onNo())}
                title={t('complaints_desk.change')}
                description={t('complaints_desk.change.lose')}
                confirmLabel={t('complaints_desk.save')}
                busy={confirm.busy}
                onConfirm={confirm.onYes}
            />
        </AdminCard>
    );
}

export function AddVisit({
    page,
    run,
}: {
    page: ComplaintPage;
    run: RunAction;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const nextPage = useNextPage();
    const { visitFound, urls } = page;
    const [number, setNumber] = useState('');
    const { ask, errors, confirm } = useAsked(run);

    return (
        <AdminCard title={t('complaints_desk.add_visit')}>
            <form
                noValidate
                className="flex flex-col gap-3"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (number.trim() !== '') {
                        router.get(
                            urls.self,
                            { visit: number.trim() },
                            nextPage({
                                preserveState: true,
                                preserveScroll: true,
                                replace: true,
                            }),
                        );
                    }
                }}
            >
                <OtherErrors errors={errors} fields={[]} />
                <FormField
                    label={t('complaints_desk.add_visit.number')}
                    error={
                        visitFound === false
                            ? t('complaints_desk.add_visit.none')
                            : undefined
                    }
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            value={number}
                            maxLength={20}
                            autoComplete="off"
                            onChange={(event) => setNumber(event.target.value)}
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    variant="secondary"
                    className="self-start"
                >
                    {t('complaints_desk.add_visit.find')}
                </Button>
            </form>
            {visitFound === null || visitFound === false ? null : (
                <div className="flex flex-col items-start gap-3">
                    <p className="text-body text-text-primary">
                        {t('complaints_desk.add_visit.found', {
                            time:
                                visitFound.at === null
                                    ? t('complaints_desk.visit.now')
                                    : format.dateTime(visitFound.at),
                            doctor: visitFound.doctor ?? '',
                            person: visitFound.person ?? '',
                        })}
                    </p>
                    <Button
                        onClick={() =>
                            ask(urls.visit, { visit: visitFound.id })
                        }
                    >
                        {t('complaints_desk.add_visit')}
                    </Button>
                </div>
            )}
            <ConfirmDialog
                open={confirm.open}
                onOpenChange={(open) => (open ? undefined : confirm.onNo())}
                title={t('complaints_desk.add_visit.confirm.title')}
                description={t('complaints_desk.add_visit.confirm.body')}
                confirmLabel={t('complaints_desk.add_visit')}
                busy={confirm.busy}
                onConfirm={confirm.onYes}
            />
        </AdminCard>
    );
}
