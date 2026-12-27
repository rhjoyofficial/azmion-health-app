// AD-02 / DC-32 (plan-WP-07 decision 27, R28): the warning opens 120 seconds before the end, only
// "Stay signed in" calls the keepalive URL, a page visit restarts the clock, the end says "You were
// signed out". AuthWorkArea puts the surface layout, the menu and the dialog together.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SessionTimeoutProps } from '@/types/auth-pages';
import { SIGNED_OUT_EVENT, workWithoutVisit } from '@/lib/page-activity';
import { AuthWorkArea, SessionTimeoutDialog } from './session-timeout-dialog';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);

const session: SessionTimeoutProps = {
    idleMinutes: 30,
    warnBeforeSeconds: 120,
    keepaliveUrl: '/session/keepalive',
    signOutUrl: '/sign-out',
};

function advance(ms: number) {
    act(() => {
        vi.advanceTimersByTime(ms);
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({ shouldAdvanceTime: false });
    setPageProps({});
});

afterEach(() => {
    vi.useRealTimers();
});

describe('SessionTimeoutDialog', () => {
    it('is closed until 120 seconds before the end', () => {
        renderKit(<SessionTimeoutDialog {...session} />);

        advance(28 * 60_000 - 1000);
        expect(screen.queryByRole('dialog')).toBeNull();

        advance(1000);
        expect(screen.getByRole('dialog')).toHaveTextContent(
            'Your session ends in 2 minutes',
        );
    });

    it.each(['en', 'bn'] as const)(
        'counts down in seconds under a minute and has no axe violation (%s)',
        async (locale) => {
            renderKit(<SessionTimeoutDialog {...session} />, { locale });

            advance(29 * 60_000 + 30_000);
            expect(screen.getByRole('dialog')).toHaveTextContent(
                locale === 'en'
                    ? 'Your session ends in 30 seconds'
                    : '30 সেকেন্ডের মধ্যে আপনার সেশন শেষ হবে',
            );
            vi.useRealTimers();
            await expectNoAxeViolations(document.body);
        },
    );

    it('"Stay signed in" calls only the keepalive URL and closes the warning', () => {
        renderKit(<SessionTimeoutDialog {...session} />);

        advance(28 * 60_000);
        fireEvent.click(screen.getByRole('button', { name: 'Stay signed in' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/session/keepalive');
        expect(screen.queryByRole('dialog')).toBeNull();

        // The clock started again: no warning 27 minutes later.
        advance(27 * 60_000);
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('no keepalive is sent without the button (R28)', () => {
        renderKit(<SessionTimeoutDialog {...session} />);

        advance(29 * 60_000);
        expect(post).not.toHaveBeenCalled();
    });

    it('"Sign out" posts to the sign-out URL', () => {
        renderKit(<SessionTimeoutDialog {...session} />);

        advance(28 * 60_000);
        fireEvent.click(screen.getByRole('button', { name: 'Sign out' }));

        expect(post).toHaveBeenCalledWith('/sign-out');
    });

    it('a page visit restarts the clock', () => {
        renderKit(<SessionTimeoutDialog {...session} />);
        const navigate = on.mock.calls.find(
            ([name]) => name === 'navigate',
        )?.[1] as (() => void) | undefined;

        advance(20 * 60_000);
        act(() => navigate?.());
        advance(20 * 60_000);
        expect(screen.queryByRole('dialog')).toBeNull();
        advance(8 * 60_000);
        expect(screen.getByRole('dialog')).toBeInTheDocument();
    });

    // A film goes up in pieces; the server counts each of them as activity (IdleTimeout::counts).
    it('a page that says "dorodi:activity" restarts the clock and closes the warning, without a call', () => {
        const { unmount } = renderKit(<SessionTimeoutDialog {...session} />);

        advance(28 * 60_000);
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        act(() => {
            window.dispatchEvent(new Event('dorodi:activity'));
        });
        expect(screen.queryByRole('dialog')).toBeNull();
        advance(27 * 60_000);
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();

        unmount();
        expect(() =>
            window.dispatchEvent(new Event('dorodi:activity')),
        ).not.toThrow();
    });

    it('activity does not bring back a session that has ended', () => {
        renderKit(<SessionTimeoutDialog {...session} />);

        advance(30 * 60_000);
        act(() => {
            window.dispatchEvent(new Event('dorodi:activity'));
        });
        expect(
            screen.getByRole('heading', { name: 'You were signed out' }),
        ).toBeInTheDocument();
    });

    it('at the end says "You were signed out" and offers to sign in again', () => {
        renderKit(<SessionTimeoutDialog {...session} />);

        advance(30 * 60_000);
        expect(
            screen.getByRole('heading', { name: 'You were signed out' }),
        ).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Sign in again' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(post).not.toHaveBeenCalled();
    });
});

// The server decides the end: a film on its way or another tab can have kept the session, and a page left alone must not.
describe('the end of a session', () => {
    const over = vi.fn();
    const ask = vi.fn<typeof fetch>();
    const answers = (secondsLeft: number) =>
        ask.mockImplementation(() =>
            Promise.resolve(Response.json({ secondsLeft })),
        );
    const advanceAsync = (ms: number) =>
        act(async () => {
            await vi.advanceTimersByTimeAsync(ms);
        });

    beforeEach(() => {
        ask.mockReset();
        vi.stubGlobal('fetch', ask);
        window.addEventListener(SIGNED_OUT_EVENT, over);
        setPageProps({ auth: { user: { id: 'u1', name: 'Sadia Islam' } } });
        fireEvent.keyDown(document.body);
    });

    afterEach(() => {
        window.removeEventListener(SIGNED_OUT_EVENT, over);
        vi.unstubAllGlobals();
    });

    it('asks the server once, without being activity itself, and tells the page that it is over', async () => {
        answers(0);
        renderKit(<SessionTimeoutDialog {...session} />);

        await advanceAsync(30 * 60_000 - 1);
        expect(ask).not.toHaveBeenCalled();
        await advanceAsync(1);

        expect(ask).toHaveBeenCalledTimes(1);
        const [url, init] = ask.mock.calls[0]!;
        expect(url).toBe('/session/keepalive');
        expect(init).toMatchObject({
            method: 'POST',
            headers: { 'X-Dorodi-Poll': '1' },
            body: JSON.stringify({ user: 'u1' }),
        });
        expect(over).toHaveBeenCalledTimes(1);
        expect(
            screen.getByRole('heading', { name: 'You were signed out' }),
        ).toBeInTheDocument();
        await advanceAsync(60 * 60_000);
        expect(ask).toHaveBeenCalledTimes(1);
    });

    it.each([
        ['the sign-in page', () => Promise.resolve(new Response('<html>'))],
        [
            'an old token',
            () => Promise.resolve(new Response('{}', { status: 419 })),
        ],
        ['no line', () => Promise.reject(new TypeError('no line'))],
    ])('%s as the answer is the end', async (_name, answer) => {
        ask.mockImplementation(answer);
        renderKit(<SessionTimeoutDialog {...session} />);

        await advanceAsync(30 * 60_000);
        expect(over).toHaveBeenCalledTimes(1);
    });

    it('goes on with the seconds the server still has, because another tab was used', async () => {
        answers(10 * 60);
        renderKit(<SessionTimeoutDialog {...session} />);

        await advanceAsync(30 * 60_000);
        expect(over).not.toHaveBeenCalled();
        expect(screen.queryByRole('dialog')).toBeNull();

        await advanceAsync(8 * 60_000);
        expect(screen.getByRole('dialog')).toHaveTextContent(
            'Your session ends in 2 minutes',
        );
        answers(0);
        await advanceAsync(2 * 60_000);
        expect(over).toHaveBeenCalledTimes(1);
    });

    it('a film on its way holds a page that nobody touches for an hour, then the warning and the end come', async () => {
        answers(0);
        renderKit(<SessionTimeoutDialog {...session} />);
        const piece = setInterval(() => workWithoutVisit().taken(), 60_000);

        // The last piece that counted was in minute 59.
        await advanceAsync((59 + 28) * 60_000 - 1000);
        expect(screen.queryByRole('dialog')).toBeNull();
        await advanceAsync(1000);
        expect(screen.getByRole('dialog')).toHaveTextContent('Your session');
        await advanceAsync(2 * 60_000);
        clearInterval(piece);
        expect(over).toHaveBeenCalledTimes(1);
    });

    it('one press on "Stay signed in" is a touch: the film holds the page again', async () => {
        renderKit(<SessionTimeoutDialog {...session} />);
        const piece = setInterval(() => workWithoutVisit().taken(), 60_000);

        await advanceAsync(88 * 60_000);
        const stay = screen.getByRole('button', { name: 'Stay signed in' });
        fireEvent.pointerDown(stay);
        fireEvent.click(stay);
        expect(post.mock.calls[0]?.[0]).toBe('/session/keepalive');
        // The visit keeps the page as it is, and with it the film on its way.
        expect(post.mock.calls[0]?.[2]).toMatchObject({ preserveState: true });

        await advanceAsync(80 * 60_000);
        clearInterval(piece);
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(ask).not.toHaveBeenCalled();
    });
});

describe('AuthWorkArea', () => {
    function shared(extra: Record<string, unknown> = {}) {
        setPageProps(
            {
                auth: {
                    user: { id: 'u1', name: 'Sadia Islam' },
                    // The admin menu is the registry (kit/navigation/admin-nav.ts): an item shows
                    // only to a person who holds its permission key.
                    permissions: [
                        'foundation.menus.read_own',
                        'accounts.security.manage_own',
                    ],
                },
                sidebar: 'expanded',
                sampleMode: false,
                ...extra,
            },
            '/console/settings/security',
        );
    }

    it.each([
        ['patient_web', 'My health'],
        ['console', 'Doctor console'],
        ['admin', 'Admin panel'],
    ] as const)(
        '%s: the work-area layout with the title as h1',
        async (surface, area) => {
            vi.useRealTimers();
            shared();
            const { container } = renderKit(
                <AuthWorkArea
                    surface={surface}
                    title="Security"
                    activeKey="security"
                >
                    <p>Body</p>
                </AuthWorkArea>,
            );

            expect(
                screen.getByRole('heading', { level: 1, name: 'Security' }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('region', { name: area }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', { name: 'Security' }),
            ).toHaveAttribute('aria-current', 'page');
            expect(screen.getByRole('main')).toHaveTextContent('Body');
            await expectNoAxeViolations(container);
        },
    );

    it('carries the timeout dialog when the server shares sessionTimeout', () => {
        shared({ sessionTimeout: { ...session, idleMinutes: 3 } });
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
        );

        advance(60_000);
        expect(screen.getByRole('dialog')).toHaveTextContent(
            'Your session ends in 2 minutes',
        );
    });
});
