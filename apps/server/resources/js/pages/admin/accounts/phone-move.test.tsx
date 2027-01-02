// One support number move (plan-WP-08 decision 37): two different people decide. The check needs
// a note and a reason; the approval says in plain words what happens and to whom before its button
// works, and is never offered to the checker; a refusal takes a reason; a closed request offers
// nothing. No approval before the waiting time is over (CR-33): the page says from when, and the
// server decides. The evidence picture is a link, never loaded with the page. Both languages, Light and
// Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { CHECKED_AT, fillCheck } from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { PhoneMovePageProps } from '@/types/admin-pages';
import PhoneMove from './phone-move';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const pending: PhoneMovePageProps = {
    move: {
        requestId: 'm1',
        returns: false,
        firstMove: null,
        accountName: 'Amina Begum',
        oldPhoneMasked: '*******111',
        newPhoneMasked: '*******222',
        status: 'pending',
        nameMatched: true,
        birthDateMatched: false,
        earlier: { objected: 0, refused: 0, lastObjectedAt: null },
        tries: 1,
        otherClaims: 0,
        otherAccounts: 0,
        needsAdmin: false,
        viewerMayApprove: true,
        objectedAt: null,
        createdAt: '2026-12-20T10:00:00+06:00',
        ownerWarnedAt: '2026-12-20T10:00:00+06:00',
        approvableAt: '2026-12-21T10:00:00+06:00',
        closesAt: '2027-01-03T10:00:00+06:00',
        checkedByName: null,
        checkedAt: null,
        checkNote: null,
        faceMatched: null,
        oldNumberAnswer: null,
        approvedByName: null,
        approvedAt: null,
        completedAt: null,
        evidence: [
            {
                evidenceId: 'e1',
                kind: 'nid_photo',
                url: '/admin/phone-moves/m1/evidence/e1',
            },
        ],
    },
    viewerIsChecker: false,
    actions: {
        numbers: '/admin/phone-moves/m1/numbers',
        warn: null,
        check: '/admin/phone-moves/m1/check',
        approve: null,
        refuse: '/admin/phone-moves/m1/refuse',
        back: '/admin/phone-moves',
    },
};

const verified: PhoneMovePageProps = {
    ...pending,
    move: {
        ...pending.move,
        status: 'verified',
        checkedByName: 'Nadia Rahman',
        checkedAt: CHECKED_AT,
        checkNote: 'Video call done, the face matches the photo',
        faceMatched: true,
        oldNumberAnswer: 'no_answer',
    },
    actions: {
        ...pending.actions,
        check: null,
        approve: '/admin/phone-moves/m1/approve',
    },
};

async function giveReason(
    user: ReturnType<typeof userEvent.setup>,
    reason: string,
) {
    const dialog = screen.getByRole('alertdialog');
    await user.type(
        within(dialog).getByRole('textbox', {
            name: /^Reason for the change/,
        }),
        reason,
    );

    return dialog;
}

/** Only the date is fake, so typing and waiting work as always. */
function itIs(time: string) {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(time) });
}

afterEach(() => {
    vi.useRealTimers();
});

beforeEach(() => {
    vi.clearAllMocks();
    itIs('2026-12-22T09:00:00+06:00');
    setAdminPage('/admin/phone-moves/m1', {
        permissions: ['accounts.phone_move.approve'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'number move request, %s',
    (_name, look) => {
        it('has the title, the request and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<PhoneMove {...pending} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Number move request' : 'নম্বর স্থানান্তরের অনুরোধ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('heading', { level: 2, name: 'Amina Begum' }),
            ).toBeInTheDocument();
            expect(screen.getByText('*******111')).toBeInTheDocument();
            expect(screen.getByText('*******222')).toBeInTheDocument();
            expect(
                screen.getByRole('button', {
                    name: en ? 'Mark as checked' : 'যাচাই হয়েছে বলে চিহ্নিত করুন',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('the approval dialog has no axe violation', async () => {
            applyTheme(look.theme);
            const user = userEvent.setup();
            renderKit(<PhoneMove {...verified} />, { locale: look.locale });

            await user.click(
                screen.getByRole('button', {
                    name:
                        look.locale === 'en'
                            ? 'Approve the move'
                            : 'স্থানান্তরের অনুমোদন দিন',
                }),
            );

            expect(screen.getByRole('alertdialog')).toBeInTheDocument();
            await expectNoAxeViolations(document.body);
        });
    },
);

describe('number move request', () => {
    it('shows the match results, never what was typed', () => {
        renderKit(<PhoneMove {...pending} />);

        expect(screen.getByText('Matches the account')).toBeInTheDocument();
        expect(screen.getByText('Does not match')).toBeInTheDocument();
        expect(
            screen.getByText(
                'Only the result of each comparison is kept, never what the person typed.',
            ),
        ).toBeInTheDocument();
    });

    it('the evidence is a link that opens on a click, not a picture loaded with the page', () => {
        const { container } = renderKit(<PhoneMove {...pending} />);
        const link = screen.getByRole('link', { name: 'Open the NID photo' });

        expect(link).toHaveAttribute(
            'href',
            '/admin/phone-moves/m1/evidence/e1',
        );
        expect(link).toHaveAttribute('target', '_blank');
        expect(link).toHaveAttribute('rel', 'noopener noreferrer');
        expect(container.querySelector('img[src*="evidence"]')).toBeNull();
        expect(
            screen.getByText('Each time a picture is opened, it is logged.'),
        ).toBeInTheDocument();
    });

    it('the check needs a note before it asks for the reason', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pending} />);

        await user.click(
            screen.getByRole('button', { name: 'Mark as checked' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByText('Write what you checked.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('marks the request as checked with the note and a reason', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pending} />);

        await fillCheck(user);
        await user.click(
            screen.getByRole('button', { name: 'Mark as checked' }),
        );
        const dialog = await giveReason(user, 'Lost SIM case from support');

        expect(
            within(dialog).getByText(
                'You confirm that you spoke with Amina Begum on a video call and that the face matches the photo. A different staff member must approve the move.',
            ),
        ).toBeInTheDocument();

        await user.click(
            within(dialog).getByRole('button', { name: 'Mark as checked' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/phone-moves/m1/check',
            {
                note: 'Video call done, the face matches the photo',
                reason: 'Lost SIM case from support',
                face_matched: true,
                old_number_answer: 'knows',
            },
            expect.any(Object),
        );
    });

    it('a pending request offers no approval', () => {
        renderKit(<PhoneMove {...pending} />);

        expect(
            screen.queryByRole('button', { name: 'Approve the move' }),
        ).toBeNull();
    });

    it('the approval says what happens and to whom before its button works', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verified} />);

        expect(screen.getByText('Nadia Rahman')).toBeInTheDocument();
        expect(
            screen.getByText('Video call done, the face matches the photo'),
        ).toBeInTheDocument();

        await user.click(
            screen.getByRole('button', { name: 'Approve the move' }),
        );
        const dialog = screen.getByRole('alertdialog');

        expect(
            within(dialog).getByText(
                'Move the account of Amina Begum to the new number?',
            ),
        ).toBeInTheDocument();
        expect(
            within(dialog).getByText(
                'The account moves from *******111 to *******222. Every device is signed out, and after that the old number can no longer sign in to this account. This cannot be undone here.',
            ),
        ).toBeInTheDocument();

        const confirm = within(dialog).getByRole('button', {
            name: 'Approve the move',
        });
        expect(confirm).toBeDisabled();
        await user.click(confirm);
        expect(post).not.toHaveBeenCalled();

        await giveReason(user, 'Second check agrees');
        await user.click(confirm);

        expect(post).toHaveBeenCalledWith(
            '/admin/phone-moves/m1/approve',
            { reason: 'Second check agrees', checked_at: CHECKED_AT },
            expect.any(Object),
        );
    });

    it('the checker is never offered the approval', () => {
        renderKit(
            <PhoneMove
                {...verified}
                viewerIsChecker
                actions={{ ...verified.actions, approve: null }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Approve the move' }),
        ).toBeNull();
        expect(
            screen.getByText('You checked this request'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('Another staff member must approve it.'),
        ).toBeInTheDocument();
    });

    it('the checker gets no approval button even if an address came', () => {
        renderKit(<PhoneMove {...verified} viewerIsChecker />);

        expect(
            screen.queryByRole('button', { name: 'Approve the move' }),
        ).toBeNull();
    });

    it('refuses with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verified} />);

        await user.click(
            screen.getByRole('button', { name: 'Refuse the request' }),
        );
        const dialog = await giveReason(user, 'The face did not match');

        expect(
            within(dialog).getByText(
                'The account of Amina Begum stays on its number. This request is closed and cannot be opened again.',
            ),
        ).toBeInTheDocument();

        await user.click(
            within(dialog).getByRole('button', { name: 'Refuse the request' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/phone-moves/m1/refuse',
            { reason: 'The face did not match' },
            expect.any(Object),
        );
    });

    it('a closed request offers nothing and says the numbers are gone', () => {
        renderKit(
            <PhoneMove
                {...verified}
                move={{
                    ...verified.move,
                    status: 'completed',
                    approvableAt: null,
                    oldPhoneMasked: null,
                    newPhoneMasked: null,
                    approvedByName: 'Rafiq Hasan',
                    approvedAt: '2026-12-21T12:00:00+06:00',
                    completedAt: '2026-12-21T12:00:00+06:00',
                    evidence: [],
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

        expect(screen.getByText('Moved')).toBeInTheDocument();
        expect(
            screen.getAllByText('Removed when the request closed'),
        ).toHaveLength(2);
        expect(
            screen.getByText('Rafiq Hasan, 21/12/2026 12:00 pm'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('No picture is kept for this request.'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Mark as checked' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Approve the move' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Refuse the request' }),
        ).toBeNull();
    });

    it('an objection of the owner is shown', () => {
        renderKit(
            <PhoneMove
                {...pending}
                move={{
                    ...pending.move,
                    status: 'rejected',
                    approvableAt: null,
                    objectedAt: '2026-12-20T15:00:00+06:00',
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

        expect(
            screen.getByText('The owner said: this was not me'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'The owner of the account objected on 20/12/2026 3:00 pm. The request is refused and can never be approved.',
            ),
        ).toBeInTheDocument();
        expect(screen.getByText('Refused')).toBeInTheDocument();
    });

    it('goes back to the queue', () => {
        renderKit(<PhoneMove {...pending} />);

        expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
            'href',
            '/admin/phone-moves',
        );
    });
});

describe('number move request, the waiting time before an approval', () => {
    const line = {
        en: 'Can be approved from 21/12/2026 10:00 am. The owner has until then to stop the move.',
        bn: /^21\/12\/2026 .*10:00.* থেকে অনুমোদন করা যাবে। এর মধ্যে মালিক চাইলে এটি থামাতে পারেন।$/,
    };
    /** A checked request as the server sends it before the time: no address to approve. */
    const early: PhoneMovePageProps = {
        ...verified,
        actions: { ...verified.actions, approve: null },
    };

    it.each(['en', 'bn'] as const)(
        'a checked request says from when, in place of the button, %s',
        async (locale) => {
            itIs('2026-12-20T18:00:00+06:00');
            const { container } = renderKit(<PhoneMove {...early} />, {
                locale,
            });

            expect(screen.getByText(line[locale])).toBeInTheDocument();
            expect(
                screen.queryByRole('button', {
                    name:
                        locale === 'en'
                            ? 'Approve the move'
                            : 'স্থানান্তরের অনুমোদন দিন',
                }),
            ).toBeNull();
            await expectNoAxeViolations(container);
        },
    );

    it('a request can be refused during the waiting time', () => {
        itIs('2026-12-20T18:00:00+06:00');
        renderKit(<PhoneMove {...early} />);

        expect(
            screen.getByRole('button', { name: 'Refuse the request' }),
        ).toBeEnabled();
    });

    it('a request that waits for its check says it too, and can be checked', () => {
        itIs('2026-12-20T18:00:00+06:00');
        renderKit(<PhoneMove {...pending} />);

        expect(screen.getByText(line.en)).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Mark as checked' }),
        ).toBeEnabled();
    });

    it('the checker reads it beside the words that another must approve', () => {
        itIs('2026-12-20T18:00:00+06:00');
        renderKit(<PhoneMove {...early} viewerIsChecker />);

        expect(screen.getByText(line.en)).toBeInTheDocument();
        expect(
            screen.getByText('Another staff member must approve it.'),
        ).toBeInTheDocument();
    });

    it('after the time the line is gone and the button is there', () => {
        const { rerender } = renderKit(<PhoneMove {...verified} />);

        expect(
            screen.getByRole('button', { name: 'Approve the move' }),
        ).toBeInTheDocument();
        expect(screen.queryByText(line.en)).toBeNull();

        rerender(<PhoneMove {...pending} />);
        expect(screen.queryByText(line.en)).toBeNull();

        rerender(<PhoneMove {...early} viewerIsChecker />);
        expect(screen.queryByText(line.en)).toBeNull();
    });

    it('the server decides: without its address the line stays, whatever this clock says', () => {
        renderKit(<PhoneMove {...early} />);

        expect(screen.getByText(line.en)).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Approve the move' }),
        ).toBeNull();
    });

    it('an approval the server calls too early shows as an error, never as done', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...verified} />);

        await user.click(
            screen.getByRole('button', { name: 'Approve the move' }),
        );
        const dialog = await giveReason(user, 'Second check agrees');
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve the move' }),
        );
        const sent = post.mock.calls[0]?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ form: 'It is too early to approve.' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'It is too early to approve.',
        );
        expect(screen.queryByText('Moved')).toBeNull();
    });
});
