// The objection link of a way back (plan-WP-08 decision 37, the way back, point 4), before the press
// and after the decision. The press stops nothing here: support writes down that this side says the
// account is theirs, checks both sides and calls both numbers. So the page may not promise "the
// request is stopped", "stays on this number" or "not locked" (the account of a way back IS locked),
// and after the decision no later text message can lock the account.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import NumberMoveObject from './number-move-object';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const asked = (
    <NumberMoveObject
        state="confirm"
        returns
        actions={{ confirm: '/phone-move/object/abc', home: '/' }}
    />
);
const gone = (
    <NumberMoveObject
        state="moved"
        returns
        actions={{ confirm: null, home: '/' }}
    />
);

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(looks)('way back, %s, %s', (locale, theme) => {
    it.each([
        ['confirm', asked],
        ['moved', gone],
    ] as const)('%s: one h1, no axe violation', async (_, page) => {
        wear(theme);

        const { container } = renderKit(page, { locale });

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        await expectNoAxeViolations(container);
    });
});

describe('way back, before the press', () => {
    it.each([
        [
            'en',
            'Is this account yours?',
            [
                'Someone asks to move this account back to a number it had before.',
                'If the account is yours, press the button. This is what happens:',
                'We write down that you say the account is yours.',
                'Support checks what both sides say and calls both numbers before anything changes.',
                'The request is not stopped by this. Keep this phone switched on and answer our call.',
                'If you asked for this yourself, or the account is not yours, do nothing and close this page.',
            ],
            'This account is mine',
        ],
        [
            'bn',
            'এই অ্যাকাউন্টটি কি আপনার?',
            [
                'কেউ এই অ্যাকাউন্টটি এর আগের একটি নম্বরে ফেরত নিতে চাইছেন।',
                'অ্যাকাউন্টটি আপনার হলে বোতামটি চাপুন। তখন যা হবে:',
                'আপনি বলছেন অ্যাকাউন্টটি আপনার, আমরা তা লিখে রাখব।',
                'কিছু বদলানোর আগে সাপোর্ট টিম দুই পক্ষের কথা যাচাই করবে এবং দুই নম্বরেই ফোন করবে।',
                'এতে অনুরোধটি বন্ধ হবে না। এই ফোনটি চালু রাখুন এবং আমাদের ফোন ধরুন।',
                'আপনি নিজে অনুরোধ করে থাকলে বা অ্যাকাউন্টটি আপনার না হলে কিছু করতে হবে না, এই পাতাটি বন্ধ করুন।',
            ],
            'অ্যাকাউন্টটি আমার',
        ],
    ] as const)(
        '%s: says what really happens, and sends nothing by itself',
        (locale, title, lines, button) => {
            renderKit(asked, { locale });

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                title,
            );
            for (const line of lines) {
                expect(screen.getByText(line)).toBeVisible();
            }
            expect(screen.getByRole('button', { name: button })).toBeVisible();
            expect(post).not.toHaveBeenCalled();
        },
    );

    it('promises nothing that is untrue for a way back', () => {
        renderKit(asked);

        const main = within(screen.getByRole('main'));
        expect(main.queryByText(/request is stopped/i)).toBeNull();
        expect(main.queryByText(/stays on this number/i)).toBeNull();
        expect(main.queryByText(/not locked|keep using it/i)).toBeNull();
        expect(
            main.queryByRole('button', { name: 'This was not me' }),
        ).toBeNull();
    });

    it('the button POSTs to the URL from the props, once', async () => {
        const user = userEvent.setup();
        renderKit(asked);

        await user.click(
            screen.getByRole('button', { name: 'This account is mine' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/phone-move/object/abc',
            {},
            expect.any(Object),
        );
    });
});

describe('way back, after the account went back', () => {
    it.each([
        [
            'en',
            'The account went back to its earlier number',
            'If you have a question, contact support.',
        ],
        [
            'bn',
            'অ্যাকাউন্টটি আগের নম্বরে ফিরে গেছে',
            'কোনো প্রশ্ন থাকলে সাপোর্টে যোগাযোগ করুন।',
        ],
    ] as const)(
        '%s: says so, and sends nobody to a text message that has no link',
        (locale, title, body) => {
            renderKit(gone, { locale });

            expect(screen.getByText(title)).toBeVisible();
            expect(screen.getByText(body)).toBeVisible();
            expect(screen.queryByText(/newest text message|এসএমএস/)).toBeNull();
            expect(
                within(screen.getByRole('main')).queryByRole('button'),
            ).toBeNull();
        },
    );
});
