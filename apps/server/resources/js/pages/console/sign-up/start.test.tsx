// The public start of the doctor sign-up (plan-WP-11 decision 5): the number, the code, one answer
// for every number; closed when the setting says so. Both languages.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignUpStartPageProps } from '@/types/doctors-pages';
import SignUpStart from './start';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const phoneStep: SignUpStartPageProps = {
    isOpen: true,
    step: 'phone',
    documentsNeeded: [
        { bn: 'বিএমডিসি নিবন্ধন সনদ', en: 'BMDC registration certificate' },
        { bn: 'জাতীয় পরিচয়পত্র', en: 'National ID card' },
    ],
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/console/sign-up/code',
        verifyCode: '/console/sign-up/verify',
        signIn: '/console/sign-in',
    },
};
const codeStep: SignUpStartPageProps = {
    ...phoneStep,
    step: 'code',
    phoneMasked: '*******678',
};
const closed: SignUpStartPageProps = {
    ...phoneStep,
    isOpen: false,
    actions: { ...phoneStep.actions, sendCode: null, verifyCode: null },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('doctor sign-up start, %s', (locale) => {
    it.each([
        ['phone', phoneStep],
        ['code', codeStep],
        ['closed', closed],
    ] as const)('%s: no axe violation', async (_, props) => {
        const { container } = renderKit(<SignUpStart {...props} />, { locale });

        await expectNoAxeViolations(container);
    });
});

describe('doctor sign-up start', () => {
    it('names the papers to have at hand and sends the number', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpStart {...phoneStep} />);

        const papers = screen.getByRole('list', { name: 'Have these ready' });
        expect(
            within(papers)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['BMDC registration certificate', 'National ID card']);

        await user.type(
            screen.getByRole('textbox', { name: /Phone number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).toHaveBeenCalledWith(
            '/console/sign-up/code',
            { phone: '+8801712345678' },
            expect.anything(),
        );
    });

    it('says the same for every number after the send, with the way to the sign-in', () => {
        renderKit(<SignUpStart {...codeStep} />);

        const sent = screen.getByText(/If this number can apply here/);
        expect(sent).toHaveTextContent(
            'If this number can apply here, we sent a code: *******678',
        );
        expect(sent).toHaveAttribute('role', 'status');
        expect(
            screen.getByRole('link', { name: 'Already applied? Sign in' }),
        ).toHaveAttribute('href', '/console/sign-in');
    });

    it('sends the code alone, and asks for a new one', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpStart {...codeStep} />);

        await user.type(screen.getAllByRole('textbox')[0], '123456');
        expect(post).toHaveBeenCalledWith(
            '/console/sign-up/verify',
            { code: '123456' },
            expect.anything(),
        );

        await user.click(screen.getByRole('button', { name: 'Resend code' }));
        expect(post).toHaveBeenLastCalledWith(
            '/console/sign-up/code',
            { resend: true },
            expect.anything(),
        );
    });

    it('goes back to the number without a visit', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpStart {...codeStep} />);

        await user.click(screen.getByRole('button', { name: 'Change number' }));

        expect(
            screen.getByRole('textbox', { name: /Phone number/ }),
        ).toBeVisible();
        expect(post).not.toHaveBeenCalled();
    });

    it('shows a wrong code without a number of tries', () => {
        renderKit(
            <SignUpStart
                {...codeStep}
                problem={{ code: 'code_invalid', minutes: null, triesLeft: 2 }}
            />,
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This code is wrong or has expired.',
        );
        expect(screen.queryByText(/tries left/)).not.toBeInTheDocument();
    });

    it('says closed and shows no form', () => {
        renderKit(<SignUpStart {...closed} />);

        expect(
            screen.getByText('We take no new applications at the moment'),
        ).toBeVisible();
        expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
        expect(screen.queryByRole('list')).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Already applied? Sign in' }),
        ).toBeVisible();
    });
});
