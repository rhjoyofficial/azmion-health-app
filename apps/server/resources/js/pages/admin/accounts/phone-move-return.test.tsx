// The way back of a number move (plan-WP-08 decision 37): the holder of a number the account left asks
// for it back. That can be the owner, or somebody with the owner's old phone, so the page says what
// is known, puts the first move beside the new request, names what changed since, and says that nobody
// approves while it is unclear.
import { router } from '@inertiajs/react';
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
    MOVE_URL,
    STEP_UP,
    confirmWithReason,
    fillCheck,
    lastWrite,
    refuse,
    returnMove,
    verifiedReturn,
} from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { FirstMove, PhoneMovePageProps } from '@/types/admin-pages';
import PhoneMove from './phone-move';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const first = returnMove.move.firstMove!;

const withFirst = (from: PhoneMovePageProps, changes: Partial<FirstMove>) => ({
    ...from,
    move: { ...from.move, firstMove: { ...first, ...changes } },
});

const button = (name: string) => screen.getByRole('button', { name });

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-22T09:00:00+06:00'),
    });
    setAdminPage(MOVE_URL, {
        permissions: ['accounts.phone_move.approve'],
        stepUp: STEP_UP,
    });
});

afterEach(() => {
    vi.useRealTimers();
});

describe('what is known about the way back', () => {
    it('says when and how the account left the number, and what locked it', () => {
        renderKit(<PhoneMove {...returnMove} />);

        for (const words of [
            'This account moved away from this number on 17/12/2026 10:00 am, by support.',
            'The link sent to this number locked it on 19/12/2026 10:00 am.',
            "The holder of this SIM may be the owner, or somebody who has the owner's old phone.",
        ]) {
            expect(screen.getByText(words)).toBeInTheDocument();
        }

        expect(
            screen.getByText('Amina Begum: from *******222 back to *******111'),
        ).toBeInTheDocument();
        expect(screen.getByText('Number it has now')).toBeInTheDocument();
        expect(
            screen.getByText('Number it left, asked back'),
        ).toBeInTheDocument();
    });

    it('says it for both codes and for the lock of an admin', () => {
        renderKit(
            <PhoneMove
                {...withFirst(returnMove, {
                    leftBy: 'both_codes',
                    lockedBy: 'admin',
                    nameMatched: null,
                    birthDateMatched: null,
                    checkedByName: null,
                    checkNote: null,
                    oldNumberAnswer: null,
                    approvedByName: null,
                    evidence: [],
                })}
            />,
        );

        expect(
            screen.getByText(
                'This account moved away from this number on 17/12/2026 10:00 am, by both codes.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'An admin locked it on 19/12/2026 10:00 am after somebody asked by this number.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Nobody checked that move: the codes of both numbers were typed.',
            ),
        ).toBeInTheDocument();
    });

    it('leaves out what is no longer kept', () => {
        renderKit(
            <PhoneMove
                {...withFirst(returnMove, {
                    leftAt: null,
                    lockedAt: null,
                    lockedBy: null,
                })}
            />,
        );

        expect(
            screen.getByText(
                'This account moved away from this number, by support.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/locked it on/)).toBeNull();
        expect(screen.queryByText(/null|Invalid/)).toBeNull();
    });

    it('both sides say the account is theirs: the request goes on and is checked again', () => {
        renderKit(
            <PhoneMove
                {...returnMove}
                move={{
                    ...returnMove.move,
                    objectedAt: '2026-12-21T15:00:00+06:00',
                }}
            />,
        );

        expect(
            screen.getByText('Both sides say the account is theirs.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/objected on 21\/12\/2026 3:00 pm/),
        ).toBeInTheDocument();
        expect(screen.queryByText(/can never be approved/)).toBeNull();
        expect(button('Mark as checked')).toBeEnabled();
    });

    it('puts the first move, its check and its photo beside the new photo', () => {
        renderKit(<PhoneMove {...returnMove} />);

        // In the page: the signed-in admin of the test frame has the same name.
        expect(
            within(screen.getByRole('main')).getByText('Rafiq Hasan'),
        ).toBeInTheDocument();
        expect(screen.getByText('Sadia Islam')).toBeInTheDocument();
        expect(
            screen.getByText('The first video call looked fine'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Open the birth certificate' }),
        ).toHaveAttribute('href', `${MOVE_URL}/evidence/e0`);
        expect(
            screen.getByRole('link', { name: 'Open the NID photo' }),
        ).toHaveAttribute('href', `${MOVE_URL}/evidence/e1`);
    });
});

describe('what changed since the move', () => {
    const changes = [
        'The family Begum family was handed to Karim Uddin on 18/12/2026 9:00 am.',
        'Rafi was removed from the family Begum family on 18/12/2026 10:00 am. This can be undone for a limited time.',
        'This account left the family Uddin family on 18/12/2026 11:00 am.',
    ];

    it('is named before the decision', () => {
        renderKit(<PhoneMove {...verifiedReturn} />);

        expect(screen.getByText('Changed since the move')).toBeInTheDocument();
        changes.forEach((words) =>
            expect(screen.getByText(words)).toBeInTheDocument(),
        );
        expect(
            screen.getByText(
                'The approval does not undo these. Ask the owner about these on the phone.',
            ),
        ).toBeInTheDocument();
    });

    it('is still named after it', () => {
        renderKit(
            <PhoneMove
                {...verifiedReturn}
                move={{
                    ...verifiedReturn.move,
                    status: 'completed',
                    oldPhoneMasked: null,
                    newPhoneMasked: null,
                    approvableAt: null,
                    closesAt: null,
                }}
                actions={{
                    numbers: null,
                    warn: null,
                    check: null,
                    approve: null,
                    refuse: null,
                    back: '/admin/phone-moves',
                }}
            />,
        );

        changes.forEach((words) =>
            expect(screen.getByText(words)).toBeInTheDocument(),
        );
        expect(
            screen.getByText(
                'The approval did not undo these. Ask the owner about these on the phone.',
            ),
        ).toBeInTheDocument();
    });

    it('says nothing when nothing changed, and never shows an empty name', () => {
        const { rerender } = renderKit(
            <PhoneMove {...withFirst(returnMove, { changedSince: [] })} />,
        );

        expect(screen.queryByText('Changed since the move')).toBeNull();
        rerender(
            <PhoneMove
                {...withFirst(returnMove, {
                    changedSince: [{ ...first.changedSince[0], name: null }],
                })}
            />,
        );
        expect(
            screen.getByText(
                'The family Begum family was handed to another adult on 18/12/2026 9:00 am.',
            ),
        ).toBeInTheDocument();
    });
});

describe('the check and the approval of a way back', () => {
    it('"does not know" saves the check: both sides were called', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...returnMove} />);

        expect(
            screen.getByRole('radiogroup', {
                name: /^What did the person on the number it has now say/,
            }),
        ).toBeInTheDocument();
        await fillCheck(user, 'They do not know about it');

        expect(
            screen.queryByText('With this answer the check does not count'),
        ).toBeNull();
        await user.click(button('Mark as checked'));
        await confirmWithReason(user, 'Mark as checked');

        expect(lastWrite('post').data).toMatchObject({
            old_number_answer: 'does_not_know',
        });
    });

    it('"does not know" still asks for the face: here it stops nothing', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...returnMove} />);

        await user.type(
            screen.getByRole('textbox', { name: /^Check note/ }),
            'They say the account is theirs',
        );
        await user.click(
            screen.getByRole('radio', { name: 'They do not know about it' }),
        );
        expect(screen.queryByText(/You do not need the video call/)).toBeNull();
        await user.click(button('Mark as checked'));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        ).toBeRequired();
        expect(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        ).toHaveAccessibleDescription(/Tick this after the video call\./);
        expect(post).not.toHaveBeenCalled();
    });

    // Corrected by the lead on 23 Dec 2026: here the check stands, and the second person reads its note.
    it('"does not know" still asks for the note, which the approver reads', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...returnMove} />);
        const note = () => screen.getByRole('textbox', { name: /^Check note/ });

        await user.click(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        );
        await user.click(button('Mark as checked'));
        await user.click(
            screen.getByRole('radio', { name: 'They do not know about it' }),
        );
        // The error of the note stands as long as its field is empty.
        expect(note()).toBeInvalid();
        await user.click(button('Mark as checked'));
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByText('Write what you checked.')).toBeInTheDocument();

        await user.type(note(), 'They say the account is theirs');
        await user.click(button('Mark as checked'));
        await confirmWithReason(user, 'Mark as checked');
        expect(lastWrite('post').data).toMatchObject({
            note: 'They say the account is theirs',
            face_matched: true,
            old_number_answer: 'does_not_know',
        });

        // A refusal about the note stands at its field.
        refuse('post', { note: 'Say it about the note.' });
        expect(note()).toHaveAccessibleDescription(/Say it about the note\./);
    });

    it('the checker of the first move is told why they can neither check nor approve', () => {
        const words =
            'You checked the move that this request wants to undo. Two other people must check and approve it.';
        const { rerender } = renderKit(
            <PhoneMove
                {...withFirst(returnMove, { viewerChecked: true })}
                actions={{ ...returnMove.actions, check: null }}
            />,
        );

        expect(screen.getByText(words)).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Mark as checked' }),
        ).toBeNull();

        rerender(
            <PhoneMove
                {...withFirst(verifiedReturn, { viewerChecked: true })}
                actions={{ ...verifiedReturn.actions, approve: null }}
            />,
        );
        expect(screen.getByText(words)).toBeInTheDocument();
    });

    it('without the right to unlock the page says who can approve', () => {
        renderKit(
            <PhoneMove
                {...verifiedReturn}
                actions={{ ...verifiedReturn.actions, approve: null }}
            />,
        );

        expect(
            screen.getByText(
                'This approval also opens a locked account. Only somebody who may unlock accounts can give it.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/^Can be approved from/)).toBeNull();
    });

    it('says that nobody approves while it is unclear, and what the approval does', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verifiedReturn} />);

        expect(
            screen.getByText(/^Is it unclear who the owner is\? Then do not/),
        ).toBeInTheDocument();
        await user.click(button('Give the number back'));
        const dialog = within(screen.getByRole('alertdialog'));

        expect(
            dialog.getByText(
                'Give the account of Amina Begum back to the number it left?',
            ),
        ).toBeInTheDocument();
        expect(
            dialog.getByText(
                /^The account goes from \*{7}222 back to \*{7}111, and its lock opens\./,
            ),
        ).toBeInTheDocument();
    });

    it('a refusal says that the account stays locked', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verifiedReturn} />);

        await user.click(button('Refuse the request'));

        expect(
            within(screen.getByRole('alertdialog')).getByText(
                /^The account of Amina Begum stays locked/,
            ),
        ).toBeInTheDocument();
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the way back, %s',
    (_name, look) => {
        it.each([
            ['to check', returnMove],
            ['to approve', verifiedReturn],
        ])('has no axe violation, %s', async (_step, props) => {
            applyTheme(look.theme);
            const { container } = renderKit(<PhoneMove {...props} />, {
                locale: look.locale,
            });

            await expectNoAxeViolations(container);
        });
    },
);
