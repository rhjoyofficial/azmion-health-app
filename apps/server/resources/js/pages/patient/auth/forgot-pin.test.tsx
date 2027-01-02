// WB-17 forgot PIN (FR-ACC-12): phone, code, new PIN (other devices signed out), done. Every POST
// goes to the URL from the props. Both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { ForgotPinPageProps } from '@/types/auth-pages';
import ForgotPin from './forgot-pin';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: ForgotPinPageProps = {
    step: 'phone',
    phoneMasked: null,
    codeLength: 6,
    pinLength: 6,
    resendAfterSeconds: 0,
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/app/pin/forgot/code',
        verifyCode: '/app/pin/forgot/verify',
        setPin: '/app/pin/forgot/pin',
        signIn: '/app/sign-in',
        lostNumber: '/app/lost-number',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('forgot PIN, %s', (locale) => {
    it.each(['phone', 'code', 'new_pin', 'done'] as const)(
        '%s step: no axe violation',
        async (step) => {
            const { container } = renderKit(
                <ForgotPin
                    {...props}
                    step={step}
                    phoneMasked={step === 'phone' ? null : '*******678'}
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

describe('forgot PIN', () => {
    it.each([
        ['phone', true],
        ['code', true],
        ['new_pin', false],
        ['done', false],
    ] as const)(
        '%s step: the way for a lost number is there (%s), as long as a code is needed',
        (step, there) => {
            renderKit(
                <ForgotPin {...props} step={step} phoneMasked="*******678" />,
            );

            expect(
                screen
                    .queryAllByRole('link', { name: 'I lost my old number' })
                    .map((link) => link.getAttribute('href')),
            ).toEqual(there ? ['/app/lost-number'] : []);
        },
    );

    it('phone step sends the number', async () => {
        const user = userEvent.setup();
        renderKit(<ForgotPin {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Phone number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).toHaveBeenCalledWith(
            '/app/pin/forgot/code',
            { phone: '+8801712345678' },
            expect.any(Object),
        );
    });

    it('code step sends the code and has no change-number button', async () => {
        const user = userEvent.setup();
        renderKit(
            <ForgotPin {...props} step="code" phoneMasked="*******678" />,
        );

        expect(
            screen.queryByRole('button', { name: 'Change number' }),
        ).toBeNull();
        await user.type(
            screen.getByRole('textbox', { name: /Enter the 6-digit code/ }),
            '135790',
        );

        expect(post).toHaveBeenCalledWith(
            '/app/pin/forgot/verify',
            { code: '135790' },
            expect.any(Object),
        );
    });

    it('new PIN step says other devices sign out and sends the PIN twice', async () => {
        const user = userEvent.setup();
        renderKit(
            <ForgotPin {...props} step="new_pin" phoneMasked="*******678" />,
        );

        expect(
            screen.getByText('Your other devices will be signed out.'),
        ).toBeInTheDocument();
        await user.type(
            screen.getByLabelText(/New 6-digit PIN/, { selector: 'input' }),
            '582017',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '582017',
        );
        await user.click(screen.getByRole('button', { name: 'Save PIN' }));

        expect(post).toHaveBeenCalledWith(
            '/app/pin/forgot/pin',
            { pin: '582017', pin_confirmation: '582017' },
            expect.any(Object),
        );
    });

    it('done step links to sign in', () => {
        renderKit(
            <ForgotPin {...props} step="done" phoneMasked="*******678" />,
        );

        expect(screen.getByText('Your PIN is changed')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute(
            'href',
            '/app/sign-in',
        );
    });

    it('tells whoever is sent here by the sign-in what happens, not that something went wrong', () => {
        renderKit(
            <ForgotPin
                {...props}
                problem={{ code: 'pin_reset_required', minutes: null }}
            />,
        );

        expect(
            screen.getByText(
                'Your old PIN does not count any more. Make a new one: we send one more code to your phone.',
            ),
        ).toBeVisible();
        expect(screen.queryByText(/Error:/)).toBeNull();
        expect(screen.queryByRole('alert')).toBeNull();
    });
});
