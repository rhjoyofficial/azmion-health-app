// The number move page, second round (plan-WP-08 decision 37): staff stop somebody here who tries to
// take over a patient's account. What to do comes first, both numbers can be called from the page,
// the check says what the face and the old number said, and every fact that blocks an approval is a
// sentence where the button would be. The approval sends the time of the check that was read.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { useBroughtIntoView } from '@/kit/test/accounts';
import {
    CHECKED_AT,
    MOVE_URL,
    STEP_UP,
    confirmWithReason,
    fillCheck,
    lastWrite,
    pendingMove,
    refuse,
    verifiedMove,
} from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { PhoneMovePageProps } from '@/types/admin-pages';
import PhoneMove from './phone-move';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const fetched = vi.fn();

type Changes = {
    move?: Partial<PhoneMovePageProps['move']>;
    actions?: Partial<PhoneMovePageProps['actions']>;
    viewerIsChecker?: boolean;
};

const page = (from: PhoneMovePageProps, changes: Changes) => ({
    ...from,
    viewerIsChecker: changes.viewerIsChecker ?? from.viewerIsChecker,
    move: { ...from.move, ...changes.move },
    actions: { ...from.actions, ...changes.actions },
});

const noButton = { approve: null };

const button = (name: string) => screen.getByRole('button', { name });
const answers = (status: number, body: unknown) =>
    fetched.mockResolvedValueOnce(
        new Response(JSON.stringify(body), { status }),
    );

/** The first stands above the second on the page. */
function expectBefore(first: HTMLElement, second: HTMLElement) {
    expect(
        first.compareDocumentPosition(second) &
            Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
}

beforeEach(() => {
    vi.clearAllMocks();
    fetched.mockReset();
    vi.stubGlobal('fetch', fetched);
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
    vi.unstubAllGlobals();
});

describe('what staff do comes first', () => {
    it('the step stands above the facts, and refusing is possible beside it', () => {
        renderKit(<PhoneMove {...pendingMove} />);
        const step = screen.getByRole('heading', {
            name: 'Step 1: check the person',
        });

        expectBefore(
            step,
            screen.getByRole('heading', { name: 'Amina Begum' }),
        );
        expectBefore(
            button('Refuse the request'),
            screen.getByRole('heading', { name: 'Proof of identity' }),
        );
        expect(
            screen.getByText('Amina Begum: from *******111 to *******222'),
        ).toBeInTheDocument();
    });

    it('a request without a sign of trouble has no box to read first', () => {
        renderKit(
            <PhoneMove
                {...page(pendingMove, { move: { birthDateMatched: true } })}
            />,
        );

        expect(screen.queryByText('Read this before you decide')).toBeNull();
    });

    it('every sign of trouble stands above the step, with its number', () => {
        renderKit(
            <PhoneMove
                {...page(pendingMove, {
                    move: {
                        birthDateMatched: false,
                        otherClaims: 2,
                        otherAccounts: 3,
                        tries: 4,
                        earlier: {
                            objected: 5,
                            refused: 6,
                            lastObjectedAt: '2026-12-15T09:00:00+06:00',
                        },
                    },
                })}
            />,
        );

        expectBefore(
            screen.getByText('Read this before you decide'),
            screen.getByRole('heading', { name: 'Step 1: check the person' }),
        );

        for (const words of [
            /The typed name or birth date does not match the account\./,
            /Requests for this account from other numbers: 2\. At least one of these people is not the owner\./,
            /Requests from the asking number for other accounts: 3\./,
            /Earlier requests the owner stopped in the last 90 days: 5\. The last time was 15\/12\/2026 9:00 am\./,
            /Earlier requests staff refused in the last 90 days: 6\./,
            /This number asked for this account 4 times\./,
        ]) {
            expect(screen.getByText(words)).toBeInTheDocument();
        }
    });

    it('an answer "does not know" from an earlier call is the first thing the next one reads', async () => {
        const user = userEvent.setup();
        renderKit(
            <PhoneMove
                {...page(pendingMove, {
                    move: { oldNumberAnswer: 'does_not_know' },
                })}
            />,
        );
        const alarm = screen.getByText(
            'The old number does not know about this move',
        );

        expectBefore(
            alarm,
            screen.getByRole('heading', { name: 'Step 1: check the person' }),
        );
        await user.click(button('Refuse now'));

        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'Refuse this request?',
            ),
        ).toBeInTheDocument();
    });

    it('a closed request says that nothing is left to do', () => {
        const closed = {
            numbers: null,
            warn: null,
            check: null,
            approve: null,
            refuse: null,
        };
        const { rerender } = renderKit(
            <PhoneMove
                {...page(verifiedMove, {
                    move: { status: 'completed', closesAt: null },
                    actions: closed,
                })}
            />,
        );

        expect(
            screen.getByText(
                'This request is finished. Nothing is left to do here.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText('What the approval still needs')).toBeNull();

        rerender(
            <PhoneMove
                {...page(pendingMove, {
                    move: { status: 'rejected', closesAt: null },
                    actions: closed,
                })}
            />,
        );
        expect(
            screen.getByText(/^This request is closed\. If the person still/),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('heading', { name: 'Step 1: check the person' }),
        ).toBeNull();
    });
});

describe('both numbers for the calls', () => {
    it('are asked for by a press, shown on the page and written down by the server', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        expect(
            screen.getByText(/^Each time you show them, it is logged\./),
        ).toBeInTheDocument();
        expect(fetched).not.toHaveBeenCalled();

        answers(200, { old: '01711111111', new: '01822222222' });
        await user.click(button('Show both full numbers'));

        expect(await screen.findByText('01711111111')).toBeInTheDocument();
        expect(screen.getByText('01822222222')).toBeInTheDocument();
        expect(fetched).toHaveBeenCalledTimes(1);
        expect(fetched.mock.calls[0]?.[0]).toBe(`${MOVE_URL}/numbers`);
        expect(fetched.mock.calls[0]?.[1]).toMatchObject({ method: 'POST' });
        expect(
            screen.queryByRole('button', { name: 'Show both full numbers' }),
        ).toBeNull();
        expect(JSON.stringify(window.localStorage)).not.toContain('017');
        expect(JSON.stringify(window.sessionStorage)).not.toContain('017');
        expect(JSON.stringify(window.history.state)).not.toContain('017');
    });

    it('are gone when the server no longer gives them', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<PhoneMove {...pendingMove} />);

        answers(200, { old: '01711111111', new: '01822222222' });
        await user.click(button('Show both full numbers'));
        await screen.findByText('01711111111');
        rerender(
            <PhoneMove
                {...page(pendingMove, { actions: { numbers: null } })}
            />,
        );

        expect(screen.queryByText('01711111111')).toBeNull();
        expect(screen.queryByText('01822222222')).toBeNull();
    });

    it('a refusal shows the words of the server and brings the page up to date', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        answers(409, {
            code: 'phone_move_account_changed',
            detail: 'The account changed after this request was made. Refuse this request.',
        });
        await user.click(button('Show both full numbers'));

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The account changed after this request was made. Refuse this request.',
        );
        expect(reload).toHaveBeenCalledTimes(1);
        expect(button('Show both full numbers')).toBeEnabled();
    });

    it('a lost connection is said, and it can be tried again', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        fetched.mockRejectedValueOnce(new TypeError('offline'));
        await user.click(button('Show both full numbers'));

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The numbers could not be shown. Check your connection and try again.',
        );
        expect(reload).not.toHaveBeenCalled();
        answers(200, { old: '01711111111', new: '01822222222' });
        await user.click(button('Show both full numbers'));

        expect(await screen.findByText('01711111111')).toBeInTheDocument();
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('the one who approves can call them too', () => {
        renderKit(<PhoneMove {...verifiedMove} />);

        expect(button('Show both full numbers')).toBeEnabled();
    });
});

describe('the check', () => {
    it('is stopped at each field that is not answered', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        await user.click(button('Mark as checked'));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        ).toHaveAccessibleDescription(/Tick this after the video call\./);
        expect(
            screen.getByRole('radiogroup', {
                name: /^What did the person on the old number say/,
            }),
        ).toHaveAccessibleDescription(/Call this number too/);
        expect(screen.getByText('Write what you checked.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('"does not know" leads to a refusal, and saving it is never called checked', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        await fillCheck(user, 'They do not know about it');

        expect(
            screen.getByText('With this answer the check does not count'),
        ).toBeInTheDocument();
        expect(button('Refuse now')).toBeEnabled();
        expect(
            screen.queryByRole('button', { name: 'Mark as checked' }),
        ).toBeNull();

        await user.click(button('Save this answer'));
        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'The request is not marked as checked. The next person who opens it reads this answer first.',
            ),
        ).toBeInTheDocument();
        await confirmWithReason(user, 'Save this answer');

        expect(lastWrite('post').data).toMatchObject({
            face_matched: true,
            old_number_answer: 'does_not_know',
        });
    });

    it('"does not know" is saved before anybody was seen on video, with no tick', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);
        const face = () =>
            screen.getByRole('checkbox', { name: /the face matches/ });

        expect(face()).toBeRequired();
        await user.click(button('Mark as checked'));
        expect(face()).toBeInvalid();
        await user.click(
            screen.getByRole('radio', { name: 'They do not know about it' }),
        );

        expect(face()).not.toBeRequired();
        expect(face()).not.toBeInvalid();
        expect(
            screen.getByText(
                'You do not need the video call for this answer. The check stops here, and the request can be refused.',
            ),
        ).toBeInTheDocument();

        // The note is still asked for.
        await user.click(button('Save this answer'));
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('textbox', { name: /^Check note/ }),
        ).toBeInvalid();

        await user.type(
            screen.getByRole('textbox', { name: /^Check note/ }),
            'She knows nothing about a new number',
        );
        await user.click(button('Save this answer'));
        await confirmWithReason(user, 'Save this answer');

        expect(lastWrite('post').data).toMatchObject({
            note: 'She knows nothing about a new number',
            face_matched: false,
            old_number_answer: 'does_not_know',
        });
    });

    it('"does not know" asks for no note: only the reason is kept', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        // An error of the note goes with its field.
        await user.click(button('Mark as checked'));
        expect(screen.getByText('Write what you checked.')).toBeInTheDocument();
        await user.click(
            screen.getByRole('radio', { name: 'They do not know about it' }),
        );
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.queryByText('Write what you checked.')).toBeNull();

        await user.click(button('Save this answer'));
        await confirmWithReason(user, 'Save this answer');

        const { data } = lastWrite('post');
        expect(data).toMatchObject({
            reason: expect.any(String),
            old_number_answer: 'does_not_know',
        });
        expect(data).not.toHaveProperty('note');
    });

    it('a note typed before "does not know" is not sent, and is back with another answer', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        await fillCheck(user, 'They do not know about it');
        await user.click(button('Save this answer'));
        await confirmWithReason(user, 'Save this answer');
        expect(lastWrite('post').data).not.toHaveProperty('note');

        // The server says something about a field that is not there: it is said on the page.
        refuse('post', { note: 'Say it about the note.' });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Say it about the note.',
        );

        await user.click(
            screen.getByRole('radio', { name: 'Nobody answered' }),
        );
        expect(
            screen.getByRole('textbox', { name: /^Check note/ }),
        ).toHaveValue('Video call done, the face matches the photo');
        await user.clear(screen.getByRole('textbox', { name: /^Check note/ }));
        await user.click(button('Mark as checked'));
        expect(screen.getByText('Write what you checked.')).toBeInTheDocument();
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('asks for the face again when the answer changes', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        await user.type(
            screen.getByRole('textbox', { name: /^Check note/ }),
            'She called back and knows',
        );
        for (const said of [
            'They do not know about it',
            'They know about this request',
        ]) {
            await user.click(screen.getByRole('radio', { name: said }));
        }
        await user.click(button('Mark as checked'));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        ).toHaveAccessibleDescription(/Tick this after the video call\./);
        expect(screen.queryByText(/You do not need the video call/)).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('a refusal about the face or the answer stands at its field, and nothing typed is lost', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);

        await fillCheck(user);
        await user.click(button('Mark as checked'));
        await confirmWithReason(user, 'Mark as checked');
        refuse('post', {
            face_matched: 'Say it about the face.',
            old_number_answer: 'Say it about the answer.',
        });

        expect(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        ).toHaveAccessibleDescription(/Say it about the face\./);
        expect(screen.getByRole('radiogroup')).toHaveAccessibleDescription(
            /Say it about the answer\./,
        );
        expect(screen.queryByRole('alert')).toBeNull();
        expect(
            screen.getByRole('checkbox', { name: /the face matches/ }),
        ).toBeChecked();
        expect(
            screen.getByRole('radio', { name: 'They know about this request' }),
        ).toBeChecked();
    });

    it('its result is what the approver reads: face, answer, note, who and when', () => {
        renderKit(
            <PhoneMove
                {...page(verifiedMove, { move: { oldNumberAnswer: 'knows' } })}
            />,
        );

        for (const words of [
            'Nadia Rahman',
            '20/12/2026 11:30 am',
            'Matches the photo',
            'They know about this request',
            'Video call done, the face matches the photo',
        ]) {
            expect(screen.getByText(words)).toBeInTheDocument();
        }
    });
});

describe('the warning to the old number', () => {
    const notWarned = {
        move: { ownerWarnedAt: null, approvableAt: null },
        actions: { warn: `${MOVE_URL}/warn` },
    };

    it('can be sent from the page when none went out', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...page(pendingMove, notWarned)} />);

        expect(
            screen.getByText('The old number has not had the warning'),
        ).toBeInTheDocument();
        await user.click(button('Send the warning'));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(`${MOVE_URL}/warn`);

        refuse('post', { form: 'No text message can be sent right now.' });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'No text message can be sent right now.',
        );
        expect(button('Send the warning')).toBeEnabled();
    });

    it('blocks the approval, and the page says so where the button would be', () => {
        renderKit(
            <PhoneMove
                {...page(verifiedMove, {
                    ...notWarned,
                    actions: { ...notWarned.actions, ...noButton },
                })}
            />,
        );

        expect(
            screen.getByText(
                'The warning text must be sent first. The waiting time starts then.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/^Can be approved from/)).toBeNull();
    });

    it('that went out says when, and when the request closes', () => {
        renderKit(<PhoneMove {...pendingMove} />);

        expect(screen.getByText('Warning sent')).toBeInTheDocument();
        expect(screen.getByText('Closes by itself on')).toBeInTheDocument();
        expect(screen.getByText('03/01/2027 10:00 am')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Send the warning' }),
        ).toBeNull();
    });
});

describe('why there is no approval', () => {
    it.each([
        [
            'nobody checked it yet',
            pendingMove,
            {},
            'Step 1 comes first: somebody must check the person.',
        ],
        [
            'another number asks too',
            verifiedMove,
            { move: { needsAdmin: true, otherClaims: 1 }, actions: noButton },
            'Only an admin can approve this: another number also asks for this account.',
        ],
        [
            'the owner stopped another request',
            verifiedMove,
            {
                move: {
                    needsAdmin: true,
                    earlier: {
                        objected: 1,
                        refused: 0,
                        lastObjectedAt: '2026-12-15T09:00:00+06:00',
                    },
                },
                actions: noButton,
            },
            'Only an admin can approve this: the owner stopped another request on 15/12/2026 9:00 am.',
        ],
    ] as const)('%s', (_name, from, changes, words) => {
        renderKit(<PhoneMove {...page(from, changes)} />);

        expect(
            screen.getByText('What the approval still needs'),
        ).toBeInTheDocument();
        expect(screen.getByText(words)).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Approve the move' }),
        ).toBeNull();
        // The waiting time is over: it is not the reason, so it is not named.
        expect(screen.queryByText(/^Can be approved from/)).toBeNull();
    });

    it('an admin who may approve a disputed one still reads why it needed an admin', () => {
        renderKit(
            <PhoneMove
                {...page(verifiedMove, {
                    move: { needsAdmin: true, otherClaims: 1 },
                })}
            />,
        );

        expect(button('Approve the move')).toBeEnabled();
        expect(
            screen.getByText(
                /^Requests for this account from other numbers: 1/,
            ),
        ).toBeInTheDocument();
    });

    it('its time is over: only a refusal is left', () => {
        renderKit(
            <PhoneMove
                {...page(pendingMove, {
                    move: { closesAt: '2026-12-21T10:00:00+06:00' },
                    actions: { numbers: null, warn: null, check: null },
                })}
            />,
        );

        expect(
            screen.getByText('The time of this request is over'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/^Its time ended on 21\/12\/2026 10:00 am\./),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Mark as checked' }),
        ).toBeNull();
        expect(button('Refuse the request')).toBeEnabled();
    });
});

describe('the approval', () => {
    const later = '2026-12-22T08:00:00.654321+06:00';

    it('sends the time of the check that was read, not one that came meanwhile', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<PhoneMove {...verifiedMove} />);

        await user.click(button('Approve the move'));
        rerender(
            <PhoneMove
                {...page(verifiedMove, { move: { checkedAt: later } })}
            />,
        );
        await confirmWithReason(user, 'Approve the move');

        expect(lastWrite('post').data).toMatchObject({
            checked_at: CHECKED_AT,
        });
    });

    it('opened again after the new check, it sends the new time', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<PhoneMove {...verifiedMove} />);

        await user.click(button('Approve the move'));
        await user.click(button('Cancel'));
        rerender(
            <PhoneMove
                {...page(verifiedMove, { move: { checkedAt: later } })}
            />,
        );
        await user.click(button('Approve the move'));
        await confirmWithReason(user, 'Approve the move');

        expect(lastWrite('post').data).toMatchObject({ checked_at: later });
    });

    it('says before it works that a new PIN and a text to the old number follow', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verifiedMove} />);

        await user.click(button('Approve the move'));

        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'The person chooses a new PIN at the next sign-in. The old number gets a text with a link that can lock the account.',
            ),
        ).toBeInTheDocument();
    });

    it('is not lost in silence when it stops being possible while the dialog is open', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<PhoneMove {...verifiedMove} />);

        await user.click(button('Approve the move'));
        rerender(<PhoneMove {...page(verifiedMove, { actions: noButton })} />);
        await confirmWithReason(user, 'Approve the move');

        expect(post).not.toHaveBeenCalled();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByRole('alert')).toBeInTheDocument();
    });
});

describe('a refusal of the server', () => {
    const seen = useBroughtIntoView();

    it('is brought into view, because the button stands below it', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verifiedMove} />);

        await user.click(button('Approve the move'));
        await confirmWithReason(user, 'Approve the move');
        refuse('post', { form: 'Only an admin can approve this move.' });

        await waitFor(() => expect(seen).toHaveLength(1));
        expect(seen[0]).toContain('Only an admin can approve this move.');
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'number move steps, %s',
    (_name, look) => {
        it('the page with every warning has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <PhoneMove
                    {...page(pendingMove, {
                        move: {
                            ownerWarnedAt: null,
                            approvableAt: null,
                            otherClaims: 1,
                            needsAdmin: true,
                            oldNumberAnswer: 'does_not_know',
                        },
                        actions: { warn: `${MOVE_URL}/warn` },
                    })}
                />,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        });

        it('the chosen "does not know" has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<PhoneMove {...pendingMove} />, {
                locale: look.locale,
            });

            await userEvent.setup().click(screen.getAllByRole('radio')[1]);
            expect(screen.getAllByRole('radio')[1]).toBeChecked();

            await expectNoAxeViolations(container);
        });
    },
);
