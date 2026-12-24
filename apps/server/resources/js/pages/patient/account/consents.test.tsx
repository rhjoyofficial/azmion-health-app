// PA-96 Consent history (plan-WP-08 decisions 24, 28 and 46, FR-ACC-15, FR-ACC-18, CR-07): every
// consent row of a person, the AI listening switch (no second step either way, but a confirm that
// says what will happen), the two withdrawals (tick 2 at once; tick 1 says plainly that it asks to
// close and delete the account, and needs the second step), and the way to "My data rights".
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import {
    looks,
    signedIn,
    stepUp,
    tabs,
    useLooks,
    wear,
} from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    ConsentHistoryRow,
    ConsentsPageProps,
} from '@/types/accounts-pages';
import Consents from './consents';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const me = { personId: 'p1', name: 'Rahima Begum' };
const child = { personId: 'p2', name: 'Nusrat Jahan' };

const given: ConsentHistoryRow = {
    id: 'c1',
    documentKey: 'signup_required',
    version: 3,
    locale: 'bn',
    purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
    purpose: null,
    action: 'given',
    method: 'in_app_tick',
    context: 'signup',
    givenBy: { kind: 'self', name: 'Rahima Begum' },
    recordedAt: '2026-12-04T14:05:00Z',
    textUrl: '/app/consent-texts/d1',
};

const optionalRow: ConsentHistoryRow = {
    ...given,
    id: 'c2',
    documentKey: 'signup_optional',
    version: 2,
    purposes: ['improvement', 'offers'],
    textUrl: '/app/consent-texts/d2',
};

function page(
    data: ConsentHistoryRow[],
    current = 1,
    last = 1,
): ConsentsPageProps['records'] {
    return {
        data,
        meta: { page: current, limit: 20, total: last * 20, last_page: last },
        links: {},
    };
}

const props: ConsentsPageProps = {
    tabs,
    person: me,
    people: [
        { ...me, url: '/app/people/p1/consents' },
        { ...child, url: '/app/people/p2/consents' },
    ],
    records: page([given, optionalRow]),
    aiListening: true,
    requiredGiven: true,
    optionalGiven: true,
    neverGiven: { required: false, optional: false },
    stepUp,
    problem: null,
    actions: {
        aiListening: '/app/people/p1/ai-listening',
        withdrawOptional: '/app/people/p1/consents/withdraw-optional',
        withdrawRequired: '/app/people/p1/consents/withdraw-required',
        agree: null,
        agreeOptional: null,
        dataRights: '/app/account/data-rights',
    },
};

/** After both withdrawals: nothing left to withdraw, AI listening off with tick 1. */
const withdrawn: ConsentsPageProps = {
    ...props,
    people: [{ ...me, url: '/app/people/p1/consents' }],
    records: page([]),
    aiListening: false,
    requiredGiven: false,
    optionalGiven: false,
    actions: {
        ...props.actions,
        withdrawOptional: null,
        withdrawRequired: null,
    },
};

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onFinish?: () => void;
};

function pageWith(problem: { code: string } | null): Page {
    return { props: { errors: {}, problem } } as unknown as Page;
}

function answerPost(index: number, run: (callbacks: Callbacks) => void) {
    const callbacks = (post.mock.calls[index]?.[2] ?? {}) as Callbacks;
    act(() => run(callbacks));
}

function visitOptions(index: number) {
    return (visit.mock.calls[index]?.[1] ?? {}) as Callbacks & {
        method?: string;
        data?: unknown;
    };
}

function card(name: string): HTMLElement {
    return screen.getByRole('region', { name });
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/people/p1/consents');
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(looks)('consents page, %s, %s', (locale, theme) => {
    it('has no axe violation, filled and after both withdrawals', async () => {
        wear(theme);

        const first = renderKit(<Consents {...props} />, { locale });

        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(<Consents {...withdrawn} />, { locale });

        await expectNoAxeViolations(second.container);
    });

    it('has no axe violation in the withdraw dialogs', async () => {
        wear(theme);

        const user = userEvent.setup();
        const words = messagesFor(locale);
        renderKit(<Consents {...props} />, { locale });

        await user.click(screen.getByRole('switch'));
        await expectNoAxeViolations(screen.getByRole('alertdialog'));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: words['accounts.consents.ai.keep_on'],
            }),
        );

        await user.click(
            screen.getByRole('button', {
                name: words['accounts.consents.required.withdraw'],
            }),
        );
        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('consents page', () => {
    it('has the title "Consent history", marks the consents tab and names the person', () => {
        renderKit(<Consents {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Consent history',
        );
        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Consent history');
        expect(
            screen.getByText(/What Rahima Begum agreed to, and when\./),
        ).toBeVisible();
    });

    it('lets a manager pick whose consent to see, each with its own page', () => {
        renderKit(<Consents {...props} />);

        const nav = screen.getByRole('navigation', { name: 'Whose consent' });
        const links = within(nav).getAllByRole('link');

        expect(links.map((link) => link.getAttribute('href'))).toEqual([
            '/app/people/p1/consents',
            '/app/people/p2/consents',
        ]);
        expect(
            within(nav).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Rahima Begum');
    });

    it('has no person list for someone who manages only themself', () => {
        renderKit(<Consents {...withdrawn} />);

        expect(
            screen.queryByRole('navigation', { name: 'Whose consent' }),
        ).toBeNull();
    });

    it('turning AI listening off says what stays the same, and sends nothing before the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...props} />);

        const toggle = screen.getByRole('switch', { name: 'AI listening' });

        expect(toggle).toBeChecked();
        await user.click(toggle);

        const dialog = screen.getByRole('alertdialog', {
            name: 'Withdraw AI listening',
        });

        expect(dialog).toHaveTextContent(
            'AI listening will be off for Rahima Begum. Calls, recordings and doctors stay the same. You can turn it back on here at any time.',
        );
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Keep it on' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(visit).not.toHaveBeenCalled();
    });

    it('turns AI listening off with a PUT, no second step asked by the page', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...props} />);

        await user.click(screen.getByRole('switch', { name: 'AI listening' }));

        const confirm = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Withdraw AI listening' },
        );

        await user.click(confirm);

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p1/ai-listening');
        expect(visitOptions(0).method).toBe('put');
        expect(visitOptions(0).data).toEqual({ enabled: false });

        // Saving: busy, and a second press sends nothing.
        expect(confirm).toHaveAttribute('aria-busy', 'true');
        await user.click(confirm);
        expect(visit).toHaveBeenCalledTimes(1);

        act(() => {
            visitOptions(0).onSuccess?.(pageWith(null));
            visitOptions(0).onFinish?.();
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('says AI listening is off and turns it back on after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...props} aiListening={false} />);

        expect(
            screen.getByText(
                'AI listening is off for Rahima Begum. Calls, recordings and doctors stay the same.',
            ),
        ).toBeVisible();

        const toggle = screen.getByRole('switch', { name: 'AI listening' });

        expect(toggle).not.toBeChecked();
        await user.click(toggle);

        const dialog = screen.getByRole('alertdialog', {
            name: 'Turn AI listening back on',
        });

        expect(dialog).toHaveTextContent(
            'The AI helper will listen during the calls of Rahima Begum again, to help the doctor write notes.',
        );
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', {
                name: 'Turn AI listening back on',
            }),
        );

        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p1/ai-listening');
        expect(visitOptions(0).method).toBe('put');
        expect(visitOptions(0).data).toEqual({ enabled: true });
    });

    it('cannot turn AI listening on while the required consent is withdrawn, and says why', () => {
        renderKit(<Consents {...withdrawn} />);

        expect(
            screen.getByRole('switch', { name: 'AI listening' }),
        ).toBeDisabled();
        expect(
            screen.getByText(
                'Agree to the required text first. Then AI listening can be turned on.',
            ),
        ).toBeVisible();
    });

    // Off, although the required text was given: a newer version waits. Only the server knows that.
    it('says why the server refused to turn AI listening on, next to the switch', async () => {
        const user = userEvent.setup();
        const refusal =
            'This person needs to accept the new terms first. Open their consent page.';
        const view = renderKit(<Consents {...props} aiListening={false} />);

        await user.click(screen.getByRole('switch', { name: 'AI listening' }));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Turn AI listening back on',
            }),
        );
        signedIn({ errors: { enabled: refusal } });
        act(() => {
            const answer = visitOptions(0) as Callbacks & {
                onError?: (errors: Record<string, string>) => void;
            };
            answer.onError?.({ enabled: refusal });
            answer.onFinish?.();
        });
        view.rerender(<Consents {...props} aiListening={false} />);

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            within(
                screen.getByRole('region', { name: 'AI listening' }),
            ).getByText(refusal),
        ).toBeVisible();
        expect(screen.getByRole('switch')).not.toBeChecked();
    });

    it('has the way to the optional text while it can be given, and only then', () => {
        const view = renderKit(
            <Consents
                {...props}
                optionalGiven={false}
                actions={{
                    ...props.actions,
                    withdrawOptional: null,
                    agreeOptional: '/app/people/p1/consents/optional',
                }}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Read the text and agree' }),
        ).toHaveAttribute('href', '/app/people/p1/consents/optional');

        view.rerender(<Consents {...props} />);
        expect(
            screen.queryByRole('link', { name: 'Read the text and agree' }),
        ).toBeNull();
    });

    it('says not given for a consent that was never given, not withdrawn', () => {
        renderKit(
            <Consents
                {...props}
                optionalGiven={false}
                neverGiven={{ required: false, optional: true }}
                actions={{ ...props.actions, withdrawOptional: null }}
            />,
        );

        const [, optional] = within(card('Agreements')).getAllByRole(
            'listitem',
        );

        expect(within(optional).getByText('Not given')).toBeVisible();
        expect(within(optional).queryByText('Withdrawn')).toBeNull();
    });

    it('shows the two agreements with their state in words', () => {
        renderKit(<Consents {...props} />);

        const rows = within(card('Agreements')).getAllByRole('listitem');

        expect(rows).toHaveLength(2);
        // AI listening has its own card and may be off while this says "Given".
        expect(rows[0]).toHaveTextContent('Terms and privacy (required)');
        expect(rows[0]).not.toHaveTextContent('AI listening');
        expect(within(rows[0]).getByText('Given')).toBeVisible();
        expect(rows[1]).toHaveTextContent(
            'Offers and making the service better (optional)',
        );
        expect(within(rows[1]).getByText('Given')).toBeVisible();
    });

    it('withdraws the optional consent after a confirm that says what stops', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Withdraw optional consent' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Withdraw optional consent',
        });

        expect(dialog).toHaveTextContent(
            'We stop sending offers to Rahima Begum and stop using this data to make the service better. Care stays the same.',
        );
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', {
                name: 'Withdraw optional consent',
            }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(
            '/app/people/p1/consents/withdraw-optional',
        );
        expect(post.mock.calls[0]?.[1]).toEqual({});
    });

    it('withdrawing the required consent says plainly that it asks to close and delete the account', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Withdraw required consent' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Withdraw the required consent for Rahima Begum?',
        });

        expect(dialog).toHaveTextContent(
            'This asks us to close and delete your account.',
        );
        expect(dialog).toHaveTextContent(
            'You will be asked to agree again or be signed out. You can still download your data and cancel the request.',
        );
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Keep my consent' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('withdraws the required consent with a POST, through the second step when the server asks', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Withdraw required consent' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Withdraw and ask for deletion',
            }),
        );

        expect(post.mock.calls[0]?.[0]).toBe(
            '/app/people/p1/consents/withdraw-required',
        );
        expect(post.mock.calls[0]?.[1]).toEqual({});
        answerPost(0, (callbacks) => {
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' }));
            callbacks.onFinish?.();
        });

        // Only the step-up dialog is open now.
        const dialog = await screen.findByRole('alertdialog');

        expect(dialog).toHaveTextContent(
            'You will not be asked again for 10 minutes.',
        );
        await user.type(dialog.querySelector('input')!, '482913');
        expect(post.mock.calls[1]?.[0]).toBe('/app/step-up');
        answerPost(1, (callbacks) => callbacks.onSuccess?.(pageWith(null)));

        expect(post.mock.calls[2]?.[0]).toBe(
            '/app/people/p1/consents/withdraw-required',
        );
    });

    it('offers no withdrawal that is already done, and says "Withdrawn"', () => {
        renderKit(<Consents {...withdrawn} />);

        const rows = within(card('Agreements')).getAllByRole('listitem');

        expect(within(rows[0]).getByText('Withdrawn')).toBeVisible();
        expect(within(rows[1]).getByText('Withdrawn')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Withdraw required consent' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Withdraw optional consent' }),
        ).toBeNull();
    });

    it('links to "My data rights"', () => {
        renderKit(<Consents {...props} />);

        expect(
            within(card('Agreements')).getByRole('link', {
                name: 'My data rights',
            }),
        ).toHaveAttribute('href', '/app/account/data-rights');
    });

    it('lists the history rows in the order the server sent', () => {
        renderKit(<Consents {...props} />);

        expect(
            within(card('History'))
                .getAllByRole('heading', { level: 3 })
                .map((heading) => heading.textContent),
        ).toEqual([
            'Terms and privacy (required)',
            'Offers and updates (optional)',
        ]);
    });

    it('"Read the text" opens the frozen text of that row', async () => {
        const user = userEvent.setup();
        const fetchMock = vi.fn<(url: string) => Promise<unknown>>(
            async () => ({
                ok: true,
                status: 200,
                json: async () => ({
                    title: 'Terms, privacy and recording',
                    body: ['We keep your records safe.'],
                }),
            }),
        );
        vi.stubGlobal('fetch', fetchMock);
        renderKit(<Consents {...props} />);

        await user.click(
            within(card('History')).getAllByRole('button', {
                name: 'Read the text',
            })[1],
        );

        const dialog = await screen.findByRole('dialog', {
            name: 'Terms, privacy and recording',
        });

        expect(
            within(dialog).getByText('We keep your records safe.'),
        ).toBeVisible();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/app/consent-texts/d2');
    });

    it('pages the history through the server', async () => {
        const user = userEvent.setup();
        renderKit(
            <Consents {...props} records={page([given, optionalRow], 1, 3)} />,
        );

        await user.click(screen.getByRole('button', { name: 'Next page' }));

        expect(get.mock.calls[0]?.[0]).toBe('/app/people/p1/consents');
        expect(get.mock.calls[0]?.[1]).toEqual({ page: 2 });
        expect(get.mock.calls[0]?.[2]).toMatchObject({ only: ['records'] });
    });

    it('says so when no consent is recorded', () => {
        renderKit(<Consents {...withdrawn} />);

        expect(
            screen.getByText('No consent has been recorded yet.'),
        ).toBeVisible();
    });

    it('shows the cool-off after a PIN reset and a refusal of the whole form', () => {
        signedIn(
            { errors: { form: 'This consent was already withdrawn.' } },
            '/app/people/p1/consents',
        );
        renderKit(
            <Consents
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
        expect(alerts).toContain('This consent was already withdrawn.');
    });

    it('speaks Bangla', () => {
        renderKit(<Consents {...props} />, { locale: 'bn' });

        const words = messagesFor('bn');

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            words['accounts.consents.title'],
        );
        expect(words['accounts.consents.title']).not.toBe(
            messagesFor('en')['accounts.consents.title'],
        );
        expect(screen.getByRole('switch', { name: 'এআই শোনা' })).toBeVisible();
    });
});
