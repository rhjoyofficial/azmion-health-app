// The page of one number move after the review RW8E2: the check note is as long as the server wants
// it and a refusal of it stands at the field (L2), the words say what the server really does
// (L3 every device is signed out, L4 the page is loaded again after the waiting time, L5 a link
// lives a few minutes), the step-up dialog is on the page (guard M19) and the server alone says
// when the approver may approve (guard M31).
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import {
    STEP_UP,
    askStepUp,
    confirmWithReason,
    expectStepUpDialog,
    fillCheck,
    pendingMove,
    refuse,
    verifiedMove,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import PhoneMove from './phone-move';

const note = () => screen.getByRole('textbox', { name: /^Check note/ });
const check = () => screen.getByRole('button', { name: 'Mark as checked' });

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-22T09:00:00+06:00'),
    });
    setAdminPage('/admin/phone-moves/m1', {
        permissions: ['accounts.phone_move.approve'],
        stepUp: STEP_UP,
    });
});

afterEach(() => {
    vi.useRealTimers();
});

describe('the check note', () => {
    it('under 10 characters is stopped at the field, which says so before', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        expect(note()).toHaveAccessibleDescription(/At least 10 characters/);
        await user.type(note(), 'looks ok');
        await user.click(check());

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(note()).toHaveAccessibleDescription(
            /Write at least 10 characters about what you checked\./,
        );
    });

    it('the refusal of the server about it stands at the field, and the note is kept', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        await fillCheck(
            user,
            'Nobody answered',
            'Video call done, the face matches',
        );
        await user.click(check());
        await confirmWithReason(user, 'Mark as checked');
        refuse('post', { note: 'Write the note again.' });

        expect(note()).toHaveAccessibleDescription(/Write the note again\./);
        expect(note()).toHaveValue('Video call done, the face matches');
        expect(screen.getAllByText('Write the note again.')).toHaveLength(1);
    });
});

describe('the words of a number move', () => {
    it.each([
        ['en', 'Approve the move', /Every device is signed out/],
        ['bn', 'স্থানান্তরের অনুমোদন দিন', /সব ডিভাইস থেকে সাইন আউট/],
    ] as const)(
        'the approval says that every device is signed out, %s',
        async (locale, button, words) => {
            const user = userEvent.setup();
            renderKit(<PhoneMove {...verifiedMove} />, { locale });

            await user.click(screen.getByRole('button', { name: button }));

            expect(
                within(screen.getByRole('alertdialog')).getByText(words),
            ).toBeInTheDocument();
        },
    );

    it('while the approver waits, the page says from when and to load it again', () => {
        // The server sends no address yet, whatever this clock says (it is after the time already).
        renderKit(
            <PhoneMove
                {...verifiedMove}
                actions={{ ...verifiedMove.actions, approve: null }}
            />,
        );

        expect(
            screen.getByText(
                'Can be approved from 21/12/2026 10:00 am. The owner has until then to stop the move.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText('Load this page again after that time.'),
        ).toBeInTheDocument();
    });

    it('a link to a picture says that it lives a few minutes', () => {
        const { unmount } = renderKit(<PhoneMove {...pendingMove} />);

        expect(
            screen.getByText(
                'A link works for a few minutes. If it does not open, load this page again.',
            ),
        ).toBeInTheDocument();
        unmount();

        renderKit(
            <PhoneMove
                {...pendingMove}
                move={{ ...pendingMove.move, evidence: [] }}
            />,
        );
        expect(screen.queryByText(/A link works/)).toBeNull();
    });
});

it('the approval can be finished: the page opens the step-up dialog', async () => {
    const user = userEvent.setup();
    renderKit(<PhoneMove {...verifiedMove} />);

    await user.click(screen.getByRole('button', { name: 'Approve the move' }));
    await confirmWithReason(user, 'Approve the move');
    askStepUp('post');

    expectStepUpDialog();
});

describe('a move that only an admin can approve', () => {
    const disputed = {
        ...verifiedMove,
        actions: { ...verifiedMove.actions, approve: null },
    };
    const move = { ...verifiedMove.move, needsAdmin: true, otherClaims: 1 };
    const reload = 'Is that you, and is there no button? Load this page again.';

    it('tells somebody else who can, and nothing about a button', () => {
        renderKit(
            <PhoneMove
                {...disputed}
                move={{ ...move, viewerMayApprove: false }}
            />,
        );

        expect(
            screen.getByText(/^Only an admin can approve this/),
        ).toBeVisible();
        expect(screen.queryByText(reload)).toBeNull();
    });

    it('tells the admin whose page is old to load it again', () => {
        renderKit(
            <PhoneMove
                {...disputed}
                move={{ ...move, viewerMayApprove: true }}
            />,
        );

        expect(screen.getByText(reload)).toBeVisible();
    });
});
