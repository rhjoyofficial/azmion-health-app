// The frame of every Account page of the patient web (plan-WP-08, spec/06 WB-27: "Account" is one
// area with tabs, each tab a page). It carries what every one of those pages needs, once:
// the signed-in patient frame with "Account" as the current menu item, the tabs the server sent,
// the back link of a page under a tab, the page problem, a refusal of the whole form and the
// stale-save words, and the slot of the step-up dialog. Words through t(), URLs only from props.
import { Head, Link } from '@inertiajs/react';
import type { Errors, Page } from '@inertiajs/core';
import { ArrowLeft } from 'lucide-react';
import {
    useCallback,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ReactNode, RefObject } from 'react';
import {
    ProblemAlert,
    problemOf,
    problemOfPage,
    usePageErrors,
} from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { sendAction, useStepUp } from '@/kit/auth/step-up-dialog';
import type { PlaceOfAnswer, RunAction } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { FailedNote } from '@/kit/feedback/failed';
import type { FailedWrite } from '@/kit/feedback/failed';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useNextPage } from '@/lib/next-page';
import { cn } from '@/lib/utils';
import { ActingForPersonBar } from './acting-for-bar';
import { useUnclaimedLimit } from './limit-line';
import type {
    AccountStepUp,
    AccountTab,
    AccountTabKey,
} from '@/types/accounts-pages';
import type { AuthProblem } from '@/types/auth-pages';

/** A button whose words may wrap: a long Bangla label must not push a 360 px screen wide. */
export const wrapButton =
    'h-auto min-h-touch max-w-full py-2 text-center whitespace-normal';

/**
 * The viewer's own person among the people a page lists. The server puts the own person first in
 * every such list (people of data rights and of the consent pages): the one place that relies on it.
 */
export function ownPersonOf<T extends { personId: string }>(
    people: T[],
): T | undefined {
    return people[0];
}

/**
 * Brings an element into view when `news` arrives or changes: a send keeps the scroll place, and
 * on a phone its answer stands a screen or more above the button that asked for it.
 */
export function useIntoView(news: unknown): RefObject<HTMLDivElement | null> {
    const target = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (news) {
            target.current?.scrollIntoView?.({ block: 'center' });
        }
    }, [news]);

    return target;
}

/**
 * A refusal that comes back as the page problem (the cool-off after a PIN reset, a 303 the Inertia
 * client calls a success) is no success: the caller hears `onError`, so no page says "received"
 * and no form is emptied for a write the server refused. The frame shows the problem.
 */
function honest(run: RunAction): RunAction {
    return (action, options = {}) =>
        run(action, {
            ...options,
            onSuccess: (page) => {
                if (problemOf(page) === null) {
                    options.onSuccess?.(page);
                } else {
                    options.onError?.({});
                }
            },
        });
}

/**
 * `run(action)` for a page with an action on the step-up list (decision 46): it sends the write
 * and, when the server asks for a fresh second step, opens the dialog and sends the same write
 * again. Render `dialog` once, through AccountPage's `dialog`.
 */
export function useAccountRun(stepUp: AccountStepUp, place?: PlaceOfAnswer) {
    const { run, dialog, open } = useStepUp({
        stepUpUrl: stepUp.url,
        method: stepUp.method,
        stepUpMinutes: stepUp.minutes,
        place,
    });

    return { run: useMemo(() => honest(run), [run]), dialog, open };
}

const plainRun = (place: PlaceOfAnswer): RunAction =>
    honest((action, options = {}) =>
        sendAction(
            action,
            place({
                onSuccess: (page: Page) => options.onSuccess?.(page),
                onError: (errors: Errors) => options.onError?.(errors),
                onFinish: () => options.onFinish?.(),
            }),
        ),
    );

/** `run(action)` for a page with no step-up action: the write goes out as it is. */
export function usePlainRun(place?: PlaceOfAnswer): RunAction {
    const nextPage = useNextPage();
    const placed = place ?? nextPage;

    return useMemo(() => plainRun(placed), [placed]);
}

/**
 * Wraps a `run` so the page knows a write is on its way (`busy`: the button shows its spinner and
 * a second press does nothing). While the step-up dialog holds the write, the page is not busy.
 */
export function useBusy(run: RunAction): { busy: boolean; send: RunAction } {
    const [busy, setBusy] = useState(false);
    const send: RunAction = useCallback(
        (action, options = {}) => {
            setBusy(true);
            run(action, {
                ...options,
                onDeferred: () => {
                    setBusy(false);
                    options.onDeferred?.();
                },
                onFinish: () => {
                    setBusy(false);
                    options.onFinish?.();
                },
            });
        },
        [run],
    );

    return { busy, send };
}

function AccountTabs({
    tabs,
    active,
}: {
    tabs: AccountTab[];
    active?: AccountTabKey;
}) {
    const { t } = useI18n();
    const row = useRef<HTMLUListElement>(null);

    // The row is wider than a phone and scrolls sideways: the open tab must be in view, not off the
    // edge. Only this row moves, never the page. Large text, the web font and a turned phone change
    // the widths after the first paint, so it is done again then.
    useEffect(() => {
        const list = row.current;
        const open = list?.querySelector('[aria-current="page"]');

        if (!list || !open) {
            return;
        }

        const centre = () => {
            const frame = list.getBoundingClientRect();
            const tab = open.getBoundingClientRect();

            list.scrollLeft +=
                tab.left + tab.width / 2 - (frame.left + frame.width / 2);
        };
        const widths = new ResizeObserver(centre);

        centre();
        [list, ...list.children].forEach((item) => widths.observe(item));

        return () => widths.disconnect();
    }, [active]);

    return (
        <nav aria-label={t('accounts.tabs.label')}>
            <ul
                ref={row}
                className="flex gap-1 overflow-x-auto border-b border-border-default"
            >
                {tabs.map((tab) => (
                    <li key={tab.key} className="shrink-0">
                        <Link
                            href={tab.href}
                            aria-current={
                                tab.key === active ? 'page' : undefined
                            }
                            className={cn(
                                'inline-flex min-h-touch items-center border-b-2 border-transparent px-3 text-label text-text-primary transition-colors hover:text-text-link motion-reduce:transition-none',
                                tab.key === active &&
                                    'border-surface-primary text-text-link',
                            )}
                        >
                            {t(`accounts.tabs.${tab.key}`)}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

export function AccountPage({
    title,
    documentTitle = title,
    intro,
    tabs,
    activeTab,
    back,
    personName,
    problem,
    failedWrite,
    dialog,
    children,
}: {
    /** The page title: the h1 of the top bar and the document title. */
    title: string;
    /**
     * The document title when `title` names a person: it stays in the browser history of a phone
     * that a family shares, so it says only what kind of page this is.
     */
    documentTitle?: string;
    /** One grey line under the tabs: what this page is for. */
    intro?: ReactNode;
    /** The tabs of the Account area as the server sent them; a page under a tab sends none. */
    tabs?: AccountTab[];
    activeTab?: AccountTabKey;
    /** The way back of a page under a tab (a form, one person, one link). */
    back?: { href: string; label: string };
    /**
     * The person the page is about when it is not the viewer: the "Acting for" bar names them. Left
     * out or null = the viewer's own page, no bar. Never the person picked on the home page: an
     * Account page does not follow that pick.
     */
    personName?: string | null;
    /** The page problem (auth_errors); what belongs to the step-up dialog is not shown. */
    problem?: AuthProblem | null;
    /** `create` for a page that is only a form: after no answer the words lead to `back` first. */
    failedWrite?: FailedWrite;
    /** The step-up dialog of `useAccountRun()`. */
    dialog?: ReactNode;
    children: ReactNode;
}) {
    const errors = usePageErrors();
    const shown = problemOfPage(problem);
    const refusal = useRef<HTMLDivElement>(null);
    const errorWords = errors.form ?? errors.stale_write;
    const limit = useUnclaimedLimit();

    // The words stand at the top, and a save keeps the scroll place: bring them to a reader who is
    // far below them on a phone. `errors` and `problem` are new objects after every full visit, so
    // a second refusal with the same words is brought into view too; paging a list keeps the
    // problem it had, and does not move the page.
    useEffect(() => {
        if (errorWords) {
            refusal.current?.scrollIntoView?.({ block: 'center' });
        }
    }, [errorWords, errors]);
    useEffect(() => {
        if (shown) {
            refusal.current?.scrollIntoView?.({ block: 'center' });
        }
    }, [shown]);
    useEffect(() => {
        if (limit) {
            refusal.current?.scrollIntoView?.({ block: 'center' });
        }
    }, [limit]);

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="account"
            actingFor={
                personName ? <ActingForPersonBar name={personName} /> : null
            }
        >
            <Head title={documentTitle} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {tabs && tabs.length > 0 ? (
                    <AccountTabs tabs={tabs} active={activeTab} />
                ) : null}
                {back ? (
                    <Link
                        href={back.href}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={ArrowLeft} size="sm" />
                        {back.label}
                    </Link>
                ) : null}
                {intro ? (
                    <p className="text-body text-text-secondary">{intro}</p>
                ) : null}
                <FailedNote what={failedWrite} look={back} />
                <div ref={refusal} className="flex flex-col gap-4 empty:hidden">
                    <ProblemAlert problem={shown} surface="patient_web" />
                    {errors.form ? (
                        <Alert tone="danger" announce title={errors.form} />
                    ) : null}
                    {errors.stale_write ? (
                        <Alert
                            tone="danger"
                            announce
                            title={errors.stale_write}
                        />
                    ) : null}
                    {limit ? <Alert tone="danger" title={limit} /> : null}
                </div>
                {children}
            </div>
            {dialog}
        </AuthWorkArea>
    );
}

/** The green line of a form after its save, read out. The form takes it away with the next change. */
export function SavedNote({ shown }: { shown: boolean }) {
    const { t } = useI18n();

    return shown ? (
        <Alert tone="success" announce title={t('accounts.form.saved')} />
    ) : null;
}

/** One white card of an Account page: a region named by its title, with its buttons at the right. */
export function AccountCard({
    title,
    description,
    actions,
    className,
    children,
}: {
    title?: string;
    description?: ReactNode;
    actions?: ReactNode;
    className?: string;
    children?: ReactNode;
}) {
    const headingId = useId();

    return (
        <section
            aria-labelledby={title ? headingId : undefined}
            className={cn(
                'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4',
                className,
            )}
        >
            {title || actions ? (
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex min-w-0 flex-col gap-1">
                        {title ? (
                            <h2
                                id={headingId}
                                className="text-h2 text-text-primary"
                            >
                                {title}
                            </h2>
                        ) : null}
                        {description ? (
                            <p className="text-small text-text-secondary">
                                {description}
                            </p>
                        ) : null}
                    </div>
                    {actions ? (
                        <div className="flex flex-wrap items-center gap-2">
                            {actions}
                        </div>
                    ) : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}
