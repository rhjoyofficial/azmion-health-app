// The open request to move the account to another number, on the security page of its owner (finding 62 of the walk of WP-26): when it
// was asked, the end of the new number, one press, one question, and then what happened.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import PatientSecurity from './security';
import { openMove, securityProps } from './security-fixtures';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/settings/security');
});

type Answer = {
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

/** The server answers the one write that was sent. */
function answer(how: (callbacks: Answer) => void): void {
    act(() => {
        const callbacks = post.mock.calls[0]![2] as unknown as Answer;
        how(callbacks);
        callbacks.onFinish?.();
    });
}

const moved = { ...securityProps, numberMove: openMove };

async function press(): Promise<void> {
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: 'This was not me' }));
    await user.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: 'Stop the request',
        }),
    );
}

describe.each(looks)('an open number move, %s, %s', (locale, theme) => {
    it('has no axe violation', async () => {
        wear(theme);
        const { container } = renderKit(<PatientSecurity {...moved} />, {
            locale,
        });

        expect(
            screen.getByRole('button', {
                name: locale === 'en' ? 'This was not me' : 'এটি আমি করিনি',
            }),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('an open number move', () => {
    it('says when it was asked and how the new number ends, before everything else on the page', () => {
        renderKit(<PatientSecurity {...moved} />);

        const card = screen.getByRole('region', {
            name: 'Someone asked to move your account to another number',
        });
        expect(card).toHaveTextContent('02/01/2027');
        expect(card).toHaveTextContent('678');
        expect(
            card.compareDocumentPosition(
                screen.getByRole('switch', { name: /Two-step sign-in/ }),
            ) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it('sends nothing on the press alone, and nothing when the person goes back', async () => {
        const user = userEvent.setup();
        renderKit(<PatientSecurity {...moved} />);

        await user.click(
            screen.getByRole('button', { name: 'This was not me' }),
        );
        const dialog = within(screen.getByRole('alertdialog'));
        expect(
            dialog.getByText(/Your account stays on this number/),
        ).toBeInTheDocument();
        await user.click(dialog.getByRole('button', { name: 'Go back' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('button', { name: 'This was not me' }),
        ).toHaveFocus();
    });

    it('sends one write to the address from the server and then says what happened', async () => {
        const { rerender } = renderKit(<PatientSecurity {...moved} />);

        await press();
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]![0]).toBe(openMove.objectUrl);

        rerender(<PatientSecurity {...moved} numberMove={null} />);
        answer((callbacks) =>
            callbacks.onSuccess?.({ props: { problem: null } }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'This was not me' }),
        ).toBeNull();
        expect(screen.getByText('The request was stopped')).toBeInTheDocument();
        // The button that had the focus is gone: what happened has it now, not the top of the page.
        expect(
            screen
                .getByText('The request was stopped')
                .closest('[tabindex="-1"]'),
        ).toHaveFocus();
    });

    it('says the words of a refusal, also when the request is gone from the page', async () => {
        const { rerender } = renderKit(<PatientSecurity {...moved} />);

        await press();
        rerender(<PatientSecurity {...moved} numberMove={null} />);
        answer((callbacks) =>
            callbacks.onError?.({ form: 'It is already finished.' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'It is already finished.',
        );
        expect(screen.queryByText('The request was stopped')).toBeNull();
        expect(
            screen
                .getByText('It is already finished.')
                .closest('[tabindex="-1"]'),
        ).toHaveFocus();
    });

    it.each([null, undefined])('shows nothing without one (%s)', (none) => {
        renderKit(<PatientSecurity {...securityProps} numberMove={none} />);

        expect(
            screen.queryByRole('button', { name: 'This was not me' }),
        ).toBeNull();
    });
});
