// What the own side can do with one paper (plan-WP-18 decisions 18, 19, 20 and 39): share, change,
// hide, show again, delete. Delete and "Show again" ask for the PIN; hiding and sharing do not, so
// each says beforehand what it does.
import { Link, router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { Eye, EyeOff, Pencil, Share2, Trash2 } from 'lucide-react';
import { useId, useState } from 'react';
import {
    SavedNote,
    useAccountRun,
    useBusy,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { keepUnlessStale, unlessExpired } from '@/kit/data/stale-write';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useNextPage } from '@/lib/next-page';
import type {
    ItemChange,
    UploadKind,
    VaultItemOwnSide,
    VaultItemPageProps,
} from '@/types/vault-pages';
import { PaperFields, paperBody, paperProblems } from './paper-fields';
import type { PaperErrors, PaperValues } from './paper-fields';

type Paper = Pick<
    VaultItemPageProps,
    'personName' | 'title' | 'kind' | 'occurredOn'
>;

/** Mounted when the sheet opens, so it starts from the paper as it is then, version included. */
function ChangeForm({
    paper,
    change,
    onDone,
    onRefused,
}: {
    paper: Paper;
    change: ItemChange;
    onDone: () => void;
    onRefused: () => void;
}) {
    const { t } = useI18n();
    const formId = useId();
    const [version] = useState(change.version);
    const [values, setValues] = useState<PaperValues>(() => ({
        title: paper.title,
        // Only an upload can be changed, and an upload has a kind that a person may choose.
        kind: paper.kind as UploadKind,
        occurredOn: paper.occurredOn,
    }));
    const [errors, setErrors] = useState<PaperErrors>({});
    const [busy, setBusy] = useState(false);

    const nextPage = useNextPage();
    const save = () => {
        const problems = paperProblems(values, t);
        setErrors(problems);

        if (busy || Object.keys(problems).length > 0) {
            return;
        }

        router.visit(
            change.updateUrl,
            nextPage({
                method: 'patch',
                data: { ...paperBody(values), version },
                preserveState: keepUnlessStale,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: (_page: Page) => onDone(),
                onError: unlessExpired((answer) => {
                    const { title, kind, occurred_on } = answer as PaperErrors;

                    if (title || kind || occurred_on) {
                        setErrors({ title, kind, occurred_on });
                    } else {
                        // The words of a refusal stand at the top of the page.
                        onRefused();
                    }
                }),
            }),
        );
    };

    return (
        <form
            id={formId}
            noValidate
            className="flex flex-col gap-4 px-4 pb-2"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <PaperFields values={values} onChange={setValues} errors={errors} />
            <LimitLine sending={busy} />
            <Button type="submit" block loading={busy}>
                {t('vault_pages.edit.save')}
            </Button>
        </form>
    );
}

type Asking = 'hide' | 'show' | 'delete';

export function OwnSideActions({
    paper,
    own,
}: {
    paper: Paper;
    own: VaultItemOwnSide;
}) {
    const { t } = useI18n();
    const { run, dialog } = useAccountRun(own.stepUp, useNextPage());
    const { busy, send } = useBusy(run);
    const [editing, setEditing] = useState(false);
    const [saved, setSaved] = useState(false);
    const [asking, setAsking] = useState<Asking | null>(null);
    const { change, hide, shareUrl } = own;

    const actions: Record<Asking, PendingAction | null> = {
        hide: hide.hideUrl
            ? {
                  method: 'post',
                  url: hide.hideUrl,
                  data: {
                      item_type: 'vault_item',
                      item_id: hide.itemId,
                      hidden_from_user_id: null,
                  },
              }
            : null,
        show: hide.showAgainUrl
            ? { method: 'delete', url: hide.showAgainUrl }
            : null,
        delete: change
            ? {
                  method: 'delete',
                  url: change.deleteUrl,
                  data: { version: change.version },
              }
            : null,
    };
    const words = {
        hide: {
            title: t('vault_pages.hide.title'),
            body: t('vault_pages.hide.body', { name: paper.personName }),
            confirm: t('vault_pages.hide.confirm'),
            cancel: t('vault_pages.hide.cancel'),
        },
        show: {
            title: t('accounts.sharing.hidden.show_title'),
            body: t('vault_pages.show.body', { name: paper.personName }),
            confirm: t('accounts.sharing.hidden.show'),
            cancel: t('accounts.sharing.hidden.keep'),
        },
        delete: {
            title: t('vault_pages.delete.title'),
            body: t('vault_pages.delete.body'),
            confirm: t('vault_pages.delete.confirm'),
            cancel: t('vault_pages.delete.cancel'),
        },
    };
    const question = asking === null ? null : words[asking];
    const close = () => setAsking(null);
    const ask = (what: Asking) => {
        setSaved(false);
        setAsking(what);
    };

    return (
        <div className="flex flex-col gap-3">
            <SavedNote shown={saved} />
            <div className="flex flex-wrap gap-3">
                {shareUrl ? (
                    <Button asChild className={wrapButton}>
                        <Link href={shareUrl}>
                            <Icon icon={Share2} />
                            {t('vault_pages.action.share')}
                        </Link>
                    </Button>
                ) : null}
                {change ? (
                    <Button
                        variant="secondary"
                        icon={Pencil}
                        className={wrapButton}
                        onClick={() => {
                            setSaved(false);
                            setEditing(true);
                        }}
                    >
                        {t('vault_pages.action.edit')}
                    </Button>
                ) : null}
                {actions.hide ? (
                    <Button
                        variant="secondary"
                        icon={EyeOff}
                        className={wrapButton}
                        onClick={() => ask('hide')}
                    >
                        {t('vault_pages.action.hide')}
                    </Button>
                ) : null}
                {actions.show ? (
                    <Button
                        variant="secondary"
                        icon={Eye}
                        className={wrapButton}
                        onClick={() => ask('show')}
                    >
                        {t('accounts.sharing.hidden.show')}
                    </Button>
                ) : null}
                {change ? (
                    <Button
                        variant="ghost"
                        icon={Trash2}
                        className={wrapButton}
                        onClick={() => ask('delete')}
                    >
                        {t('vault_pages.action.delete')}
                    </Button>
                ) : null}
            </div>

            {change ? (
                <Sheet
                    open={editing}
                    onOpenChange={setEditing}
                    title={t('vault_pages.edit.title')}
                >
                    <ChangeForm
                        paper={paper}
                        change={change}
                        onDone={() => {
                            setEditing(false);
                            setSaved(true);
                        }}
                        onRefused={() => setEditing(false)}
                    />
                </Sheet>
            ) : null}

            <ConfirmDialog
                open={question !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        close();
                    }
                }}
                tone={asking === 'delete' ? 'danger' : 'confirm'}
                title={question?.title ?? ''}
                description={question?.body}
                confirmLabel={question?.confirm ?? ''}
                cancelLabel={question?.cancel}
                busy={busy}
                onConfirm={() => {
                    const action = asking === null ? null : actions[asking];

                    if (action) {
                        send(action, {
                            onSuccess: close,
                            // The second step takes over: its dialog must be the only one open.
                            onDeferred: close,
                            // The words of a refusal stand at the top of the page.
                            onError: close,
                        });
                    }
                }}
            >
                <LimitLine sending={busy} />
            </ConfirmDialog>
            {dialog}
        </div>
    );
}
