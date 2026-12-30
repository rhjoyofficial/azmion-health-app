// The templates and favourites of a doctor (plan-WP-19 decision 10): to look at, to rename, to throw away. They are made and used in the
// workspace of a consult.
import { Head, router } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { WorkTemplate, WorkTemplatesPage } from '@/types/work-pages';
import { FavouriteWords } from '../work/parts/shelf';

const KINDS = ['prescription', 'advice', 'test_set', 'note'] as const;

export default function Templates({
    shelf,
    url,
    favouritesUrl,
}: WorkTemplatesPage) {
    const { t } = useI18n();
    const [deleting, setDeleting] = useState<WorkTemplate | null>(null);
    const [isBusy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    const { templates, favourites } = shelf;

    const remove = async (address: string) => {
        setBusy(true);
        setFailure(null);
        const answer = await requestJson(address, { method: 'DELETE' });
        setBusy(false);
        setDeleting(null);

        if (answer.ok) {
            router.reload({ only: ['shelf'] });
        } else {
            setFailure(answer.message ?? t('work_shelf.unsent'));
        }
    };

    return (
        <AuthWorkArea
            surface="console"
            title={t('work_shelf.title')}
            activeKey="templates"
        >
            <Head title={t('work_shelf.title')} />
            <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
                <p className="text-body text-text-primary">
                    {t('work_shelf.intro')}
                </p>
                {failure === null ? null : (
                    <Alert tone="danger" announce title={failure} />
                )}
                {templates.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={ClipboardList}
                        title={t('work_shelf.templates')}
                        message={t('work_shelf.none')}
                    />
                ) : (
                    KINDS.map((kind) => {
                        const ofKind = templates.filter(
                            (one) => one.kind === kind,
                        );

                        return ofKind.length === 0 ? null : (
                            <AdminCard
                                key={kind}
                                title={t(`work_shelf.kind.${kind}`)}
                            >
                                <ul className="flex flex-col divide-y divide-border-default">
                                    {ofKind.map((one) => (
                                        <Row
                                            key={one.id}
                                            template={one}
                                            url={url}
                                            onDelete={() => setDeleting(one)}
                                        />
                                    ))}
                                </ul>
                            </AdminCard>
                        );
                    })
                )}
                <AdminCard title={t('work_shelf.favourites')}>
                    {favourites.length === 0 ? (
                        <p className="text-body text-text-secondary">
                            {t('work_shelf.no_favourites')}
                        </p>
                    ) : (
                        <ul className="flex flex-col divide-y divide-border-default">
                            {favourites.map((one) => (
                                <li
                                    key={one.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3"
                                >
                                    <FavouriteWords favourite={one} />
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        disabled={isBusy}
                                        aria-label={t('work_shelf.remove_one', {
                                            name: one.name,
                                        })}
                                        onClick={() =>
                                            void remove(
                                                `${favouritesUrl}/${one.id}`,
                                            )
                                        }
                                    >
                                        {t('work_shelf.remove')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </AdminCard>
            </div>
            <ConfirmDialog
                tone="danger"
                open={deleting !== null}
                onOpenChange={() => setDeleting(null)}
                title={t('work_shelf.delete_title', {
                    name: deleting?.name ?? '',
                })}
                description={t('work_shelf.delete_text')}
                confirmLabel={t('work_shelf.delete')}
                busy={isBusy}
                onConfirm={() => void remove(`${url}/${deleting?.id ?? ''}`)}
            />
        </AuthWorkArea>
    );
}

function Row({
    template,
    url,
    onDelete,
}: {
    template: WorkTemplate;
    url: string;
    onDelete: () => void;
}) {
    const { t } = useI18n();
    const [name, setName] = useState<string | null>(null);
    const [error, setError] = useState<string>();
    const [isBusy, setBusy] = useState(false);

    const rename = async () => {
        setBusy(true);
        const answer = await requestJson(`${url}/${template.id}`, {
            method: 'PUT',
            body: { name: name?.trim() },
        });
        setBusy(false);

        if (answer.ok) {
            setName(null);
            router.reload({ only: ['shelf'] });
        } else {
            setError(
                answer.errors.name ?? answer.message ?? t('work_shelf.unsent'),
            );
        }
    };

    if (name !== null) {
        return (
            <li className="py-3">
                <form
                    className="flex flex-col gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void rename();
                    }}
                >
                    <FormField
                        label={t('work_shelf.name')}
                        hint={t('work_shelf.name_hint')}
                        error={error}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={80}
                                autoComplete="off"
                                value={name}
                                onChange={(event) => {
                                    setName(event.target.value);
                                    setError(undefined);
                                }}
                            />
                        )}
                    </FormField>
                    <div className="flex flex-wrap gap-3">
                        <Button
                            type="submit"
                            size="sm"
                            loading={isBusy}
                            disabled={name.trim() === ''}
                        >
                            {t('work_shelf.keep')}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => setName(null)}
                        >
                            {t('work_shelf.cancel')}
                        </Button>
                    </div>
                </form>
            </li>
        );
    }

    return (
        <li className="flex flex-wrap items-center justify-between gap-3 py-3">
            <div className="min-w-0">
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {template.name}
                </p>
                <p className="text-label text-text-secondary">
                    {t('work_shelf.uses', { n: template.uses })}
                </p>
            </div>
            <div className="flex flex-wrap gap-3">
                <Button
                    variant="secondary"
                    size="sm"
                    aria-label={t('work_shelf.rename_one', {
                        name: template.name,
                    })}
                    onClick={() => setName(template.name)}
                >
                    {t('work_shelf.rename')}
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    aria-label={t('work_shelf.delete_one', {
                        name: template.name,
                    })}
                    onClick={onDelete}
                >
                    {t('work_shelf.delete')}
                </Button>
            </div>
        </li>
    );
}
