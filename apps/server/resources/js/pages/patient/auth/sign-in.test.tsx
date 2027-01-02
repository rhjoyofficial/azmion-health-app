// WB-14 patient sign-in page: the website frame, the shared sign-in screen, both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignInPageProps } from '@/types/auth-pages';
import PatientSignIn from './sign-in';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SignInPageProps = {
    surface: 'patient_web',
    step: 'phone',
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 60,
    codeValidMinutes: 5,
    problem: null,
    devMessagesUrl: null,
    accounts: null,
    notice: null,
    actions: {
        sendCode: '/app/sign-in/code',
        verifyCode: '/app/sign-in/verify',
        changeNumber: '/app/sign-in/change',
        chooseAccount: null,
        forgotPin: '/app/pin/forgot',
        lostNumber: '/app/lost-number',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('patient sign-in, %s', (locale) => {
    it('sits in the website frame with no axe violation', async () => {
        const { container } = renderKit(<PatientSignIn {...props} />, {
            locale,
        });

        expect(
            screen.getByRole('navigation', {
                name: locale === 'en' ? 'Website menu' : 'ওয়েবসাইট মেনু',
            }),
        ).toBeInTheDocument();
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en'
                ? 'Sign in or create an account'
                : 'সাইন ইন করুন বা অ্যাকাউন্ট খুলুন',
        );
        await expectNoAxeViolations(container);
    });
});

describe('patient sign-in', () => {
    it('sends the phone to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<PatientSignIn {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Phone number/ }),
            '01912 345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).toHaveBeenCalledWith(
            '/app/sign-in/code',
            { phone: '+8801912345678' },
            expect.any(Object),
        );
    });

    it('code step: no phone number in full anywhere on the page', () => {
        renderKit(
            <PatientSignIn {...props} step="code" phoneMasked="*******678" />,
        );

        expect(document.body).toHaveTextContent('*******678');
        expect(document.body.textContent).not.toMatch(/01\d{9}/);
    });
});

// Finding 61 of the walk of WP-26: whoever waits for a code on a dead SIM finds the way here, and not only at the first step.
describe('the way for somebody who lost the old number', () => {
    it.each([
        ['phone', 'en', 'I lost my old number'],
        ['code', 'en', 'I lost my old number'],
        ['phone', 'bn', 'আমার পুরনো নম্বর হারিয়ে গেছে'],
        ['code', 'bn', 'আমার পুরনো নম্বর হারিয়ে গেছে'],
    ] as const)('stands on the %s step, %s', (step, locale, name) => {
        renderKit(
            <PatientSignIn {...props} step={step} phoneMasked="*******678" />,
            { locale },
        );

        expect(screen.getByRole('link', { name })).toHaveAttribute(
            'href',
            '/app/lost-number',
        );
    });

    it('is not there when the server names none', () => {
        renderKit(
            <PatientSignIn
                {...props}
                actions={{ ...props.actions, lostNumber: null }}
            />,
        );

        expect(
            screen.queryByRole('link', { name: 'I lost my old number' }),
        ).toBeNull();
    });
});

// A tick that meets an ended session lands here (WP-12): 999 may not get lost on the way.
describe('999 on the way of somebody whose session has ended', () => {
    it.each([
        ['phone', null],
        ['phone', 'signed_out_idle'],
        ['code', null],
    ] as const)(
        'stands before the form, step %s, notice %s',
        (step, notice) => {
            renderKit(<PatientSignIn {...props} step={step} notice={notice} />);
            const main = screen.getByRole('main');
            const call = main.querySelector('a[href="tel:999"]');

            expect(call).not.toBeNull();
            expect(call).toHaveTextContent('Call 999');
            expect(
                call!.compareDocumentPosition(main.querySelector('form')!) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ).toBeTruthy();
        },
    );
});
