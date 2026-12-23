// The old-number objection link (plan-WP-08 decision 37, "The owner is told at once and can
// object"): opening the link from the SMS changes nothing; "This was not me" POSTs to the URL from
// the props and stops the move. It says first what will happen. Done and invalid states.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { NumberMoveObjectPageProps } from '@/types/accounts-pages';
import NumberMoveObject from './number-move-object';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const confirm: NumberMoveObjectPageProps = {
    state: 'confirm',
    returns: false,
    actions: { confirm: '/phone-move/object/abc', home: '/' },
};

const closed = { confirm: null, home: '/' };

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(looks)('number move objection, %s, %s', (locale, theme) => {
    it.each(['confirm', 'done', 'moved', 'invalid'] as const)(
        '%s: one h1, no axe violation',
        async (state) => {
            wear(theme);

            const { container } = renderKit(
                <NumberMoveObject
                    state={state}
                    returns={false}
                    actions={state === 'confirm' ? confirm.actions : closed}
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

describe('number move objection', () => {
    it('says what was asked and what the button will do, before anything is sent', () => {
        renderKit(<NumberMoveObject {...confirm} />);

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Did you ask to move your account?',
        );
        expect(
            screen.getByText(
                'Someone asked to move your account to a new phone number.',
            ),
        ).toBeVisible();
        expect(
            screen.getByText(
                'The request is stopped. Your account stays on this number.',
            ),
        ).toBeVisible();
        expect(screen.getByText('Our support team is told.')).toBeVisible();
        expect(
            screen.getByText(
                'Your account is not locked. You can keep using it.',
            ),
        ).toBeVisible();
    });

    it('"This was not me" POSTs to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<NumberMoveObject {...confirm} />);

        await user.click(
            screen.getByRole('button', { name: 'This was not me' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/phone-move/object/abc',
            {},
            expect.any(Object),
        );
    });

    it('saving: the button is busy and a second press sends nothing', async () => {
        const user = userEvent.setup();
        renderKit(<NumberMoveObject {...confirm} />);

        const button = screen.getByRole('button', { name: 'This was not me' });
        await user.click(button);

        const options = post.mock.calls[0]?.[2];
        act(() => {
            options?.onStart?.({} as never);
        });

        expect(button).toHaveAttribute('aria-busy', 'true');
        await user.click(button);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('offers the way home beside the button', () => {
        renderKit(<NumberMoveObject {...confirm} />);

        expect(
            screen.getByRole('link', { name: 'Go to the home page' }),
        ).toHaveAttribute('href', '/');
    });

    it('shows a refusal of the server, read out', () => {
        setPageProps({
            errors: { form: 'Too many tries. Try again later.' },
        });
        renderKit(<NumberMoveObject {...confirm} />);

        expect(
            screen
                .getByText('Too many tries. Try again later.')
                .closest('[role="alert"]'),
        ).not.toBeNull();
    });

    it('done: says the move was stopped and links home, with no button', () => {
        renderKit(
            <NumberMoveObject state="done" returns={false} actions={closed} />,
        );

        expect(screen.getByText('The request was stopped')).toBeVisible();
        expect(
            screen.getByText(
                'Your account stays on this number. Our support team has been told.',
            ),
        ).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Go to the home page' }),
        ).toHaveAttribute('href', '/');
        expect(
            screen.queryByRole('button', { name: /This was not me/ }),
        ).toBeNull();
    });

    // Support approved the move before the owner pressed: nothing is stopped here any more.
    it.each([
        [
            'en',
            'Your account has already moved to another number',
            'Open the newest text message on this phone to lock the account, or contact support.',
            'Go to the home page',
        ],
        [
            'bn',
            'আপনার অ্যাকাউন্ট ইতিমধ্যে অন্য একটি নম্বরে চলে গেছে',
            'অ্যাকাউন্টটি লক করতে এই ফোনে আসা সবচেয়ে নতুন এসএমএসটি খুলুন, অথবা সাপোর্টে যোগাযোগ করুন।',
            'হোম পাতায় যান',
        ],
    ] as const)(
        'moved, %s: says so and what still helps, with no button',
        (locale, title, body, home) => {
            renderKit(
                <NumberMoveObject
                    state="moved"
                    returns={false}
                    actions={closed}
                />,
                {
                    locale,
                },
            );

            expect(screen.getByText(title)).toBeVisible();
            expect(screen.getByText(body)).toBeVisible();
            // The header of the site has its own buttons.
            expect(
                within(screen.getByRole('main')).queryByRole('button'),
            ).toBeNull();
            expect(screen.getByRole('link', { name: home })).toHaveAttribute(
                'href',
                '/',
            );
        },
    );

    it('invalid: says the link does not work, with no button', () => {
        renderKit(
            <NumberMoveObject
                state="invalid"
                returns={false}
                actions={closed}
            />,
        );

        expect(screen.getByText('This link does not work')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: /This was not me/ }),
        ).toBeNull();
    });

    it('confirm without a URL is shown as a link that does not work', () => {
        renderKit(
            <NumberMoveObject
                state="confirm"
                returns={false}
                actions={closed}
            />,
        );

        expect(screen.getByText('This link does not work')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: /This was not me/ }),
        ).toBeNull();
    });
});
