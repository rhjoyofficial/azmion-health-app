// PA-90 Caregivers (plan-WP-08 decisions 21 and 22, WB-27 caregivers tab): the links I gave, the
// invitations that wait, the people I care for, and "Link a caregiver" for each person I manage.
// Ending a link or cancelling an invitation narrows access, so it needs no second step: one
// confirm that says what will happen, then a DELETE to the URL the server gave for that row. Who is
// switched off (CR-28) stays by name with "Not in use now": no way in, no reason, only the end.
import { Link } from '@inertiajs/react';
import { HeartHandshake, UserPlus } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import {
    AccountCard,
    AccountPage,
    useBusy,
    usePlainRun,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type {
    CaregiverScope,
    CaregiversPageProps,
} from '@/types/accounts-pages';

/** What is about to be ended, and the words of its confirm. */
type Ending = {
    url: string;
    title: string;
    body: string;
    confirm: string;
    keep: string;
};

/** The ticks of a link as words, or "Only the name, age and sex" for a link with no tick. */
function ScopeWords({
    label,
    scopes,
}: {
    label: string;
    scopes: CaregiverScope[];
}) {
    const { t } = useI18n();

    if (scopes.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('accounts.caregivers.only_profile')}
            </p>
        );
    }

    return (
        <ul aria-label={label} className="flex flex-wrap gap-1.5">
            {scopes.map((scope) => (
                <li key={scope}>
                    <Badge tone="neutral">
                        {t(`accounts.scopes.${scope}`)}
                    </Badge>
                </li>
            ))}
        </ul>
    );
}

/** Somebody who is switched off, in words that give no reason. */
function NotInUse() {
    const { t } = useI18n();

    return (
        <Badge tone="warning" className="self-start">
            {t('accounts.family.not_in_use')}
        </Badge>
    );
}

/** One row: a heading, its lines, and its buttons under them (they wrap at 360 px). */
function Row({
    heading,
    children,
    actions,
}: {
    heading: ReactNode;
    children?: ReactNode;
    actions: ReactNode;
}) {
    return (
        <li className="flex min-w-0 flex-col gap-2 border-t border-border-default pt-4 first:border-t-0 first:pt-0">
            <h3 className="min-w-0 text-body-strong break-words text-text-primary">
                {heading}
            </h3>
            {children}
            <div className="flex flex-wrap items-center gap-2">{actions}</div>
        </li>
    );
}

export default function Caregivers(props: CaregiversPageProps) {
    const { t, digits } = useI18n();
    const { busy, send } = useBusy(usePlainRun());
    const [ending, setEnding] = useState<Ending | null>(null);
    const notInUse = props.notInUseCaringFor ?? [];
    const day = (moment: string) => formatDate(moment, { digits });
    const until = (moment: string | null) =>
        moment === null
            ? t('accounts.caregivers.no_end')
            : t('accounts.caregivers.until', { date: day(moment) });

    return (
        <AccountPage
            title={t('accounts.caregivers.title')}
            intro={t('accounts.caregivers.intro')}
            tabs={props.tabs}
            activeTab="caregivers"
        >
            <AccountCard title={t('accounts.caregivers.link.title')}>
                <div className="flex flex-wrap gap-2">
                    {props.people.map((person) => (
                        <Button
                            key={person.personId}
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={person.inviteUrl}>
                                <Icon icon={UserPlus} size="sm" />
                                {props.people.length === 1
                                    ? t('accounts.caregivers.link.title')
                                    : t('accounts.caregivers.link.for', {
                                          name: person.name,
                                      })}
                            </Link>
                        </Button>
                    ))}
                </div>
            </AccountCard>

            <AccountCard title={t('accounts.caregivers.given.title')}>
                {props.given.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={HeartHandshake}
                        title={t('accounts.caregivers.given.empty')}
                        message=""
                    />
                ) : (
                    <ul className="flex flex-col gap-4">
                        {props.given.map((link) => (
                            <Row
                                key={link.linkId}
                                heading={link.caregiverName}
                                actions={
                                    <>
                                        {link.notInUse ? null : (
                                            <Button
                                                asChild
                                                variant="secondary"
                                                className={wrapButton}
                                            >
                                                <Link href={link.url}>
                                                    {t(
                                                        'accounts.caregivers.change',
                                                        {
                                                            name: link.caregiverName,
                                                        },
                                                    )}
                                                </Link>
                                            </Button>
                                        )}
                                        <Button
                                            variant="ghost"
                                            onClick={() =>
                                                setEnding({
                                                    url: link.removeUrl,
                                                    title: t(
                                                        'accounts.caregivers.remove_title',
                                                        {
                                                            name: link.caregiverName,
                                                        },
                                                    ),
                                                    body: t(
                                                        'accounts.caregivers.remove_body',
                                                        {
                                                            caregiver:
                                                                link.caregiverName,
                                                            person: link.person
                                                                .name,
                                                        },
                                                    ),
                                                    confirm: t(
                                                        'accounts.caregivers.remove',
                                                    ),
                                                    keep: t(
                                                        'accounts.caregivers.keep',
                                                    ),
                                                })
                                            }
                                        >
                                            {t('accounts.caregivers.remove')}
                                        </Button>
                                    </>
                                }
                            >
                                {link.notInUse ? <NotInUse /> : null}
                                <p className="text-body text-text-secondary">
                                    {t('accounts.caregivers.given.for', {
                                        name: link.person.name,
                                    })}
                                </p>
                                <ScopeWords
                                    label={t('accounts.caregivers.may')}
                                    scopes={link.scopes}
                                />
                                {link.formClosed ? (
                                    <p className="text-body text-text-primary">
                                        {t('accounts.caregivers.form_closed', {
                                            caregiver: link.caregiverName,
                                        })}
                                    </p>
                                ) : null}
                                <p className="text-body text-text-primary">
                                    {until(link.validUntil)}
                                </p>
                            </Row>
                        ))}
                    </ul>
                )}
            </AccountCard>

            {props.pending.length > 0 ? (
                <AccountCard title={t('accounts.caregivers.pending.title')}>
                    <ul className="flex flex-col gap-4">
                        {props.pending.map((invitation) => (
                            <Row
                                key={invitation.invitationId}
                                heading={
                                    <span dir="ltr">
                                        {invitation.phoneMasked}
                                    </span>
                                }
                                actions={
                                    <Button
                                        variant="ghost"
                                        onClick={() =>
                                            setEnding({
                                                url: invitation.cancelUrl,
                                                title: t(
                                                    'accounts.caregivers.pending.cancel_title',
                                                    {
                                                        phone: invitation.phoneMasked,
                                                    },
                                                ),
                                                body: t(
                                                    'accounts.caregivers.pending.cancel_body',
                                                ),
                                                confirm: t(
                                                    'accounts.caregivers.pending.cancel',
                                                ),
                                                keep: t(
                                                    'accounts.caregivers.pending.keep',
                                                ),
                                            })
                                        }
                                    >
                                        {t(
                                            'accounts.caregivers.pending.cancel',
                                        )}
                                    </Button>
                                }
                            >
                                <p className="text-body text-text-secondary">
                                    {t('accounts.caregivers.pending.for', {
                                        name: invitation.person.name,
                                    })}
                                </p>
                                <ScopeWords
                                    label={t('accounts.caregivers.may')}
                                    scopes={invitation.scopes}
                                />
                                <p className="text-body text-text-primary">
                                    {until(invitation.linkValidUntil)}
                                </p>
                                <p className="text-small text-text-secondary">
                                    {t('accounts.caregivers.pending.expires', {
                                        date: day(invitation.expiresAt),
                                    })}
                                </p>
                            </Row>
                        ))}
                    </ul>
                </AccountCard>
            ) : null}

            <AccountCard title={t('accounts.caregivers.caring.title')}>
                {props.caringFor.length +
                    props.formerCaringFor.length +
                    notInUse.length ===
                0 ? (
                    <StateBlock
                        kind="empty"
                        icon={HeartHandshake}
                        title={t('accounts.caregivers.caring.empty')}
                        message=""
                    />
                ) : (
                    <ul className="flex flex-col gap-4">
                        {props.caringFor.map((cared) => (
                            <Row
                                key={cared.linkId}
                                heading={
                                    <Link
                                        href={cared.personUrl}
                                        className="inline-flex min-h-touch items-center text-text-link underline underline-offset-4"
                                    >
                                        {cared.person.name}
                                    </Link>
                                }
                                actions={
                                    <Button
                                        variant="ghost"
                                        onClick={() =>
                                            setEnding({
                                                url: cared.removeUrl,
                                                title: t(
                                                    'accounts.caregivers.caring.stop_title',
                                                    { name: cared.person.name },
                                                ),
                                                body: t(
                                                    'accounts.caregivers.caring.stop_body',
                                                    { name: cared.person.name },
                                                ),
                                                confirm: t(
                                                    'accounts.caregivers.remove',
                                                ),
                                                keep: t(
                                                    'accounts.caregivers.keep',
                                                ),
                                            })
                                        }
                                    >
                                        {t('accounts.caregivers.remove')}
                                    </Button>
                                }
                            >
                                <ScopeWords
                                    label={t('accounts.caregivers.you_may')}
                                    scopes={cared.scopes}
                                />
                                {cared.formClosed ? (
                                    <p className="text-body text-text-primary">
                                        {t(
                                            'accounts.caregivers.form_closed_mine',
                                            { name: cared.person.name },
                                        )}
                                    </p>
                                ) : null}
                                <p className="text-body text-text-primary">
                                    {until(cared.validUntil)}
                                </p>
                            </Row>
                        ))}
                        {notInUse.map((link) => (
                            <Row
                                key={link.linkId}
                                heading={link.name}
                                actions={
                                    <Button
                                        variant="ghost"
                                        onClick={() =>
                                            setEnding({
                                                url: link.removeUrl,
                                                title: t(
                                                    'accounts.caregivers.caring.stop_title',
                                                    { name: link.name },
                                                ),
                                                body: t(
                                                    'accounts.caregivers.caring.stop_body',
                                                    { name: link.name },
                                                ),
                                                confirm: t(
                                                    'accounts.caregivers.remove',
                                                ),
                                                keep: t(
                                                    'accounts.caregivers.keep',
                                                ),
                                            })
                                        }
                                    >
                                        {t('accounts.caregivers.remove')}
                                    </Button>
                                }
                            >
                                <NotInUse />
                            </Row>
                        ))}
                        {/* Removed from their family: no name and no way in, only the end of the link. */}
                        {props.formerCaringFor.map((link) => {
                            const who =
                                link.relationship === null ||
                                link.relationship === 'other'
                                    ? t(
                                          'accounts.caregivers.caring.former_unknown',
                                      )
                                    : t('accounts.caregivers.caring.former', {
                                          relation: t(
                                              `accounts.relationship.${link.relationship}`,
                                          ),
                                      });

                            return (
                                <Row
                                    key={link.linkId}
                                    heading={who}
                                    actions={
                                        <Button
                                            variant="ghost"
                                            onClick={() =>
                                                setEnding({
                                                    url: link.removeUrl,
                                                    title: t(
                                                        'accounts.caregivers.caring.former_title',
                                                    ),
                                                    body: t(
                                                        'accounts.caregivers.caring.former_body',
                                                        { who },
                                                    ),
                                                    confirm: t(
                                                        'accounts.caregivers.remove',
                                                    ),
                                                    keep: t(
                                                        'accounts.caregivers.keep',
                                                    ),
                                                })
                                            }
                                        >
                                            {t('accounts.caregivers.remove')}
                                        </Button>
                                    }
                                />
                            );
                        })}
                    </ul>
                )}
            </AccountCard>

            <ConfirmDialog
                open={ending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEnding(null);
                    }
                }}
                tone="danger"
                title={ending?.title ?? ''}
                description={ending?.body}
                confirmLabel={ending?.confirm ?? ''}
                cancelLabel={ending?.keep}
                busy={busy}
                onConfirm={() => {
                    if (ending) {
                        send(
                            { method: 'delete', url: ending.url },
                            {
                                onSuccess: () => setEnding(null),
                                // The words of a refusal stand at the top of the page.
                                onError: () => setEnding(null),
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
