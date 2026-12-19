// The freeze link page (plan-WP-07 decision 38, R12): opening the link freezes nothing; the button
// POSTs to the URL from the props. Done and invalid states, both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Freeze from './freeze';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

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
