// DC-01 doctor console sign-in: the quiet staff frame (brand, area name, language), no password,
// no "Forgot PIN?", tries left never shown (R3).
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignInPageProps } from '@/types/auth-pages';
import ConsoleSignIn from './sign-in';

const props: SignInPageProps = {
    surface: 'console',
    step: 'phone',
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    codeValidMinutes: 5,
    problem: null,
    devMessagesUrl: null,
    accounts: null,
    notice: null,
    actions: {
        sendCode: '/console/sign-in/code',
        verifyCode: '/console/sign-in/verify',
        changeNumber: '/console/sign-in/change',
        chooseAccount: null,
        forgotPin: null,
    },
};

beforeEach(() => setPageProps({}));

describe.each(['en', 'bn'] as const)('console sign-in, %s', (locale) => {
    it.each(['phone', 'code'] as const)(
        '%s step: no axe violation',
        async (step) => {
            const { container } = renderKit(
                <ConsoleSignIn
                    {...props}
                    step={step}
                    phoneMasked={step === 'code' ? '*******678' : null}
                />,
                { locale },
            );

            expect(screen.getByRole('banner')).toHaveTextContent(
                locale === 'en' ? 'Doctor console' : 'ডাক্তার কনসোল',
            );
            await expectNoAxeViolations(container);
        },
    );
});

describe('console sign-in', () => {
    it('has the console title, no password field and no Forgot PIN', () => {
        renderKit(<ConsoleSignIn {...props} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Sign in to the doctor console',
            }),
        ).toBeInTheDocument();
        expect(document.querySelector('input[type="password"]')).toBeNull();
        expect(screen.queryByText('Forgot PIN?')).toBeNull();
    });

    it('R3: a wrong code never shows the tries left here', () => {
        renderKit(
            <ConsoleSignIn
                {...props}
                step="code"
                phoneMasked="*******678"
                problem={{ code: 'code_invalid', triesLeft: 3 }}
            />,
        );

        // At the boxes and in the screen-reader alert.
        expect(
            screen.getAllByText('This code is wrong or has expired.'),
        ).toHaveLength(2);
        expect(screen.queryByText(/tries left/)).toBeNull();
    });
});
