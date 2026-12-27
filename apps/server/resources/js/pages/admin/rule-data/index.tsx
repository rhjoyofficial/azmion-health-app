// AD-25, AD-26, AD-27, AD-35: the versions of one rule kind (plan-WP-09 decisions 12, 13, 46; one
// literal route per kind). A manager starts a new draft, empty or a copy of the version in use.
import { router, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { Switch } from '@/kit/forms/switch';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { kindLine, kindTitle } from '@/kit/rules/rule-words';
import { VersionList } from '@/kit/rules/version-list';
import { useNextPage } from '@/lib/next-page';
import type { RuleDataIndexPageProps } from '@/types/admin-pages';

const FORM_ID = 'rule-draft-form';

export default function RuleDataIndex({
    kind,
    versions,
    actions,
}: RuleDataIndexPageProps) {
    const { t } = useI18n();
    const { props } = usePage();
    const errors = ((props as { errors?: Record<string, string> }).errors ??
        {}) as Record<string, string>;
    const [open, setOpen] = useState(false);
    const [title, setTitle] = useState('');
    const [changeNote, setChangeNote] = useState('');
    const [copyActive, setCopyActive] = useState(false);
    const [busy, setBusy] = useState(false);
    const nextPage = useNextPage();
    const createDraft = actions.createDraft;

    return (
        <AdminPage
            title={kindTitle(t, kind)}
            description={kindLine(t, kind)}
            actions={
                createDraft ? (
                    <Button icon={Plus} onClick={() => setOpen(true)}>
                        {t('admin_rules.draft.new')}
                    </Button>
                ) : null
            }
        >
            {errors.copyActive ? (
                <Alert tone="danger" title={errors.copyActive} announce />
            ) : null}
            {errors.set ? (
                <Alert tone="danger" title={errors.set} announce />
            ) : null}
            <AdminCard title={t('admin_rules.versions.title')}>
                <VersionList data={versions} />
            </AdminCard>
            {createDraft ? (
                <Sheet
                    open={open}
                    onOpenChange={setOpen}
                    title={t('admin_rules.draft.new')}
                    description={t('admin_rules.draft.description')}
                    footer={
                        <div className="flex flex-col gap-2">
                            <Button
                                type="submit"
                                form={FORM_ID}
                                block
                                loading={busy}
                            >
                                {t('admin_rules.draft.create')}
                            </Button>
                            <Button
                                variant="ghost"
                                block
                                onClick={() => setOpen(false)}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                        </div>
                    }
                >
                    <form
                        id={FORM_ID}
                        noValidate
                        className="flex flex-col gap-4 px-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            router.post(
                                createDraft,
                                { title, changeNote, copyActive },
                                nextPage({
                                    onStart: () => setBusy(true),
                                    onFinish: () => setBusy(false),
                                    onSuccess: () => setOpen(false),
                                }),
                            );
                        }}
                    >
                        <FormField
                            label={t('admin_rules.draft.title_label')}
                            required
                            error={errors.title}
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    maxLength={200}
                                    value={title}
                                    onChange={(event) =>
                                        setTitle(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('admin_rules.draft.note_label')}
                            required
                            error={errors.changeNote}
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    maxLength={2000}
                                    value={changeNote}
                                    onChange={(event) =>
                                        setChangeNote(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <Switch
                            label={t('admin_rules.draft.copy_label')}
                            hint={t('admin_rules.draft.copy_hint')}
                            checked={copyActive}
                            onCheckedChange={setCopyActive}
                        />
                    </form>
                </Sheet>
            ) : null}
        </AdminPage>
    );
}
