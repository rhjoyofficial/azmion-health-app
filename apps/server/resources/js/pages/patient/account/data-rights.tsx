// PA-97 My data rights (WB-27, plan-WP-08 decisions 29, 30, 46 and 49): ask for a copy of the data,
// a correction or the deletion of the account, for the own person and each dependant managed (a
// removed dependant inside the restore window: a copy only); follow every request with its status
// in words, download a ready copy and cancel an open request. Export, deletion and download need
// the second step (the server asks; the dialog answers). An accepted deletion (CR-28) is switched
// off: the row says until which day the record can be kept, and a parent keeps it here with one
// press; the days, and the two waits of a parent who is alone, are said before anybody asks. Every
// day and number is the server's. The words of a correction are free text:
// they go to the server once and are kept nowhere in the browser.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import type { FormEvent } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import {
    AccountCard,
    AccountPage,
    ownPersonOf,
    useAccountRun,
    useBusy,
    useIntoView,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { StepUpDialog, needsStepUp } from '@/kit/auth/step-up-dialog';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    DataRequestRow,
    DataRequestStatus,
    DataRequestType,
    DataRightsPageProps,
} from '@/types/accounts-pages';

/** The most a request may say (Routes: details 0 to 1,000). */
const DETAILS_MAX = 1000;

/** `switched_off` is read from the request's `switchedOff`, which is set exactly then. */
type ShownStatus = DataRequestStatus | 'switched_off';

const statusTone: Record<ShownStatus, BadgeTone> = {
    received: 'info',
    in_progress: 'info',
    waiting_patient: 'warning',
    switched_off: 'warning',
    done: 'success',
    refused: 'danger',
    cancelled: 'neutral',
};

/**
 * The status of a request, in words. The one place this page shows a status: group E2's
 * kit/accounts/request-status piece (the same badge for the admin queue) replaces this function.
 */
function RequestStatus({ status }: { status: ShownStatus }) {
    const { t } = useI18n();

    return (
        <Badge tone={statusTone[status]}>
            {t(`accounts.data_rights.status.${status}`)}
        </Badge>
    );
}

/** An accepted deletion: until which day it can be kept, what comes after, and "Keep". */
function SwitchedOffPart({
    off,
    name,
    keeping,
    onKeep,
}: {
    off: NonNullable<DataRequestRow['switchedOff']>;
    name: string;
    keeping: string | null;
    onKeep: (url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { keepUrl } = off;
    const date = format.date(off.eraseAfter);

    return (
        <div className="flex flex-col gap-2">
            {off.datePassed ? null : (
                <p className="text-body-strong text-text-primary">
                    {t('accounts.data_rights.off_until', { date })}
                </p>
            )}
            <p className="text-body break-words text-text-primary">
                {t(
                    !off.datePassed
                        ? 'accounts.data_rights.off_body'
                        : keepUrl
                          ? 'accounts.data_rights.off_passed_keep'
                          : 'accounts.data_rights.off_passed',
                    { date, name },
                )}
            </p>
            {keepUrl ? (
                <Button
                    className={`${wrapButton} self-start`}
                    loading={keeping === keepUrl}
                    disabled={keeping !== null && keeping !== keepUrl}
                    onClick={() => onKeep(keepUrl)}
                >
                    {t('accounts.data_rights.keep_for', { name })}
                </Button>
            ) : null}
        </div>
    );
}

function RequestRow({
    request,
    hours,
    downloads,
    busy,
    keeping,
    onDownload,
    onCancel,
    onKeep,
}: {
    request: DataRequestRow;
    hours: number;
    downloads: number;
    busy: boolean;
    onDownload: (url: string) => void;
    onCancel: (request: DataRequestRow) => void;
    /** The address of the "Keep" that is on its way; null when none is. */
    keeping: string | null;
    onKeep: (url: string) => void;
}) {
    const { t } = useI18n();
    const { downloadUrl, cancelUrl } = request;
    const file = request.export;
    const waiting = request.status === 'waiting_patient';
    const off = request.switchedOff ?? null;

    return (
        <li className="flex flex-col gap-2 py-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="flex min-w-0 flex-col">
                    <h3 className="text-body-strong text-text-primary">
                        {t(`accounts.data_rights.type.${request.type}`)}
                    </h3>
                    <p className="text-small break-words text-text-secondary">
                        {t('accounts.data_rights.for_person', {
                            name: request.person.name,
                        })}
                    </p>
                </div>
                <RequestStatus
                    status={off === null ? request.status : 'switched_off'}
                />
            </div>
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-small">
                <dt className="text-text-secondary">
                    {t('accounts.data_rights.asked_on')}
                </dt>
                <dd className="text-text-primary">
                    <DateText value={request.createdAt} />
                </dd>
                {request.closedAt ? (
                    <>
                        <dt className="text-text-secondary">
                            {t('accounts.data_rights.closed_on')}
                        </dt>
                        <dd className="text-text-primary">
                            <DateText value={request.closedAt} />
                        </dd>
                    </>
                ) : off === null ? (
                    <>
                        <dt className="text-text-secondary">
                            {t('accounts.data_rights.answer_by')}
                        </dt>
                        <dd className="text-text-primary">
                            <DateText value={request.dueAt} />
                        </dd>
                    </>
                ) : null}
            </dl>
            {request.origin !== 'request' ? (
                <p className="text-small text-text-secondary">
                    {t(`accounts.data_rights.origin.${request.origin}`)}
                </p>
            ) : null}
            {off ? (
                <SwitchedOffPart
                    off={off}
                    name={request.person.name}
                    keeping={keeping}
                    onKeep={onKeep}
                />
            ) : null}
            {request.type === 'deletion' && request.status === 'in_progress' ? (
                <p className="text-body text-text-primary">
                    {t('accounts.data_rights.deletion_started')}
                </p>
            ) : null}
            {request.outcome ? (
                <div className="flex flex-col gap-0.5 rounded-sm bg-surface-sunken p-3">
                    <p className="text-small text-text-secondary">
                        {t(
                            waiting
                                ? 'accounts.data_rights.needed'
                                : 'accounts.data_rights.outcome',
                        )}
                    </p>
                    <p className="text-body break-words text-text-primary">
                        {request.outcome}
                    </p>
                </div>
            ) : null}
            {waiting ? (
                <p className="text-body text-text-primary">
                    {t(
                        // The words go only to the person who asked; another manager gets none.
                        request.outcome
                            ? 'accounts.data_rights.support_contacts'
                            : 'accounts.data_rights.support_contacts_asker',
                    )}
                </p>
            ) : null}
            {file && (file.status === 'queued' || file.status === 'running') ? (
                <p className="text-body text-text-secondary">
                    {t('accounts.data_rights.export.preparing')}
                </p>
            ) : null}
            {file?.status === 'failed' ? (
                <p className="text-body text-text-danger">
                    {t('accounts.data_rights.export.failed')}
                </p>
            ) : null}
            {file?.status === 'expired' ? (
                <p className="text-body text-text-secondary">
                    {t('accounts.data_rights.export.expired')}
                </p>
            ) : null}
            {file?.status === 'ready' ? (
                <div className="flex flex-col gap-1">
                    <p className="text-body-strong text-text-success">
                        {t('accounts.data_rights.export.ready', {
                            h: hours,
                            n: downloads,
                        })}
                    </p>
                    <p className="text-small text-text-secondary">
                        {t('accounts.data_rights.downloads_left', {
                            n: file.downloadsLeft,
                        })}
                    </p>
                    {file.expiresAt ? (
                        <p className="text-small text-text-secondary">
                            {t('accounts.data_rights.link_until')}{' '}
                            <DateText value={file.expiresAt} mode="datetime" />
                        </p>
                    ) : null}
                </div>
            ) : null}
            {/* Every other open request has a cancel button: say why this one has none. */}
            {request.origin === 'operations' &&
            off === null &&
            request.closedAt === null &&
            cancelUrl === null ? (
                <p className="text-small text-text-secondary">
                    {t('accounts.data_rights.no_cancel')}
                </p>
            ) : null}
            {downloadUrl || cancelUrl ? (
                <div className="flex flex-wrap gap-2">
                    {downloadUrl ? (
                        <Button
                            icon={Download}
                            className={wrapButton}
                            disabled={busy}
                            onClick={() => onDownload(downloadUrl)}
                        >
                            {t('accounts.data_rights.download')}
                        </Button>
                    ) : null}
                    {cancelUrl ? (
                        <Button
                            variant="secondary"
                            className={wrapButton}
                            onClick={() => onCancel(request)}
                        >
                            {t('accounts.data_rights.cancel')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
        </li>
    );
}

/**
 * The words of a correction. They live in this small form only (typing redraws nothing else of the
 * page) and leave it once, on submit.
 */
function CorrectionForm({
    busy,
    onSubmit,
}: {
    busy: boolean;
    onSubmit: (details: string) => void;
}) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const [details, setDetails] = useState('');
    const [missing, setMissing] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (details.trim() === '') {
            setMissing(true);

            return;
        }

        onSubmit(details.trim());
    };

    return (
        <form noValidate onSubmit={submit} className="flex flex-col gap-4">
            <FormField
                label={t('accounts.data_rights.correction_field')}
                hint={t('accounts.data_rights.correction_hint')}
                error={missing ? t('forms.required') : errors.details}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        value={details}
                        maxLength={DETAILS_MAX}
                        autoComplete="off"
                        onChange={(event) => {
                            setDetails(event.target.value);
                            setMissing(false);
                        }}
                    />
                )}
            </FormField>
            <LimitLine sending={busy} />
            <Button
                type="submit"
                variant="secondary"
                loading={busy}
                className={`${wrapButton} self-start`}
            >
                {t('accounts.data_rights.correction_button')}
            </Button>
        </form>
    );
}

/**
 * Reads the requests again after a download, once, when the window is back in front: the browser
 * takes the file and leaves this page as it was, with the old "Downloads left" on the row.
 */
function useReloadAfterFile(reload: () => void): (waiting: boolean) => void {
    const [waiting, setWaiting] = useState(false);
    const back = useEffectEvent(() => {
        setWaiting(false);
        reload();
    });

    useEffect(() => {
        if (!waiting) {
            return;
        }

        const onFocus = () => back();

        window.addEventListener('focus', onFocus);

        return () => window.removeEventListener('focus', onFocus);
    }, [waiting]);

    return setWaiting;
}

/** What the confirm dialog is asking about right now. */
type Ask =
    | { kind: 'export' }
    | { kind: 'deletion' }
    | { kind: 'cancel'; url: string; request: DataRequestRow };

export default function DataRights(props: DataRightsPageProps) {
    const { t } = useI18n();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const list = useAccountList<DataRequestRow>('requests', props.requests);
    const setFileTaken = useReloadAfterFile(list.retry);
    const me = ownPersonOf(props.people);
    // A link may name the person (`?person=`), as "Ask for a correction" on a member's page does.
    const [personId, setPersonId] = useState(
        props.selectedPersonId ?? me?.personId ?? '',
    );
    // A new key empties the correction box after the request went in.
    const [formKey, setFormKey] = useState(0);
    const [received, setReceived] = useState(false);
    const good = useIntoView(received);
    // What is asked stays while the dialog closes, so its words do not vanish under the fade.
    const [ask, setAsk] = useState<Ask | null>(null);
    const [open, setOpen] = useState(false);
    // A download the server wants the second step for: the URL waits here, never in the address bar.
    const [downloadWaiting, setDownloadWaiting] = useState<string | null>(null);
    const [downloading, setDownloading] = useState(false);
    // The "Keep" that is on its way, by its address: only that button spins.
    const [keeping, setKeeping] = useState<string | null>(null);
    const person = props.people.find((one) => one.personId === personId) ?? me;
    // The words name a dependant: "my account" would be false.
    const own = person?.personId === me?.personId;
    const deletionSentence = own
        ? t('accounts.data_rights.deletion_sentence')
        : t('accounts.data_rights.deletion_sentence_for', {
              name: person?.name ?? '',
          });
    const days = props.deletionWaitDays;
    // The server's number or no sentence: the page never says one of its own.
    const waitSentence =
        days === undefined
            ? null
            : own
              ? t('accounts.data_rights.deletion_days', { days })
              : t('accounts.data_rights.deletion_days_for', {
                    days,
                    name: person?.name ?? '',
                });
    const copiesSentence =
        props.copyDays === undefined
            ? null
            : t('accounts.data_rights.deletion_copies', {
                  days: props.copyDays,
              });
    const alone = own ? (me?.soleManagerOf ?? []) : [];

    const request = (
        type: DataRequestType,
        text: string | null,
        done?: () => void,
    ) => {
        if (!person) {
            return;
        }

        const action: PendingAction = {
            method: 'post',
            url: person.requestUrl,
            data: { type, details: text },
        };

        setReceived(false);
        send(action, {
            onSuccess: () => {
                setOpen(false);
                setReceived(true);
                done?.();
            },
            onError: () => setOpen(false),
            onDeferred: () => setOpen(false),
        });
    };

    /**
     * A download is an Inertia GET, so that a missing second step comes back as the page problem
     * (and opens the dialog) and never as a bare error page; the server answers a fresh second
     * step with the file's location, which the browser then opens as a download.
     */
    const download = (url: string) => {
        // Stays so when the visit ends without a page: the browser took the file.
        let file = true;

        setDownloading(true);
        router.get(
            url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page: Page) => {
                    file = false;

                    if (needsStepUp(page)) {
                        setDownloadWaiting(url);
                    }
                },
                onError: () => {
                    file = false;
                },
                onHttpException: () => {
                    file = false;
                },
                onNetworkError: () => {
                    file = false;
                },
                onFinish: () => {
                    setDownloading(false);
                    setFileTaken(file);
                },
            },
        );
    };

    const confirm = () => {
        if (ask?.kind === 'export') {
            request('export', null);
        } else if (ask?.kind === 'deletion') {
            request('deletion', null);
        } else if (ask?.kind === 'cancel') {
            // It may be the very request the green line speaks of.
            setReceived(false);
            send(
                { method: 'post', url: ask.url },
                {
                    onSuccess: () => setOpen(false),
                    onError: () => setOpen(false),
                    onDeferred: () => setOpen(false),
                },
            );
        }
    };

    const name = person?.name ?? '';
    const shown =
        ask?.kind === 'export'
            ? {
                  title: t('accounts.data_rights.export_confirm_title', {
                      name,
                  }),
                  body: t('accounts.data_rights.export_confirm_body', {
                      h: props.exportLinkHours,
                      n: props.exportMaxDownloads,
                  }),
                  more: [],
                  confirm: t('accounts.data_rights.export_button'),
              }
            : ask?.kind === 'deletion'
              ? {
                    title: t('accounts.data_rights.deletion_confirm_title', {
                        name,
                    }),
                    body: deletionSentence,
                    more: [
                        t('accounts.data_rights.deletion_confirm_more'),
                        waitSentence,
                        copiesSentence,
                    ],
                    confirm: t('accounts.data_rights.deletion_confirm'),
                }
              : ask?.kind === 'cancel'
                ? {
                      title: t('accounts.data_rights.cancel_title'),
                      body: t('accounts.data_rights.cancel_which', {
                          type: t(
                              `accounts.data_rights.type.${ask.request.type}`,
                          ),
                          name: ask.request.person.name,
                      }),
                      more: [t('accounts.data_rights.cancel_body')],
                      confirm: t('accounts.data_rights.cancel'),
                  }
                : null;

    const openAsk = (next: Ask) => {
        setAsk(next);
        setOpen(true);
    };

    return (
        <AccountPage
            title={t('accounts.data_rights.title')}
            intro={t('accounts.data_rights.intro')}
            tabs={props.tabs}
            activeTab="data_rights"
            problem={props.problem}
            dialog={dialog}
        >
            {received ? (
                <div ref={good}>
                    <Alert
                        tone="success"
                        announce
                        title={t('accounts.data_rights.received')}
                    >
                        {t('accounts.data_rights.received_body')}
                    </Alert>
                </div>
            ) : null}
            {props.people.length > 1 ? (
                <FormField label={t('accounts.data_rights.for_whom')}>
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={person?.personId ?? ''}
                            onChange={(event) => {
                                setPersonId(event.target.value);
                                setReceived(false);
                            }}
                            options={props.people.map((one) => ({
                                value: one.personId,
                                label: one.removed
                                    ? t('accounts.data_rights.removed_option', {
                                          name: one.name,
                                      })
                                    : one.name,
                            }))}
                        />
                    )}
                </FormField>
            ) : null}
            {person?.removed ? (
                <Alert
                    tone="info"
                    title={t('accounts.data_rights.removed_note', {
                        name: person.name,
                    })}
                />
            ) : null}
            {person ? (
                <AccountCard
                    title={t('accounts.data_rights.export_title')}
                    description={t('accounts.data_rights.export_body')}
                >
                    <Button
                        className={`${wrapButton} self-start`}
                        onClick={() => openAsk({ kind: 'export' })}
                    >
                        {t('accounts.data_rights.export_button')}
                    </Button>
                </AccountCard>
            ) : null}
            {person && !person.removed ? (
                <AccountCard
                    title={
                        own
                            ? t('accounts.data_rights.correction_title')
                            : t('accounts.data_rights.correction_title_for', {
                                  name: person.name,
                              })
                    }
                    description={t('accounts.data_rights.correction_body')}
                >
                    <CorrectionForm
                        // Words about one person never go out for another.
                        key={`${person.personId}-${formKey}`}
                        busy={busy && !open && keeping === null}
                        onSubmit={(text) =>
                            request('correction', text, () =>
                                setFormKey((key) => key + 1),
                            )
                        }
                    />
                </AccountCard>
            ) : null}
            {person && !person.removed ? (
                <AccountCard
                    title={t('accounts.data_rights.deletion_title')}
                    description={deletionSentence}
                >
                    {waitSentence ? (
                        <p className="text-body break-words text-text-primary">
                            {waitSentence}
                        </p>
                    ) : null}
                    {copiesSentence ? (
                        <p className="text-body break-words text-text-secondary">
                            {copiesSentence}
                        </p>
                    ) : null}
                    {own && me?.handOverFirst ? (
                        <Alert
                            tone="warning"
                            title={t('accounts.data_rights.hand_over_first')}
                        />
                    ) : null}
                    {(person.deletionWarnings ?? []).map((word) => (
                        <Alert
                            key={word}
                            tone="info"
                            title={t(`accounts.data_rights.warning.${word}`)}
                        />
                    ))}
                    {alone.length > 0 && days !== undefined ? (
                        <Alert
                            tone="warning"
                            title={t('accounts.data_rights.two_waits', {
                                names: alone.join(', '),
                                days,
                            })}
                        />
                    ) : null}
                    <Button
                        variant="danger"
                        className={`${wrapButton} self-start`}
                        onClick={() => openAsk({ kind: 'deletion' })}
                    >
                        {own
                            ? t('accounts.data_rights.deletion_button')
                            : t('accounts.data_rights.deletion_button_for', {
                                  name: person.name,
                              })}
                    </Button>
                </AccountCard>
            ) : null}
            <AccountCard title={t('accounts.data_rights.list_title')}>
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('accounts.data_rights.empty_title')}
                        message={t('accounts.data_rights.empty_body')}
                    />
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {list.rows.map((row) => (
                            <RequestRow
                                key={row.requestId}
                                request={row}
                                hours={props.exportLinkHours}
                                downloads={props.exportMaxDownloads}
                                busy={downloading}
                                keeping={keeping}
                                onDownload={download}
                                onKeep={(url) => {
                                    setReceived(false);
                                    setKeeping(url);
                                    send(
                                        { method: 'post', url },
                                        { onFinish: () => setKeeping(null) },
                                    );
                                }}
                                onCancel={(one) => {
                                    if (one.cancelUrl) {
                                        openAsk({
                                            kind: 'cancel',
                                            url: one.cancelUrl,
                                            request: one,
                                        });
                                    }
                                }}
                            />
                        ))}
                    </ul>
                )}
                {list.footer}
            </AccountCard>
            {ask && shown ? (
                <ConfirmDialog
                    open={open}
                    onOpenChange={setOpen}
                    tone={ask.kind === 'export' ? 'confirm' : 'danger'}
                    title={shown.title}
                    description={shown.body}
                    confirmLabel={shown.confirm}
                    cancelLabel={t('accounts.data_rights.go_back')}
                    busy={busy}
                    onConfirm={confirm}
                >
                    {shown.more.map((line) =>
                        line === null ? null : <p key={line}>{line}</p>,
                    )}
                    <LimitLine sending={busy} />
                </ConfirmDialog>
            ) : null}
            <StepUpDialog
                open={downloadWaiting !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setDownloadWaiting(null);
                    }
                }}
                method={props.stepUp.method}
                stepUpUrl={props.stepUp.url}
                stepUpMinutes={props.stepUp.minutes}
                onConfirmed={() => {
                    const url = downloadWaiting;

                    setDownloadWaiting(null);

                    if (url) {
                        download(url);
                    }
                }}
            />
        </AccountPage>
    );
}
