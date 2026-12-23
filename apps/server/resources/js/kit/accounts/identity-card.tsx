// NID and address of a person (plan-WP-08 decision 7; identity data, the most restricted class).
// The NID reaches the page masked to its last 4 digits. "Show" asks the server once (GET JSON
// `{ nid }`, which writes the access log when the reader is not the person) and the whole number
// lives only in this component's state until "Hide" or the page is left: never in a URL, the
// title, a store or a log. Saving goes through `run` (a fresh step-up, refused in the cool-off);
// the NID box never starts filled, and an empty box leaves the saved NID as it is. The save has no
// row version, so only what was typed goes out: the server leaves alone what is not sent, and an
// old address never goes out beside a new NID. Removing the NID is a wish of its own: `remove_nid: true`, alone.
import { Eye, EyeOff, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { usePageErrors } from '@/kit/auth/code-step';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { useBusy } from './account-page';
import { LimitLine } from './limit-line';

export function IdentityCard({
    nidMasked,
    address,
    showUrl,
    saveUrl,
    personName = null,
    run,
}: {
    /** The NID masked to its last 4 digits; null when none is saved. */
    nidMasked: string | null;
    address: string | null;
    /** GET JSON { nid }; null when there is no NID or the reader may not see it whole. */
    showUrl: string | null;
    /** PUT { nid?, address? }: only what was typed; or { remove_nid: true } alone; null for a reader. */
    saveUrl: string | null;
    /** Whose card it is, when it is not the viewer's: the confirm that removes the NID names them. */
    personName?: string | null;
    run: RunAction;
}) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, send } = useBusy(run);
    // The whole number, with the masked one it was asked for: when another NID is saved meanwhile
    // (this card or another manager), the old number is not shown under the new one.
    const [asked, setAsked] = useState<{
        nid: string;
        masked: string | null;
    } | null>(null);
    const whole = asked?.masked === nidMasked ? (asked?.nid ?? null) : null;
    const [asking, setAsking] = useState(false);
    const [failed, setFailed] = useState(false);
    const [editing, setEditing] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [nid, setNid] = useState('');
    // What was typed; null until then.
    const [typedAddress, setTypedAddress] = useState<string | null>(null);
    const newAddress = typedAddress ?? address ?? '';

    const show = async () => {
        if (!showUrl || asking) {
            return;
        }

        setAsking(true);
        setFailed(false);

        const result = await requestJson<{ nid?: unknown }>(showUrl, {
            method: 'GET',
        });

        setAsking(false);

        if (result.ok && typeof result.data?.nid === 'string') {
            setAsked({ nid: result.data.nid, masked: nidMasked });
        } else {
            setFailed(true);
        }
    };

    return (
        <div className="flex min-w-0 flex-col gap-4">
            <dl className="flex flex-col gap-3">
                <div className="flex flex-col gap-1">
                    <dt className="text-small text-text-secondary">
                        {t('accounts.identity.nid')}
                    </dt>
                    <dd className="flex flex-wrap items-center gap-3 text-body text-text-primary">
                        {nidMasked ? (
                            <span
                                dir="ltr"
                                translate="no"
                                className="tabular-nums"
                            >
                                {whole ?? nidMasked}
                            </span>
                        ) : (
                            <span className="text-text-secondary">
                                {t('accounts.identity.none')}
                            </span>
                        )}
                        {nidMasked && showUrl ? (
                            whole === null ? (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    icon={Eye}
                                    className="min-h-touch"
                                    loading={asking}
                                    onClick={() => void show()}
                                >
                                    {t('accounts.identity.show')}
                                </Button>
                            ) : (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    icon={EyeOff}
                                    className="min-h-touch"
                                    onClick={() => setAsked(null)}
                                >
                                    {t('accounts.identity.hide')}
                                </Button>
                            )
                        ) : null}
                    </dd>
                    {failed ? (
                        <p role="alert" className="text-body text-text-danger">
                            {t('accounts.identity.show_failed')}
                        </p>
                    ) : null}
                </div>
                <div className="flex flex-col gap-1">
                    <dt className="text-small text-text-secondary">
                        {t('accounts.identity.address')}
                    </dt>
                    <dd className="text-body break-words text-text-primary">
                        {address ?? (
                            <span className="text-text-secondary">
                                {t('accounts.identity.none')}
                            </span>
                        )}
                    </dd>
                </div>
            </dl>
            {saveUrl && !editing ? (
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="secondary"
                        icon={Pencil}
                        className="h-auto max-w-full py-2 whitespace-normal"
                        data-edit=""
                        onClick={() => setEditing(true)}
                    >
                        {t('accounts.identity.change')}
                    </Button>
                    {nidMasked ? (
                        <Button
                            variant="ghost"
                            icon={Trash2}
                            className="h-auto max-w-full py-2 whitespace-normal"
                            onClick={() => setRemoving(true)}
                        >
                            {t('accounts.identity.remove_nid')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
            {saveUrl ? (
                <ConfirmDialog
                    open={removing}
                    onOpenChange={setRemoving}
                    tone="danger"
                    title={
                        personName
                            ? t('accounts.identity.remove_nid_title_for', {
                                  name: personName,
                              })
                            : t('accounts.identity.remove_nid_title')
                    }
                    description={t('accounts.identity.remove_nid_body')}
                    confirmLabel={t('accounts.identity.remove_nid')}
                    busy={busy}
                    onConfirm={() =>
                        send(
                            {
                                method: 'put',
                                url: saveUrl,
                                data: { remove_nid: true },
                            },
                            {
                                onSuccess: () => {
                                    setRemoving(false);
                                    setAsked(null);
                                },
                                // The words of a refusal stand at the top of the page.
                                onError: () => setRemoving(false),
                                // The second step takes over: its dialog must be the only one open.
                                onDeferred: () => setRemoving(false),
                            },
                        )
                    }
                >
                    <LimitLine sending={busy} />
                </ConfirmDialog>
            ) : null}
            {saveUrl && editing ? (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        const typed = nid.trim();

                        // Nothing was typed: nothing to save.
                        if (typed === '' && typedAddress === null) {
                            setEditing(false);

                            return;
                        }

                        send(
                            {
                                method: 'put',
                                url: saveUrl,
                                data: {
                                    // An empty box is not sent: the saved NID stays.
                                    ...(typed === '' ? {} : { nid: typed }),
                                    ...(typedAddress === null
                                        ? {}
                                        : {
                                              address:
                                                  typedAddress.trim() || null,
                                          }),
                                },
                            },
                            {
                                onSuccess: () => {
                                    setEditing(false);
                                    setNid('');
                                    setTypedAddress(null);
                                    setAsked(null);
                                },
                            },
                        );
                    }}
                >
                    <FormField
                        id="nid"
                        label={t('accounts.identity.nid_field')}
                        hint={
                            nidMasked
                                ? t('accounts.identity.nid_keep')
                                : t('accounts.identity.nid_hint')
                        }
                        error={errors.nid}
                        optional
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="numeric"
                                autoComplete="off"
                                maxLength={40}
                                value={nid}
                                onChange={(event) => setNid(event.target.value)}
                            />
                        )}
                    </FormField>
                    <FormField
                        id="address"
                        label={t('accounts.identity.address')}
                        error={errors.address}
                        optional
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={300}
                                autoComplete="off"
                                value={newAddress}
                                onChange={(event) =>
                                    setTypedAddress(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <p className="text-small text-text-secondary">
                        {t('accounts.identity.step_up_note')}
                    </p>
                    <LimitLine sending={busy} />
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" loading={busy}>
                            {t('common.actions.save')}
                        </Button>
                        <Button
                            variant="secondary"
                            disabled={busy}
                            onClick={() => {
                                setEditing(false);
                                setNid('');
                                setTypedAddress(null);
                            }}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                    </div>
                </form>
            ) : null}
        </div>
    );
}
