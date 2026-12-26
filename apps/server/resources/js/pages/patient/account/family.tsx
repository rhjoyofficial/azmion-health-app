// PA-86 Family group (WB-27 family tab, plan-WP-08 decisions 11 to 16, 49 and 50): the groups the
// viewer is an adult of. Members are shown by name only (no record of another adult, RL-04), with
// the waiting invitations of the holder and the removed dependants a manager can still bring back.
// Leaving, removing and handing the holder role over each ask first and say what will happen; the
// server asks for the second step where decision 46 says so. Every URL comes from the props. A
// switched-off member (CR-28) stays by name with "Not in use now", without a reason; only who
// manages a dependant reads until which day the record can be kept, and keeps it with one press.
import { Link } from '@inertiajs/react';
import {
    ChevronRight,
    FolderHeart,
    Mail,
    TriangleAlert,
    UserPlus,
    UserRoundPlus,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    AccountCard,
    AccountPage,
    useAccountRun,
    useBusy,
    wrapButton,
} from '@/kit/accounts/account-page';
import { WaitingInvitation } from '@/kit/accounts/invitation-parts';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { Avatar } from '@/kit/display/avatar';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type {
    FamilyGroupView,
    FamilyMemberRow,
    FamilyPageProps,
    MemberRole,
    SentInvitationRow,
} from '@/types/accounts-pages';

/** The longest name a group may have (decision 11). */
const GROUP_NAME_MAX = 60;

const roleTone: Record<MemberRole, BadgeTone> = {
    holder: 'primary',
    adult: 'neutral',
    dependant: 'info',
};

/** Why a dependant is removed: a fixed list, never typed text (it stays in the audit row). */
const removalReasons = [
    'added_by_mistake',
    'no_longer_managed',
    'other',
] as const;

type RemovalReason = (typeof removalReasons)[number];

/** What the confirm dialog is asking about right now. */
type Ask =
    | { kind: 'remove'; member: FamilyMemberRow; url: string }
    | { kind: 'holder'; member: FamilyMemberRow; url: string }
    | { kind: 'leave'; group: FamilyGroupView; url: string }
    | { kind: 'cancel'; invitation: SentInvitationRow };

function actionOf(ask: Ask, reason: RemovalReason | undefined): PendingAction {
    switch (ask.kind) {
        case 'remove':
            return {
                method: 'delete',
                url: ask.url,
                ...(reason ? { data: { reason } } : {}),
            };
        case 'holder':
            return {
                method: 'post',
                url: ask.url,
                data: { member_id: ask.member.memberId },
            };
        case 'leave':
            return { method: 'delete', url: ask.url };
        case 'cancel':
            return { method: 'delete', url: ask.invitation.cancelUrl };
    }
}

function MemberRowItem({
    member,
    busy,
    onAsk,
    onKeep,
}: {
    member: FamilyMemberRow;
    busy: boolean;
    onAsk: (ask: Ask) => void;
    onKeep: (url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { removeUrl, makeHolderUrl } = member;
    const keep = member.keep ?? null;
    const forName = (
        <span className="sr-only">
            {t('accounts.family.for_name', { name: member.name })}
        </span>
    );

    return (
        <li className="flex flex-wrap items-center gap-3 py-3">
            <Avatar name={member.name} size="l" />
            <div className="flex min-w-0 flex-1 basis-40 flex-col gap-1">
                <p className="text-body-strong break-words text-text-primary">
                    {member.isMe
                        ? t('accounts.family.you', { name: member.name })
                        : member.name}
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge tone={roleTone[member.role]}>
                        {t(`accounts.family.role.${member.role}`)}
                    </Badge>
                    {member.relationship ? (
                        <span className="text-small text-text-secondary">
                            {t(`accounts.relationship.${member.relationship}`)}
                        </span>
                    ) : null}
                    {member.notInUse ? (
                        <Badge tone="warning">
                            {t('accounts.family.not_in_use')}
                        </Badge>
                    ) : null}
                </div>
                {keep ? (
                    <p className="text-small text-text-primary">
                        {t('accounts.family.keep_until', {
                            date: format.date(keep.until),
                        })}
                    </p>
                ) : null}
                {member.consentNeeded && member.consentUrl ? (
                    <Link
                        href={member.consentUrl}
                        className="inline-flex min-h-touch items-center self-start rounded-sm"
                    >
                        <Badge
                            tone="warning"
                            icon={TriangleAlert}
                            className="h-auto text-left whitespace-normal"
                        >
                            {t('accounts.picker.consent_needed', {
                                name: member.name,
                            })}
                        </Badge>
                    </Link>
                ) : null}
                {member.ownAccountOffered ? (
                    <p className="text-small text-text-info">
                        {t('accounts.family.own_account_offer', {
                            name: member.name,
                        })}
                    </p>
                ) : null}
            </div>
            <div className="flex max-w-full flex-wrap items-center gap-2">
                {member.vaultUrl ? (
                    <Button asChild variant="secondary" className={wrapButton}>
                        <Link href={member.vaultUrl}>
                            <Icon icon={FolderHeart} size="sm" />
                            <span>
                                {t('vault_pages.title')}
                                {forName}
                            </span>
                        </Link>
                    </Button>
                ) : null}
                {keep ? (
                    <Button
                        className={wrapButton}
                        disabled={busy}
                        onClick={() => onKeep(keep.url)}
                    >
                        {t('accounts.family.keep_record', {
                            name: member.name,
                        })}
                    </Button>
                ) : null}
                {makeHolderUrl ? (
                    <Button
                        variant="secondary"
                        className={wrapButton}
                        onClick={() =>
                            onAsk({
                                kind: 'holder',
                                member,
                                url: makeHolderUrl,
                            })
                        }
                    >
                        <span>
                            {t('accounts.family.make_holder')}
                            {forName}
                        </span>
                    </Button>
                ) : null}
                {removeUrl ? (
                    <Button
                        variant="secondary"
                        className={wrapButton}
                        onClick={() =>
                            onAsk({ kind: 'remove', member, url: removeUrl })
                        }
                    >
                        <span>
                            {t('accounts.family.remove')}
                            {forName}
                        </span>
                    </Button>
                ) : null}
                {member.url ? (
                    <Link
                        href={member.url}
                        aria-label={t('accounts.family.open_member', {
                            name: member.name,
                        })}
                        className="inline-flex size-touch shrink-0 items-center justify-center rounded-full text-icon-default hover:bg-surface-sunken"
                    >
                        <Icon icon={ChevronRight} />
                    </Link>
                ) : null}
            </div>
        </li>
    );
}

function GroupCard({
    group,
    busy,
    onAsk,
    onSend,
}: {
    group: FamilyGroupView;
    busy: boolean;
    onAsk: (ask: Ask) => void;
    /** "Restore" and "Keep the record": a write that asks nothing first. */
    onSend: (url: string) => void;
}) {
    const { t } = useI18n();
    const { leave, addDependant, inviteAdult } = group.actions;
    const full = group.memberCount >= group.maxMembers;

    return (
        <AccountCard
            title={group.name}
            description={t('accounts.family.count', {
                n: group.memberCount,
                max: group.maxMembers,
            })}
            actions={
                <Badge
                    tone={group.viewerRole === 'holder' ? 'primary' : 'neutral'}
                >
                    {t(
                        group.viewerRole === 'holder'
                            ? 'accounts.family.you_hold'
                            : 'accounts.family.you_adult',
                    )}
                </Badge>
            }
        >
            {full ? (
                <Alert
                    tone="info"
                    title={t('accounts.family.full', {
                        n: group.maxMembers,
                    })}
                />
            ) : null}
            <ul
                aria-label={t('accounts.family.members')}
                className="flex flex-col divide-y divide-border-default"
            >
                {group.members.map((member) => (
                    <MemberRowItem
                        key={member.memberId}
                        member={member}
                        busy={busy}
                        onAsk={onAsk}
                        onKeep={onSend}
                    />
                ))}
            </ul>
            {addDependant || inviteAdult ? (
                <div className="flex flex-wrap gap-2">
                    {addDependant ? (
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={addDependant}>
                                <Icon icon={UserPlus} size="sm" />
                                {t('accounts.family.add_dependant')}
                            </Link>
                        </Button>
                    ) : null}
                    {inviteAdult ? (
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={inviteAdult}>
                                <Icon icon={UserRoundPlus} size="sm" />
                                {t('accounts.family.invite_adult')}
                            </Link>
                        </Button>
                    ) : null}
                </div>
            ) : null}
            {group.pendingInvitations.length > 0 ? (
                <div className="flex flex-col gap-1">
                    <h3 className="text-body-strong text-text-primary">
                        {t('accounts.family.pending_title')}
                    </h3>
                    <ul className="flex flex-col divide-y divide-border-default">
                        {group.pendingInvitations.map((invitation) => (
                            <WaitingInvitation
                                key={invitation.invitationId}
                                invitation={invitation}
                                onCancel={() =>
                                    onAsk({ kind: 'cancel', invitation })
                                }
                            />
                        ))}
                    </ul>
                </div>
            ) : null}
            {group.removed.length > 0 ? (
                <div className="flex flex-col gap-1">
                    <h3 className="text-body-strong text-text-primary">
                        {t('accounts.family.removed_title')}
                    </h3>
                    <ul className="flex flex-col divide-y divide-border-default">
                        {group.removed.map((person) => (
                            <li
                                key={person.personId}
                                className="flex flex-wrap items-center gap-3 py-3"
                            >
                                <div className="flex min-w-0 flex-1 basis-40 flex-col gap-1">
                                    <p className="text-body-strong break-words text-text-primary">
                                        {person.name}
                                    </p>
                                    <p className="text-small text-text-secondary">
                                        {t('accounts.family.removed_on')}{' '}
                                        <DateText value={person.removedAt} />
                                    </p>
                                    <p className="text-small text-text-secondary">
                                        {t('accounts.family.restore_until')}{' '}
                                        <DateText value={person.restoreUntil} />
                                    </p>
                                </div>
                                <Button
                                    variant="secondary"
                                    className={wrapButton}
                                    disabled={busy}
                                    onClick={() => onSend(person.restoreUrl)}
                                >
                                    <span>
                                        {t('accounts.family.restore')}
                                        <span className="sr-only">
                                            {t('accounts.family.for_name', {
                                                name: person.name,
                                            })}
                                        </span>
                                    </span>
                                </Button>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
            {group.lastAdultWithDependants ? (
                <Alert tone="warning" title={t('accounts.family.last_adult')} />
            ) : null}
            {leave ? (
                <Button
                    variant="ghost"
                    className={`${wrapButton} self-start`}
                    onClick={() => onAsk({ kind: 'leave', group, url: leave })}
                >
                    {t('accounts.family.leave')}
                </Button>
            ) : null}
        </AccountCard>
    );
}

/** The two ways to start a group: the first member makes it (decision 11). */
function StartLinks({ actions }: { actions: FamilyPageProps['actions'] }) {
    const { t } = useI18n();
    const { addDependant, inviteAdult } = actions;

    return (
        <>
            {addDependant ? (
                <Button asChild className={wrapButton}>
                    <Link href={addDependant}>
                        <Icon icon={UserPlus} size="sm" />
                        {t('accounts.family.add_dependant')}
                    </Link>
                </Button>
            ) : null}
            {inviteAdult ? (
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={inviteAdult}>
                        <Icon icon={UserRoundPlus} size="sm" />
                        {t('accounts.family.invite_adult')}
                    </Link>
                </Button>
            ) : null}
        </>
    );
}

/** Before the first group: the two ways to start, and a group by name for who wants one first. */
function FirstGroup({
    props,
    busy,
    onCreate,
}: {
    props: FamilyPageProps;
    busy: boolean;
    onCreate: (name: string) => void;
}) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const [name, setName] = useState('');
    const [missing, setMissing] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (name.trim() === '') {
            setMissing(true);

            return;
        }

        onCreate(name.trim());
    };

    return (
        <AccountCard>
            <StateBlock
                kind="empty"
                title={t('accounts.family.empty_title')}
                message={t('accounts.family.empty_body')}
                action={
                    <div className="flex flex-wrap justify-center gap-2">
                        <StartLinks actions={props.actions} />
                    </div>
                }
            />
            <form
                noValidate
                onSubmit={submit}
                className="flex flex-col gap-3 border-t border-border-default pt-4"
            >
                <h2 className="text-body-strong text-text-primary">
                    {t('accounts.family.create_title')}
                </h2>
                <FormField
                    label={t('accounts.family.group_name')}
                    hint={t('accounts.family.group_name_hint')}
                    error={missing ? t('forms.required') : errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            value={name}
                            maxLength={GROUP_NAME_MAX}
                            autoComplete="off"
                            onChange={(event) => {
                                setName(event.target.value);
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
                    {t('accounts.family.create')}
                </Button>
            </form>
        </AccountCard>
    );
}

export default function Family(props: FamilyPageProps) {
    const { t } = useI18n();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    // What is asked stays while the dialog closes, so its words do not vanish under the fade.
    const [ask, setAsk] = useState<Ask | null>(null);
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState<RemovalReason>();
    const close = () => setOpen(false);

    const words = (
        current: Ask,
    ): { title: string; body: string; confirm: string } => {
        switch (current.kind) {
            case 'remove':
                return {
                    title: t('accounts.family.remove_title', {
                        name: current.member.name,
                    }),
                    body: t(
                        current.member.role === 'dependant'
                            ? 'accounts.family.remove_dependant_body'
                            : 'accounts.family.remove_adult_body',
                        { name: current.member.name },
                    ),
                    confirm: t('accounts.family.remove'),
                };
            case 'holder':
                return {
                    title: t('accounts.family.make_holder_title', {
                        name: current.member.name,
                    }),
                    body: t('accounts.family.make_holder_body', {
                        name: current.member.name,
                    }),
                    confirm: t('accounts.family.make_holder'),
                };
            case 'leave':
                return {
                    title: t('accounts.family.leave_title', {
                        group: current.group.name,
                    }),
                    body: t('accounts.family.leave_body'),
                    confirm: t('accounts.family.leave'),
                };
            case 'cancel':
                return {
                    title: t('accounts.family.cancel_invitation_title', {
                        phone: current.invitation.phoneMasked,
                    }),
                    body: t('accounts.family.cancel_invitation_body'),
                    confirm: t('accounts.family.cancel_invitation'),
                };
        }
    };
    const shown = ask ? words(ask) : null;

    return (
        <AccountPage
            title={t('accounts.family.title')}
            intro={t('accounts.family.intro')}
            tabs={props.tabs}
            activeTab="family"
            problem={props.problem}
            dialog={dialog}
        >
            <Button
                asChild
                variant="secondary"
                className={`${wrapButton} self-start`}
            >
                <Link href={props.actions.invitations}>
                    <Icon icon={Mail} size="sm" />
                    {t('accounts.family.invitations_link')}
                </Link>
            </Button>
            {props.groups.length === 0 ? (
                <FirstGroup
                    props={props}
                    busy={busy}
                    onCreate={(name) =>
                        send({
                            method: 'post',
                            url: props.actions.create,
                            data: { name },
                        })
                    }
                />
            ) : (
                props.groups.map((group) => (
                    <GroupCard
                        key={group.groupId}
                        group={group}
                        busy={busy}
                        onAsk={(next) => {
                            setAsk(next);
                            setReason(undefined);
                            setOpen(true);
                        }}
                        onSend={(url) => send({ method: 'post', url })}
                    />
                ))
            )}
            {/* In somebody else's group: the server sends these only to a viewer who holds none. */}
            {props.groups.length > 0 &&
            (props.actions.addDependant ?? props.actions.inviteAdult) !==
                null ? (
                <AccountCard
                    title={t('accounts.family.own_group_title')}
                    description={t('accounts.family.own_group_body')}
                >
                    <div className="flex flex-wrap gap-2">
                        <StartLinks actions={props.actions} />
                    </div>
                </AccountCard>
            ) : null}
            {ask && shown ? (
                <ConfirmDialog
                    open={open}
                    onOpenChange={setOpen}
                    tone="danger"
                    title={shown.title}
                    description={shown.body}
                    confirmLabel={shown.confirm}
                    cancelLabel={t('accounts.family.keep')}
                    busy={busy}
                    onConfirm={() =>
                        send(actionOf(ask, reason), {
                            onSuccess: close,
                            onError: close,
                            onDeferred: close,
                        })
                    }
                >
                    {ask.kind === 'remove' &&
                    ask.member.role === 'dependant' ? (
                        <RadioGroup<RemovalReason>
                            label={t('accounts.family.remove_reason')}
                            options={removalReasons.map((value) => ({
                                value,
                                label: t(`accounts.removal_reason.${value}`),
                            }))}
                            value={reason}
                            onChange={setReason}
                        />
                    ) : null}
                    <LimitLine sending={busy} />
                </ConfirmDialog>
            ) : null}
        </AccountPage>
    );
}
