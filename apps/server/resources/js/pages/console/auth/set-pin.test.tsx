// Console set-PIN gate (plan-WP-07 decisions 10, 23, R7), both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SetPinPageProps } from '@/types/auth-pages';
import ConsoleSetPin from './set-pin';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SetPinPageProps = {
    surface: 'console',
    pinLength: 6,
    problem: null,
    actions: {
        submit: '/console/sign-in/gates/pin',
        cancel: '/console/sign-in/cancel',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('console set PIN, %s', (locale) => {
    it('has no axe violation, also with a server problem', async () => {
        const { container } = renderKit(
            <ConsoleSetPin {...props} problem={{ code: 'pin_too_easy' }} />,
            { locale },
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Set a 6-digit PIN' : '6 সংখ্যার পিন সেট করুন',
        );
        await expectNoAxeViolations(container);
    });
});

describe('console set PIN', () => {
    it('posts the PIN twice to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<ConsoleSetPin {...props} />);

        await user.type(
            screen.getByLabelText(/Set a 6-digit PIN/, { selector: 'input' }),
            '582017',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '582017',
        );
        await user.click(screen.getByRole('button', { name: 'Save PIN' }));

        expect(post).toHaveBeenCalledWith(
            '/console/sign-in/gates/pin',
            { pin: '582017', pin_confirmation: '582017' },
            expect.any(Object),
        );
    });

    it('a short PIN is refused before sending', async () => {
        const user = userEvent.setup();
        renderKit(<ConsoleSetPin {...props} />);

        await user.type(
            screen.getByLabelText(/Set a 6-digit PIN/, { selector: 'input' }),
            '58',
        );
        await user.click(screen.getByRole('button', { name: 'Save PIN' }));

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'The PIN is exactly 6 digits.',
        );
    });
});
