// One support number move (plan-WP-08 decision 37): two different people decide. The check needs
// a note and a reason; the approval says in plain words what happens and to whom before its button
// works, and is never offered to the checker; a refusal takes a reason; a closed request offers
// nothing. The evidence picture is a link, never loaded with the page. Both languages, Light and
// Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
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
        accountName: 'Amina Begum',
        oldPhoneMasked: '*******111',
        newPhoneMasked: '*******222',
        status: 'pending',
        nameMatched: true,
        birthDateMatched: false,
        objectedAt: null,
        createdAt: '2026-12-20T10:00:00+06:00',
        checkedByName: null,
        checkNote: null,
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
        checkNote: 'Video call done, the face matches the photo',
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

beforeEach(() => {
    vi.clearAllMocks();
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

        await user.type(
            screen.getByRole('textbox', { name: /^Check note/ }),
            'Video call done, the face matches the photo',
        );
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
                'The account moves from *******111 to *******222. After that the old number can no longer sign in to this account. This cannot be undone here.',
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
            { reason: 'Second check agrees' },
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
                    oldPhoneMasked: null,
                    newPhoneMasked: null,
                    approvedByName: 'Rafiq Hasan',
                    approvedAt: '2026-12-21T12:00:00+06:00',
                    completedAt: '2026-12-21T12:00:00+06:00',
                    evidence: [],
                }}
                actions={{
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
                    objectedAt: '2026-12-20T15:00:00+06:00',
                }}
                actions={{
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
