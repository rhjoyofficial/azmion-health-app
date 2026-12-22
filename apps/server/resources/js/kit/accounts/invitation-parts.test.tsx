// Two small parts every invitation form shares (plan-WP-08 decisions 14 and 21):
// - the confirm of the number, once, before anything is sent ("Is this the right number? {phone}"),
//   which also says what will happen;
// - the invitation code, shown once on the page the send comes back to, to pass on by voice. It is
//   in the page only: never in the document title, a URL, a store or a copy of the props.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { IssuedCode, NumberConfirmDialog } from './invitation-parts';
import { looks, useBroughtIntoView, useLooks, wear } from '@/kit/test/accounts';

useLooks();

describe.each(looks)('invitation parts, %s, %s', (locale, theme) => {
    it('IssuedCode has no axe violation', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <IssuedCode code="481205" />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });

    it('NumberConfirmDialog has no axe violation', async () => {
        wear(theme);
        renderKit(
            <NumberConfirmDialog
                open
                onOpenChange={() => undefined}
                phone="+8801712345678"
                description="We send an invitation to this number."
                confirmLabel="Send invitation"
                onConfirm={() => undefined}
            />,
            { locale },
        );

        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('IssuedCode', () => {
    it('shows the code with its name and what to do with it', () => {
        renderKit(<IssuedCode code="481205" />);

        const box = screen.getByRole('status');

        expect(within(box).getByText('Invitation sent')).toBeVisible();
        expect(within(box).getByText('Invitation code')).toBeVisible();
        expect(within(box).getByText('481205')).toBeVisible();
        expect(
            within(box).getByText(
                'Tell this code to the person you invited. They type it to accept.',
            ),
        ).toBeVisible();
        expect(
            within(box).getByText(
                'The code is shown only now. Write it down or call them now.',
            ),
        ).toBeVisible();
    });

    it('keeps the code in Latin digits whatever the digit setting', () => {
        renderKit(<IssuedCode code="481205" />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(screen.getByText('481205')).toBeVisible();
    });

    it('keeps the code out of the title, the URL and every store', () => {
        const before = document.title;
        renderKit(<IssuedCode code="481205" />);

        expect(document.title).toBe(before);
        expect(window.location.href).not.toContain('481205');
        expect(
            JSON.stringify(Object.entries(window.localStorage)),
        ).not.toContain('481205');
        expect(
            JSON.stringify(Object.entries(window.sessionStorage)),
        ).not.toContain('481205');
        expect(document.cookie).not.toContain('481205');
    });

    it('shows nothing without a code', () => {
        const { container } = renderKit(<IssuedCode code={null} />);

        expect(container).toBeEmptyDOMElement();
    });
});

// The code is shown once and the button that sends stands a screen lower on a phone.
describe('IssuedCode, where the reader looks', () => {
    const seen = useBroughtIntoView();

    it('comes into view when the code arrives, and not again for the same code', () => {
        const view = renderKit(<IssuedCode code={null} />);

        expect(seen).toEqual([]);

        view.rerender(<IssuedCode code="481205" />);
        expect(seen).toHaveLength(1);
        expect(seen[0]).toContain('481205');

        view.rerender(<IssuedCode code="481205" />);
        expect(seen).toHaveLength(1);

        view.rerender(<IssuedCode code="730016" />);
        expect(seen).toHaveLength(2);
        expect(seen[1]).toContain('730016');
    });
});

describe('NumberConfirmDialog', () => {
    it('asks about the number as the form shows it and says what will happen', () => {
        renderKit(
            <NumberConfirmDialog
                open
                onOpenChange={() => undefined}
                phone="+8801712345678"
                description="We send an invitation to this number."
                confirmLabel="Send invitation"
                onConfirm={() => undefined}
            />,
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Is this the right number? +880 1712-345678',
        });

        expect(
            within(dialog).getByText('We send an invitation to this number.'),
        ).toBeVisible();
        expect(
            within(dialog).getByRole('button', { name: 'Change the number' }),
        ).toBeVisible();
    });

    it('confirms once and can go back to change the number', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        const onOpenChange = vi.fn();
        renderKit(
            <NumberConfirmDialog
                open
                onOpenChange={onOpenChange}
                phone="+8801712345678"
                description="We send an invitation to this number."
                confirmLabel="Send invitation"
                onConfirm={onConfirm}
            />,
        );

        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );
        expect(onConfirm).toHaveBeenCalledTimes(1);

        await user.click(
            screen.getByRole('button', { name: 'Change the number' }),
        );
        expect(onOpenChange).toHaveBeenCalledWith(false);
    });

    it('is closed until opened', () => {
        renderKit(
            <NumberConfirmDialog
                open={false}
                onOpenChange={() => undefined}
                phone="+8801712345678"
                description="We send an invitation to this number."
                confirmLabel="Send invitation"
                onConfirm={() => undefined}
            />,
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});
