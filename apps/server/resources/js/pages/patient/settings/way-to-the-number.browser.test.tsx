// What somebody reads whose number is gone or about to go (findings 61 and 62 of the walk of WP-26), in a real browser at 360 px with
// large text, in both languages: the way out on the sign-in and on Forgot PIN, and the request on the security page with its question.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, tooSmall } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import ForgotPin from '@/pages/patient/auth/forgot-pin';
import PatientSignIn from '@/pages/patient/auth/sign-in';
import type { ForgotPinPageProps, SignInPageProps } from '@/types/auth-pages';
import PatientSecurity from './security';
import { openMove, securityProps } from './security-fixtures';

const waits = {
    step: 'code',
    phoneMasked: '*******678',
    codeLength: 6,
    resendAfterSeconds: 45,
    manyAskForCodes: true,
    problem: null,
    devMessagesUrl: null,
} as const;
const signIn: SignInPageProps = {
    ...waits,
    surface: 'patient_web',
    codeValidMinutes: 5,
    accounts: null,
    notice: null,
    actions: {
        sendCode: '/app/sign-in/code',
        verifyCode: '/app/sign-in/verify',
        changeNumber: '/app/sign-in/change-number',
        chooseAccount: null,
        forgotPin: '/app/pin/forgot',
        lostNumber: '/app/lost-number',
    },
};
const forgot: ForgotPinPageProps = {
    ...waits,
    pinLength: 6,
    actions: {
        sendCode: '/app/pin/forgot/code',
        verifyCode: '/app/pin/forgot/verify',
        setPin: '/app/pin/forgot/pin',
        signIn: '/app/sign-in',
        lostNumber: '/app/lost-number',
    },
};
const asked: [string, () => ReactElement][] = [
    ['sign-in, number', () => <PatientSignIn {...signIn} step="phone" />],
    ['sign-in, code', () => <PatientSignIn {...signIn} />],
    ['forgot PIN, number', () => <ForgotPin {...forgot} step="phone" />],
    ['forgot PIN, code', () => <ForgotPin {...forgot} />],
];

describe.each(['bn', 'en'] as const)('on a small phone, %s', (locale) => {
    it.each(asked)('%s: the way fits and can be hit', async (_name, shown) => {
        await page.viewport(360, 800);
        await renderKitPage(shown(), { locale, largeText: true });

        const way = screen.getByRole('link', {
            name: w(locale, 'auth.lost_number'),
        });
        expectFits(360);
        expect(way.getBoundingClientRect().height).toBeGreaterThanOrEqual(44);
        expect(tooSmall()).toEqual([]);
    });

    it('the request on the security page and its question fit, and have no axe violation', async () => {
        await page.viewport(360, 800);
        await renderKitPage(
            <PatientSecurity {...securityProps} numberMove={openMove} />,
            {
                locale,
                largeText: true,
                url: '/app/settings/security',
                props: { auth: { user: { id: 'u1', name: '*******000' } } },
            },
        );
        expectFits(360);

        await userEvent.click(
            screen.getByRole('button', {
                name: w(locale, 'accounts.number_move.confirm'),
            }),
        );
        const question = await screen.findByRole('alertdialog');
        const box = question.getBoundingClientRect();
        expect(box.left).toBeGreaterThanOrEqual(0);
        expect(box.right).toBeLessThanOrEqual(360);
        expectFits(360);
        await expectNoAxeViolationsAll(question);

        // The real focus of a real browser: the window goes, and the words that say what happened have it, in sight.
        // oxlint-disable-next-line typescript/unbound-method
        const post = vi.mocked(router.post);
        post.mockClear();
        await userEvent.click(
            screen.getByRole('button', {
                name: w(locale, 'accounts.number_move.ask_stop'),
            }),
        );
        act(() => {
            const callbacks = post.mock.calls[0]![2] as unknown as {
                onError: (errors: Record<string, string>) => void;
                onFinish: () => void;
            };
            callbacks.onError({ form: 'It is already finished.' });
            callbacks.onFinish();
        });
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();
        // Not the page itself: its text holds every word.
        expect(document.activeElement).not.toBe(document.body);
        expect(document.activeElement?.textContent).toContain(
            'It is already finished.',
        );
        const news = document.activeElement!.getBoundingClientRect();
        expect(news.top).toBeGreaterThanOrEqual(0);
        expect(news.bottom).toBeLessThanOrEqual(window.innerHeight);
    });
});
