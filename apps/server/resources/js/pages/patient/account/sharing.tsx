// PA-91 Privacy and sharing (plan-WP-08 decisions 8, 17, 18, 22 and 46, RL-04). Three parts:
// - per adult of a common family group, what the person shares with them (six ticks). The save is
//   a full replacement: PUT { grants: { userId: scopes }, version }. Sharing more hands a record
//   over, so it is confirmed first and may ask for the second step; sharing less is sent at once.
// - what each caregiver may do, read-only: a link is changed only on its own page (decision 22).
// - hidden items, each with "Show again" (a DELETE after a confirm that says who will see it). It
//   widens who reads health data, so it may ask for the second step like sharing more.
// The ticks, the baseline and the version they were read with are ONE snapshot in state: fresh
// props that arrive while the form keeps its state never put a new version beside old ticks
// (that save would overwrite another manager's change without a stale_write). A new snapshot is
// taken only when this form's own save went through; a stale save remounts the page.
import type { Page } from '@inertiajs/core';
import { Link } from '@inertiajs/react';
import { EyeOff } from 'lucide-react';
import { useState } from 'react';
import {
    AccountCard,
    AccountPage,
    SavedNote,
    useAccountRun,
    useBusy,
} from '@/kit/accounts/account-page';
import { ScopePicker, scopeKey } from '@/kit/accounts/scope-picker';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    FamilyShareScope,
    HiddenItemRow,
    ShareGranteeRow,
    SharingPageProps,
} from '@/types/accounts-pages';

/** What a family adult may be given, in the order shown (decision 17). */
const shareScopes: FamilyShareScope[] = [
    'profile',
    'bookings',
    'consults',
    'prescriptions',
    'vault_all',
    'payments',
];

type Grants = Record<string, FamilyShareScope[]>;

/** The set as it was read: its version, the adults with what they had, and the ticks now. */
type Snapshot = {
    version: string;
    grantees: ShareGranteeRow[];
    grants: Grants;
};

function snapshotOf(version: string, grantees: ShareGranteeRow[]): Snapshot {
    return {
        version,
        grantees,
        grants: Object.fromEntries(
            grantees.map((grantee) => [grantee.userId, grantee.scopes]),
        ),
    };
}

/** The snapshot of the page that came back after a save; null when it is not this page. */
function snapshotOfPage(page: Page): Snapshot | null {
    const props = page.props as unknown as Partial<SharingPageProps>;

    return typeof props.version === 'string' && Array.isArray(props.grantees)
        ? snapshotOf(props.version, props.grantees)
        : null;
}

export default function Sharing(props: SharingPageProps) {
    const { t, digits } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const [snapshot, setSnapshot] = useState(() =>
        snapshotOf(props.version, props.grantees),
    );
    const [saved, setSaved] = useState(false);
    const [widenOpen, setWidenOpen] = useState(false);
    const [showing, setShowing] = useState<HiddenItemRow | null>(null);
    const day = (moment: string) => formatDate(moment, { digits });
    // The server names the viewer's own person in the address of their sharing tab.
    const own = props.tabs.some(
        (tab) =>
            tab.key === 'sharing' && tab.href.includes(props.person.personId),
    );

    // Who would get more than they had when the form was opened, and what.
    const added = snapshot.grantees
        .map((grantee) => ({
            userId: grantee.userId,
            name: grantee.name,
            scopes: (snapshot.grants[grantee.userId] ?? []).filter(
                (scope) => !grantee.scopes.includes(scope),
            ),
        }))
        .filter((row) => row.scopes.length > 0);

    const save = () => {
        setSaved(false);
        send(
            {
                method: 'put',
                url: props.actions.save,
                data: { grants: snapshot.grants, version: snapshot.version },
            },
            {
                onSuccess: (page) => {
                    setWidenOpen(false);
                    setSaved(true);

                    const next = snapshotOfPage(page);

                    if (next !== null) {
                        setSnapshot(next);
                    }
                },
                onError: () => setWidenOpen(false),
                // The second step takes over: its dialog must be the only one open.
                onDeferred: () => setWidenOpen(false),
            },
        );
    };

    return (
        <AccountPage
            title={t('accounts.sharing.title')}
            intro={t('accounts.sharing.intro', { name: props.person.name })}
            tabs={props.tabs}
            activeTab="sharing"
            personName={own ? null : props.person.name}
            back={{
                href: props.actions.back,
                label: t('accounts.sharing.back'),
            }}
            problem={props.problem}
            dialog={dialog}
        >
            <AccountCard title={t('accounts.sharing.family.title')}>
                {snapshot.grantees.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('accounts.sharing.family.empty')}
                        message=""
                    />
                ) : (
                    <form
                        noValidate
                        className="flex flex-col gap-6"
                        onSubmit={(event) => {
                            event.preventDefault();

                            if (busy) {
                                return;
                            }

                            if (added.length > 0) {
                                setWidenOpen(true);
                            } else {
                                save();
                            }
                        }}
                    >
                        {snapshot.grantees.map((grantee) => (
                            <ScopePicker<FamilyShareScope>
                                key={grantee.userId}
                                shared
                                legend={t('accounts.sharing.family.with', {
                                    name: grantee.name,
                                })}
                                // Nothing new for somebody who is switched off: only what they hold, to keep or to end.
                                hint={
                                    grantee.notInUse
                                        ? t('accounts.sharing.not_in_use')
                                        : undefined
                                }
                                offered={
                                    grantee.notInUse
                                        ? shareScopes.filter((scope) =>
                                              grantee.scopes.includes(scope),
                                          )
                                        : shareScopes
                                }
                                value={snapshot.grants[grantee.userId] ?? []}
                                onChange={(next) => {
                                    setSaved(false);
                                    setSnapshot((current) => ({
                                        ...current,
                                        grants: {
                                            ...current.grants,
                                            [grantee.userId]: next,
                                        },
                                    }));
                                }}
                            />
                        ))}
                        {errors.grants ? (
                            <Alert
                                tone="danger"
                                announce
                                title={errors.grants}
                            />
                        ) : null}
                        <p className="text-small text-text-secondary">
                            {t('accounts.sharing.more_hint')}
                        </p>
                        <SavedNote shown={saved} />
                        <LimitLine
                            sending={busy && !widenOpen && showing === null}
                        />
                        <Button
                            type="submit"
                            block
                            loading={busy && !widenOpen && showing === null}
                        >
                            {t('accounts.sharing.save')}
                        </Button>
                    </form>
                )}
            </AccountCard>

            {props.caregivers.length > 0 ? (
                <AccountCard
                    title={t('accounts.sharing.caregivers.title')}
                    description={t('accounts.sharing.caregivers.hint')}
                >
                    <ul className="flex flex-col gap-4">
                        {props.caregivers.map((caregiver) => (
                            <li
                                key={caregiver.linkId}
                                className="flex min-w-0 flex-col gap-2 border-t border-border-default pt-4 first:border-t-0 first:pt-0"
                            >
                                <h3 className="min-w-0 text-body-strong break-words text-text-primary">
                                    {caregiver.name}
                                </h3>
                                {caregiver.notInUse ? (
                                    <p className="text-body text-text-secondary">
                                        {t('accounts.sharing.not_in_use')}
                                    </p>
                                ) : null}
                                {caregiver.scopes.length === 0 ? (
                                    <p className="text-body text-text-secondary">
                                        {t(
                                            'accounts.sharing.caregivers.only_profile',
                                        )}
                                    </p>
                                ) : (
                                    <ul
                                        aria-label={t(
                                            'accounts.sharing.caregivers.may',
                                        )}
                                        className="flex flex-wrap gap-1.5"
                                    >
                                        {caregiver.scopes.map((scope) => (
                                            <li key={scope}>
                                                <Badge tone="neutral">
                                                    {t(scopeKey(scope))}
                                                </Badge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <p className="text-body text-text-primary">
                                    {caregiver.validUntil === null
                                        ? t(
                                              'accounts.sharing.caregivers.no_end',
                                          )
                                        : t(
                                              'accounts.sharing.caregivers.until',
                                              {
                                                  date: day(
                                                      caregiver.validUntil,
                                                  ),
                                              },
                                          )}
                                </p>
                                <Link
                                    href={caregiver.url}
                                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                                >
                                    {t(
                                        caregiver.notInUse
                                            ? 'accounts.sharing.caregivers.remove'
                                            : 'accounts.sharing.caregivers.change',
                                        { name: caregiver.name },
                                    )}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </AccountCard>
            ) : null}

            <AccountCard
                title={t('accounts.sharing.hidden.title')}
                description={t('accounts.sharing.hidden.hint')}
            >
                {props.hidden.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={EyeOff}
                        title={t('accounts.sharing.hidden.empty')}
                        message=""
                    />
                ) : (
                    <ul className="flex flex-col gap-4">
                        {props.hidden.map((item) => (
                            <li
                                key={item.ruleId}
                                className="flex min-w-0 flex-col gap-1 border-t border-border-default pt-4 first:border-t-0 first:pt-0"
                            >
                                <h3 className="text-body-strong text-text-primary">
                                    {t(
                                        `accounts.sharing.hidden.type.${item.itemType}`,
                                    )}
                                </h3>
                                <p className="min-w-0 text-body break-words text-text-primary">
                                    {item.hiddenFrom === null
                                        ? t('accounts.sharing.hidden.from_all')
                                        : t('accounts.sharing.hidden.from', {
                                              name: item.hiddenFrom.name,
                                          })}
                                </p>
                                {item.itemType === 'observation' ? (
                                    <p className="text-body text-text-primary">
                                        {t('accounts.sharing.hidden.picture')}
                                    </p>
                                ) : null}
                                <p className="text-small text-text-secondary">
                                    {t('accounts.sharing.hidden.since', {
                                        date: day(item.hiddenAt),
                                    })}
                                </p>
                                <Button
                                    variant="secondary"
                                    className="self-start"
                                    onClick={() => setShowing(item)}
                                >
                                    {t('accounts.sharing.hidden.show')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </AccountCard>

            <ConfirmDialog
                open={widenOpen}
                onOpenChange={setWidenOpen}
                title={t('accounts.sharing.widen.title', {
                    name: props.person.name,
                })}
                description={t('accounts.sharing.widen.body')}
                confirmLabel={t('accounts.sharing.widen.confirm')}
                cancelLabel={t('accounts.sharing.widen.cancel')}
                busy={busy}
                onConfirm={save}
            >
                <ul className="flex list-disc flex-col gap-1 pl-6 text-left text-body text-text-primary">
                    {added.map((row) => (
                        <li key={row.userId}>
                            {t('accounts.sharing.widen.line', {
                                name: row.name,
                                what: row.scopes
                                    .map((scope) => t(scopeKey(scope, true)))
                                    .join(', '),
                            })}
                        </li>
                    ))}
                </ul>
                <LimitLine sending={busy} />
            </ConfirmDialog>

            <ConfirmDialog
                open={showing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setShowing(null);
                    }
                }}
                title={t('accounts.sharing.hidden.show_title')}
                description={
                    showing === null
                        ? undefined
                        : showing.hiddenFrom === null
                          ? t('accounts.sharing.hidden.show_body_all')
                          : t('accounts.sharing.hidden.show_body_one', {
                                name: showing.hiddenFrom.name,
                            })
                }
                confirmLabel={t('accounts.sharing.hidden.show')}
                cancelLabel={t('accounts.sharing.hidden.keep')}
                busy={busy}
                onConfirm={() => {
                    if (showing) {
                        send(
                            { method: 'delete', url: showing.unhideUrl },
                            {
                                onSuccess: () => setShowing(null),
                                // The second step takes over: its dialog must be the only one open.
                                onDeferred: () => setShowing(null),
                                // The words of a refusal stand at the top of the page.
                                onError: () => setShowing(null),
                            },
                        );
                    }
                }}
            >
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </AccountPage>
    );
}
