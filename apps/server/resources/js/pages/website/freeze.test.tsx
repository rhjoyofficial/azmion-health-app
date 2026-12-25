// The freeze link page (plan-WP-07 decision 38, R12): opening the link freezes nothing; the button
// POSTs to the URL from the props. Done and invalid states, both languages.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Freeze from './freeze';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

type Options = NonNullable<Parameters<typeof router.post>[2]>;

const actions = { confirm: '/freeze/abc', home: '/' };

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('freeze page, %s', (locale) => {
    it.each(['confirm', 'done', 'invalid'] as const)(
        '%s: one h1, no axe violation',
        async (state) => {
            const { container } = renderKit(
                <Freeze
                    state={state}
                    actions={
                        state === 'confirm'
                            ? actions
                            : { confirm: null, home: '/' }
                    }
                />,
                { locale },
            );

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            await expectNoAxeViolations(container);
        },
    );
});

describe('freeze page', () => {
    it('R12: rendering sends nothing; the button POSTs to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<Freeze state="confirm" actions={actions} />);

        expect(post).not.toHaveBeenCalled();
        await user.click(
            screen.getByRole('button', { name: 'Freeze my account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/freeze/abc',
            {},
            expect.any(Object),
        );
    });

    // The phone is lost and somebody else may hold the number: silence costs most here.
    it.each([
        ['a dead line', (o: Options) => o.onNetworkError?.(new Error('x'))],
        [
            'a fault of the server',
            (o: Options) => o.onHttpException?.({ status: 504 } as never),
        ],
    ])('says that nobody knows yet after %s', async (_name, how) => {
        const user = userEvent.setup();
        renderKit(<Freeze state="confirm" actions={actions} />);
        const confirm = () =>
            screen.getByRole('button', { name: 'Freeze my account' });
        await user.click(confirm());
        const options = post.mock.lastCall![2]!;
        act(() => {
            options.onStart?.({} as never);
            // The page says it itself: Inertia fires no event for all.
            expect(how(options)).toBe(false);
            options.onFinish?.({} as never);
        });

        const alert = screen.getByRole('alert');
        expect(alert).toHaveTextContent(
            'We do not know yet whether your account is frozen',
        );
        expect(alert).toHaveTextContent('Press the button once more.');
        expect(alert).toHaveTextContent('contact support');
        expect(confirm()).toBeEnabled();

        await user.click(confirm());
        act(() => post.mock.lastCall![2]!.onStart?.({} as never));
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('leaves a used-up limit to its own words', async () => {
        const user = userEvent.setup();
        renderKit(<Freeze state="confirm" actions={actions} />);
        await user.click(
            screen.getByRole('button', { name: 'Freeze my account' }),
        );
        const { onHttpException } = post.mock.lastCall![2]!;

        expect(onHttpException?.({ status: 429 } as never)).not.toBe(false);
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('done: says the account is frozen and links home', () => {
        renderKit(
            <Freeze state="done" actions={{ confirm: null, home: '/' }} />,
        );

        expect(screen.getByText('Your account is frozen')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Go to the home page' }),
        ).toHaveAttribute('href', '/');
    });

    it('invalid: no freeze button', () => {
        renderKit(
            <Freeze state="invalid" actions={{ confirm: null, home: '/' }} />,
        );

        expect(screen.getByText('This link does not work')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Freeze my account' }),
        ).toBeNull();
    });
});
