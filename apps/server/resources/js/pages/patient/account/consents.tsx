// PA-96 Consent history (plan-WP-08 decisions 24, 28 and 46, FR-ACC-15, FR-ACC-18, CR-07).
// - The AI listening switch: no second step in either direction (protecting oneself must be easy),
//   but one confirm that says what will happen. It cannot be turned on while tick 1 is withdrawn.
// - The two withdrawals. Tick 2 stops offers at once. Tick 1 says plainly that it asks to close and
//   delete the account, and the server asks for a fresh second step (refused during the cool-off).
// - Every consent row of the person, newest first, each with "Read the text".
// A manager picks whose consent to see: each person has an own page (the URL names the person).
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import {
    AccountCard,
    AccountPage,
    ownPersonOf,
    useAccountRun,
    useBusy,
} from '@/kit/accounts/account-page';
import {
    ConsentAnswerBadge,
    ConsentRow,
    ConsentTextDialog,
} from '@/kit/accounts/consent-row';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { Switch } from '@/kit/forms/switch';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type {
    ConsentHistoryRow,
    ConsentsPageProps,
} from '@/types/accounts-pages';

/** One write that waits for its confirm, with the words of that confirm. */
type Asking = {
    action: PendingAction;
    tone: 'confirm' | 'danger';
    title: string;
    body: string[];
    confirm: string;
    keep: string;
};

/** What the person says now about one agreement: a no counts as withdrawn only after a yes. */
function answerNow(
    given: boolean,
    never: boolean,
): ConsentHistoryRow['action'] {
    if (given) {
        return 'given';
    }

    return never ? 'not_given' : 'withdrawn';
}

export default function Consents(props: ConsentsPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const list = useAccountList<ConsentHistoryRow>('records', props.records);
    const [asking, setAsking] = useState<Asking | null>(null);
    const [reading, setReading] = useState<string | null>(null);
    const name = props.person.name;
    // A dependant has no login: "your account" would be false.
    const own = props.person.personId === ownPersonOf(props.people)?.personId;
    const { withdrawRequired, withdrawOptional } = props.actions;

    const askAiListening = (enabled: boolean) =>
        setAsking({
            action: {
                method: 'put',
                url: props.actions.aiListening,
                data: { enabled },
            },
            tone: enabled ? 'confirm' : 'danger',
            title: enabled
                ? t('accounts.consents.ai.turn_on')
                : t('accounts.consents.ai.withdraw'),
            body: [
                enabled
                    ? t('accounts.consents.ai.turn_on_body', { name })
                    : t('accounts.consents.ai.withdraw_body', { name }),
            ],
            confirm: enabled
                ? t('accounts.consents.ai.turn_on')
                : t('accounts.consents.ai.withdraw'),
            keep: enabled
                ? t('accounts.consents.ai.keep_off')
                : t('accounts.consents.ai.keep_on'),
        });

    return (
        <AccountPage
            title={t('accounts.consents.title')}
            intro={t('accounts.consents.intro', { name })}
            tabs={props.tabs}
            activeTab="consents"
            personName={own ? null : name}
            problem={props.problem}
            dialog={dialog}
        >
            {props.people.length > 1 ? (
                <nav aria-label={t('accounts.consents.people_label')}>
                    <ul className="flex flex-wrap gap-2">
                        {props.people.map((person) => {
                            const current =
                                person.personId === props.person.personId;

                            return (
                                <li key={person.personId}>
                                    <Link
                                        href={person.url}
                                        aria-current={
                                            current ? 'page' : undefined
                                        }
                                        className={cn(
                                            'inline-flex min-h-touch max-w-full items-center rounded-full border border-border-strong px-4 text-label break-words text-text-primary hover:bg-surface-primary-subtle',
                                            current &&
                                                'border-surface-primary bg-surface-primary-subtle text-text-link',
                                        )}
                                    >
                                        {person.name}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>
            ) : null}

            <AccountCard title={t('accounts.consents.ai.title')}>
                <Switch
                    label={t('accounts.consents.ai.label')}
                    hint={t('accounts.consents.ai.hint')}
                    checked={props.aiListening}
                    disabled={!props.requiredGiven}
                    // The switch moves only when the server says so: a press asks first.
                    onCheckedChange={askAiListening}
                />
                {/* A newer required text waits: only the server knows, and refuses the switch. */}
                {errors.enabled ? (
                    <Alert tone="danger" announce title={errors.enabled} />
                ) : null}
                {props.aiListening ? null : (
                    <Alert
                        tone="info"
                        title={t('accounts.consents.ai.off', { name })}
                    >
                        {props.requiredGiven
                            ? null
                            : t('accounts.consents.ai.needs_required')}
                    </Alert>
                )}
            </AccountCard>

            <AccountCard title={t('accounts.consents.agreements.title')}>
                <ul className="flex flex-col gap-4">
                    <li className="flex min-w-0 flex-col items-start gap-2">
                        <p className="text-body text-text-primary">
                            {t('accounts.consent.document.signup_required')}
                        </p>
                        <ConsentAnswerBadge
                            answer={answerNow(
                                props.requiredGiven,
                                props.neverGiven.required,
                            )}
                        />
                        {props.actions.agree === null ? null : (
                            <Link
                                href={props.actions.agree}
                                className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                            >
                                {t('accounts.consents.required.agree')}
                            </Link>
                        )}
                        {withdrawRequired === null ? null : (
                            <Button
                                variant="ghost"
                                onClick={() =>
                                    setAsking({
                                        action: {
                                            method: 'post',
                                            url: withdrawRequired,
                                        },
                                        tone: 'danger',
                                        title: t(
                                            'accounts.consents.required.title',
                                            { name },
                                        ),
                                        body: [
                                            own
                                                ? t(
                                                      'accounts.consents.required.body_delete',
                                                  )
                                                : t(
                                                      'accounts.consents.required.body_delete_for',
                                                      { name },
                                                  ),
                                            own
                                                ? t(
                                                      'accounts.consents.required.body_next',
                                                  )
                                                : t(
                                                      'accounts.consents.required.body_next_for',
                                                      { name },
                                                  ),
                                        ],
                                        confirm: t(
                                            'accounts.consents.required.confirm',
                                        ),
                                        keep: t(
                                            'accounts.consents.required.keep',
                                        ),
                                    })
                                }
                            >
                                {t('accounts.consents.required.withdraw')}
                            </Button>
                        )}
                    </li>
                    <li className="flex min-w-0 flex-col items-start gap-2 border-t border-border-default pt-4">
                        <p className="text-body text-text-primary">
                            {t('accounts.consents.agreements.optional')}
                        </p>
                        <ConsentAnswerBadge
                            answer={answerNow(
                                props.optionalGiven,
                                props.neverGiven.optional,
                            )}
                        />
                        {props.actions.agreeOptional === null ? null : (
                            <Link
                                href={props.actions.agreeOptional}
                                className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                            >
                                {t('accounts.consents.optional.agree')}
                            </Link>
                        )}
                        {withdrawOptional === null ? null : (
                            <Button
                                variant="ghost"
                                onClick={() =>
                                    setAsking({
                                        action: {
                                            method: 'post',
                                            url: withdrawOptional,
                                        },
                                        tone: 'danger',
                                        title: t(
                                            'accounts.consents.optional.withdraw',
                                        ),
                                        body: [
                                            t(
                                                'accounts.consents.optional.body',
                                                { name },
                                            ),
                                        ],
                                        confirm: t(
                                            'accounts.consents.optional.withdraw',
                                        ),
                                        keep: t(
                                            'accounts.consents.optional.keep',
                                        ),
                                    })
                                }
                            >
                                {t('accounts.consents.optional.withdraw')}
                            </Button>
                        )}
                    </li>
                </ul>
                <Link
                    href={props.actions.dataRights}
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('accounts.consents.data_rights')}
                </Link>
            </AccountCard>

            <AccountCard title={t('accounts.consents.history.title')}>
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('accounts.consents.history.empty')}
                        message=""
                    />
                ) : (
                    <ul
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-6"
                    >
                        {list.rows.map((row) => (
                            <li
                                key={row.id}
                                className="min-w-0 border-t border-border-default pt-6 first:border-t-0 first:pt-0"
                            >
                                <ConsentRow
                                    row={row}
                                    onRead={(read) => setReading(read.textUrl)}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {list.footer}
            </AccountCard>

            <ConsentTextDialog url={reading} onClose={() => setReading(null)} />

            <ConfirmDialog
                open={asking !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setAsking(null);
                    }
                }}
                tone={asking?.tone}
                title={asking?.title ?? ''}
                description={asking?.body[0]}
                confirmLabel={asking?.confirm ?? ''}
                cancelLabel={asking?.keep}
                busy={busy}
                onConfirm={() => {
                    if (asking) {
                        send(asking.action, {
                            onSuccess: () => setAsking(null),
                            onError: () => setAsking(null),
                            // The second step takes over: its dialog must be the only one open.
                            onDeferred: () => setAsking(null),
                        });
                    }
                }}
            >
                {asking && asking.body.length > 1 ? (
                    <p>{asking.body[1]}</p>
                ) : null}
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </AccountPage>
    );
}
