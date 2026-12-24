// AD-09 patient account look-up (plan-WP-08 decision 36, FR-ACC-13, FR-ACC-14): one exact phone
// number and a written reason, sent only in the body of a POST (never in a URL); the server leads
// back here under a short-lived id that holds no phone. After a search both fields are empty again.
// A number that finds no patient account always gets the same words, whoever else may hold it.
// The result is the minimum: name, masked phone, status, dates, devices, open data requests, the
// family composition, read-only (no clinical data, no write path into a family), and the ids that
// a legal hold and a request for a removed dependant ask for. Lock, unlock and
// "sign out all devices" each say what happens and to whom, and take a written reason.
// A support number move is never started here: the page only links to the queue of open moves.
// A search for a number the account LEFT says so (decision 37): the caller may be the owner after a
// theft, or somebody with the owner's old phone, so the page leads to the lock for that number, and
// says beside the unlock button what an unlock of such a lock means.
import { Link } from '@inertiajs/react';
import { History, Lock, LockOpen, LogOut, Search } from 'lucide-react';
import { useState } from 'react';
import { PersonId } from '@/kit/accounts/person-id';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { PhoneInput } from '@/kit/forms/phone-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    AccountLookupPageProps,
    IsoTime,
    LookedUpAccount,
} from '@/types/admin-pages';

/** The reason of a look-up (decision 36): 10 to 300 characters. */
const LOOKUP_REASON = { min: 10, max: 300 };
/** The reason of a change on the result: any words, as on the WP-09 pages. */
const CHANGE_REASON = { minLength: 1, maxLength: 300 };

const statusTone: Record<LookedUpAccount['status'], BadgeTone> = {
    active: 'success',
    locked: 'danger',
    closed: 'warning',
    erased: 'neutral',
};

type ActionKind = 'lock' | 'unlock' | 'lockForReturn' | 'signOutAll';

/** The search form. It is mounted again after every search, so the phone and the reason never stay. */
function LookupForm({
    url,
    run,
    onStart,
    onSent,
}: {
    url: string;
    run: RunAction;
    /** A new search goes out: what the page says about the person before is over. */
    onStart: () => void;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const [phone, setPhone] = useState<string | null>(null);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = () => {
        // Enter in a field while the first search is on its way.
        if (busy) {
            return;
        }

        const next: Record<string, string> = {};
        const why = reason.trim();

        if (phone === null) {
            next.phone = t('accounts.admin.error.phone');
        }

        if (why.length < LOOKUP_REASON.min) {
            next.reason = t('accounts.admin.error.reason_short', {
                min: LOOKUP_REASON.min,
            });
        }

        setErrors(next);

        if (Object.keys(next).length > 0 || phone === null) {
            return;
        }

        setBusy(true);
        onStart();
        run(
            { method: 'post', url, data: { phone, reason: why } },
            {
                onSuccess: onSent,
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                submit();
            }}
        >
            <OtherErrors errors={errors} fields={['phone', 'reason']} />
            <FormField
                label={t('accounts.admin.lookup.phone')}
                hint={t('accounts.admin.lookup.phone_hint')}
                error={errors.phone}
                required
            >
                {(control) => (
                    <PhoneInput
                        {...control}
                        autoComplete="off"
                        onValueChange={(result) => setPhone(result.value)}
                    />
                )}
            </FormField>
            <FormField
                label={t('accounts.admin.reason_for_opening')}
                hint={t('accounts.admin.reason_for_opening.hint', {
                    min: LOOKUP_REASON.min,
                })}
                error={errors.reason}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={3}
                        maxLength={LOOKUP_REASON.max}
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                icon={Search}
                loading={busy}
                className="self-start"
            >
                {t('accounts.admin.lookup.find')}
            </Button>
        </form>
    );
}

/** The search was for a number this account left: when, how, and what to do about it. */
function LeftNumber({
    account,
    at,
    onLock,
}: {
    account: LookedUpAccount;
    at: IsoTime;
    onLock: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const lockedForIt = account.lock?.for === 'left_number';
    const usable = account.status === 'active' || account.status === 'locked';

    return (
        <Alert tone="warning" title={t('accounts.admin.lookup.left.title')}>
            <div className="flex flex-col gap-1">
                <p>
                    {t(
                        `accounts.admin.lookup.left.${account.leftNumberBy ?? 'plain'}`,
                        { when: format.dateTime(at) },
                    )}
                </p>
                <p>{t('accounts.admin.lookup.left.now')}</p>
                {account.actions.lockForReturn ? (
                    <>
                        <p>{t('accounts.admin.lookup.left.act')}</p>
                        <Button
                            variant="danger"
                            icon={Lock}
                            className="mt-2 h-auto max-w-full self-start py-2 whitespace-normal"
                            onClick={onLock}
                        >
                            {t('accounts.admin.lookup.return')}
                        </Button>
                    </>
                ) : usable && !lockedForIt ? (
                    <p>{t('accounts.admin.lookup.left.admin_only')}</p>
                ) : null}
            </div>
        </Alert>
    );
}

/** What the lock of the account is and what an unlock means, beside the unlock button. */
function LockFacts({ account }: { account: LookedUpAccount }) {
    const { t } = useI18n();
    const format = useFormat();
    const { lock } = account;
    const nobodyHere =
        account.status === 'locked' && account.actions.unlock === null ? (
            <p>{t('accounts.admin.lookup.unlock.admin_only')}</p>
        ) : null;

    if (lock?.for !== 'left_number') {
        return nobodyHere ? (
            <div className="text-body text-text-secondary">{nobodyHere}</div>
        ) : null;
    }

    return (
        <Alert tone="warning" title={t('accounts.admin.lookup.locked.title')}>
            <div className="flex flex-col gap-1">
                {lock.by !== null && lock.at !== null ? (
                    <p>
                        {t(`accounts.admin.lookup.locked.${lock.by}`, {
                            when: format.dateTime(lock.at),
                        })}
                    </p>
                ) : null}
                <p>{t('accounts.admin.lookup.locked.meaning')}</p>
                {nobodyHere}
            </div>
        </Alert>
    );
}

export default function AccountLookup({
    searched,
    account,
    actions,
}: AccountLookupPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [formKey, setFormKey] = useState(0);
    const [pending, setPending] = useState<ActionKind | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);

    const act = (reason?: string) => {
        const url =
            pending === null || account === null
                ? null
                : account.actions[pending];

        if (url === null) {
            return;
        }

        setBusy(true);
        setFailure(null);
        run(
            { method: 'post', url, data: { reason: reason ?? '' } },
            {
                onSuccess: () => setPending(null),
                onDeferred: () => setPending(null),
                onError: (failed) => {
                    setPending(null);
                    setFailure(
                        Object.values(errorWords(failed))[0] ??
                            t('accounts.admin.error.not_done'),
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const name = account?.name ?? '';
    const words = {
        lock: {
            title: t('accounts.admin.lookup.lock.title', { name }),
            body: t('accounts.admin.lookup.lock.body'),
            confirm: t('accounts.admin.lookup.lock'),
        },
        unlock: {
            title: t('accounts.admin.lookup.unlock.title', { name }),
            body:
                account?.lock?.for === 'left_number'
                    ? t('accounts.admin.lookup.unlock.body_left')
                    : t('accounts.admin.lookup.unlock.body'),
            confirm: t('accounts.admin.lookup.unlock'),
        },
        lockForReturn: {
            title: t('accounts.admin.lookup.return.title', { name }),
            body: t('accounts.admin.lookup.return.body'),
            confirm: t('accounts.admin.lookup.return'),
        },
        signOutAll: {
            title: t('accounts.admin.lookup.sign_out.title', { name }),
            body: t('accounts.admin.lookup.sign_out.body'),
            confirm: t('accounts.admin.lookup.sign_out'),
        },
    }[pending ?? 'lock'];

    const until = account?.switchedOffUntil;
    const facts: [string, string][] =
        account === null
            ? []
            : [
                  [t('accounts.admin.lookup.fact.phone'), account.phoneMasked],
                  [
                      t('accounts.admin.lookup.fact.created'),
                      format.date(account.createdAt),
                  ],
                  [
                      t('accounts.admin.lookup.fact.last_sign_in'),
                      account.lastSignInAt === null
                          ? t('accounts.admin.lookup.never')
                          : format.dateTime(account.lastSignInAt),
                  ],
                  [
                      t('accounts.admin.lookup.fact.devices'),
                      format.number(account.deviceCount),
                  ],
                  [
                      t('accounts.admin.lookup.fact.open_requests'),
                      format.number(account.openDataRequests),
                  ],
              ];

    return (
        <AdminPage
            title={t('accounts.admin.lookup.title')}
            description={t('accounts.admin.lookup.description')}
            actions={
                actions.phoneMoves ? (
                    <Button variant="secondary" asChild>
                        <Link href={actions.phoneMoves}>
                            {t('accounts.admin.moves.title')}
                        </Link>
                    </Button>
                ) : undefined
            }
            dialog={dialog}
        >
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,360px)_minmax(0,1fr)]">
                <AdminCard title={t('accounts.admin.lookup.form_title')}>
                    <LookupForm
                        key={formKey}
                        url={actions.search}
                        run={run}
                        onStart={() => setFailure(null)}
                        onSent={() => setFormKey((current) => current + 1)}
                    />
                    <Alert tone="info" title={t('accounts.admin.logged.title')}>
                        {t('accounts.admin.logged.body')}
                    </Alert>
                </AdminCard>
                <div className="flex min-w-0 flex-col gap-6">
                    {failure ? (
                        <Alert tone="danger" title={failure} announce />
                    ) : null}
                    {account === null ? (
                        <AdminCard>
                            {searched ? (
                                <StateBlock
                                    kind="empty"
                                    title={t('accounts.admin.no_match')}
                                    message={t('accounts.admin.no_match.hint')}
                                />
                            ) : (
                                <StateBlock
                                    kind="empty"
                                    icon={Search}
                                    title={t(
                                        'accounts.admin.lookup.start.title',
                                    )}
                                    message={t(
                                        'accounts.admin.lookup.start.message',
                                    )}
                                />
                            )}
                        </AdminCard>
                    ) : (
                        <>
                            {account.leftNumberAt === null ? null : (
                                <LeftNumber
                                    account={account}
                                    at={account.leftNumberAt}
                                    onLock={() => setPending('lockForReturn')}
                                />
                            )}
                            <AdminCard
                                title={account.name}
                                actions={
                                    <Badge tone={statusTone[account.status]}>
                                        {account.status === 'closed' && until
                                            ? t(
                                                  'accounts.admin.lookup.off_until',
                                                  { date: format.date(until) },
                                              )
                                            : t(
                                                  `accounts.admin.lookup.status.${account.status}`,
                                              )}
                                    </Badge>
                                }
                            >
                                <dl className="grid gap-x-6 gap-y-2 text-body sm:grid-cols-[max-content_1fr]">
                                    {facts.map(([label, value]) => (
                                        <div key={label} className="contents">
                                            <dt className="text-text-secondary">
                                                {label}
                                            </dt>
                                            <dd className="text-text-primary">
                                                {value}
                                            </dd>
                                        </div>
                                    ))}
                                    <dt className="text-text-secondary">
                                        {t('accounts.admin.person_id')}
                                    </dt>
                                    <dd className="min-w-0">
                                        <PersonId
                                            id={account.personId}
                                            name={account.name}
                                        />
                                    </dd>
                                </dl>
                                <LockFacts account={account} />
                                <div className="flex flex-wrap items-center gap-3">
                                    {account.actions.lock ? (
                                        <Button
                                            variant="secondary"
                                            icon={Lock}
                                            onClick={() => setPending('lock')}
                                        >
                                            {t('accounts.admin.lookup.lock')}
                                        </Button>
                                    ) : null}
                                    {account.actions.unlock ? (
                                        <Button
                                            variant="secondary"
                                            icon={LockOpen}
                                            onClick={() => setPending('unlock')}
                                        >
                                            {t('accounts.admin.lookup.unlock')}
                                        </Button>
                                    ) : null}
                                    <Button
                                        variant="danger"
                                        icon={LogOut}
                                        onClick={() => setPending('signOutAll')}
                                    >
                                        {t('accounts.admin.lookup.sign_out')}
                                    </Button>
                                    <Link
                                        href={account.actions.history}
                                        className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline-offset-4 hover:underline"
                                    >
                                        <Icon icon={History} size="sm" />
                                        {t('admin_common.history')}
                                    </Link>
                                </div>
                            </AdminCard>
                            <AdminCard
                                title={t('accounts.admin.lookup.family.title')}
                                description={t(
                                    'accounts.admin.lookup.family.read_only',
                                )}
                            >
                                {account.families.length === 0 ? (
                                    <p className="text-body text-text-secondary">
                                        {t('accounts.admin.lookup.family.none')}
                                    </p>
                                ) : (
                                    account.families.map((family) => (
                                        <section
                                            key={family.groupId}
                                            className="flex flex-col gap-2"
                                        >
                                            <h3 className="text-body-strong text-text-primary">
                                                {family.name}
                                            </h3>
                                            <ul className="flex flex-col divide-y divide-border-default rounded-md border border-border-default">
                                                {family.members.map(
                                                    (member) => (
                                                        <li
                                                            key={
                                                                member.personId
                                                            }
                                                            className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-body"
                                                        >
                                                            <span className="text-text-primary">
                                                                {member.name}
                                                            </span>
                                                            <Badge tone="neutral">
                                                                {t(
                                                                    `accounts.admin.lookup.role.${member.role}`,
                                                                )}
                                                            </Badge>
                                                            {member.relationship ? (
                                                                <span className="text-text-secondary">
                                                                    {t(
                                                                        `accounts.admin.relationship.${member.relationship}`,
                                                                    )}
                                                                </span>
                                                            ) : null}
                                                            <span className="ml-auto text-small text-text-secondary">
                                                                {t(
                                                                    'accounts.admin.lookup.family.joined',
                                                                    {
                                                                        date: format.date(
                                                                            member.joinedAt,
                                                                        ),
                                                                    },
                                                                )}
                                                            </span>
                                                            <span className="w-full">
                                                                <PersonId
                                                                    id={
                                                                        member.personId
                                                                    }
                                                                    name={
                                                                        member.name
                                                                    }
                                                                />
                                                            </span>
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </section>
                                    ))
                                )}
                            </AdminCard>
                            {account.removedDependants.length > 0 ? (
                                <AdminCard
                                    title={t(
                                        'accounts.admin.lookup.removed.title',
                                    )}
                                    description={t(
                                        'accounts.admin.lookup.removed.description',
                                    )}
                                >
                                    <ul className="flex flex-col divide-y divide-border-default rounded-md border border-border-default">
                                        {account.removedDependants.map(
                                            (person) => (
                                                <li
                                                    key={person.personId}
                                                    className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-body"
                                                >
                                                    <span className="text-text-primary">
                                                        {person.name}
                                                    </span>
                                                    <span className="ml-auto text-small text-text-secondary">
                                                        {t(
                                                            'accounts.admin.lookup.removed.on',
                                                            {
                                                                date: format.date(
                                                                    person.removedOn,
                                                                ),
                                                            },
                                                        )}
                                                    </span>
                                                    <span className="w-full">
                                                        <PersonId
                                                            id={person.personId}
                                                            name={person.name}
                                                        />
                                                    </span>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                </AdminCard>
                            ) : null}
                        </>
                    )}
                </div>
            </div>
            {account ? (
                <ConfirmDialog
                    open={pending !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setPending(null);
                        }
                    }}
                    tone={pending === 'unlock' ? 'confirm' : 'danger'}
                    title={words.title}
                    description={words.body}
                    confirmLabel={words.confirm}
                    reasonRequired={{
                        ...CHANGE_REASON,
                        label: t('admin_common.reason.label'),
                        hint: t('admin_common.reason.hint_no_name'),
                    }}
                    busy={busy}
                    onConfirm={act}
                />
            ) : null}
        </AdminPage>
    );
}
