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
