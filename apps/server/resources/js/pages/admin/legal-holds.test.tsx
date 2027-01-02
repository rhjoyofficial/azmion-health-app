// Legal holds (plan-WP-08 decision 34): a hold on a person, placed with a reason
// of 20 characters or more; a release says what it lets happen and who is told before its button
// works. A hold and a release go through the step-up. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { LegalHoldRow, LegalHoldsPageProps } from '@/types/admin-pages';
import LegalHolds from './legal-holds';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const rows: LegalHoldRow[] = [
    {
        holdId: 'h1',
        subject: { type: 'person', id: 'p1', label: 'Amina Begum' },
        reason: 'Court letter 114 asks for the record',
        placedByName: 'Rafiq Hasan',
        placedAt: '2026-12-10T10:00:00+06:00',
        releasedByName: null,
        releasedAt: null,
        releaseReason: null,
        otherHoldRemains: false,
        releaseUrl: '/admin/legal-holds/h1',
    },
    {
        holdId: 'h2',
        subject: { type: 'consult', id: 'c9', label: 'Karim Uddin' },
        reason: 'A complaint about this consult is open',
        placedByName: 'Nadia Rahman',
        placedAt: '2026-11-10T10:00:00+06:00',
        releasedByName: 'Rafiq Hasan',
        releasedAt: '2026-12-01T10:00:00+06:00',
        releaseReason: 'The complaint is closed',
        otherHoldRemains: false,
        releaseUrl: null,
    },
];

const props: LegalHoldsPageProps = {
    holds: pageOf(rows),
    actions: { place: '/admin/legal-holds' },
};

const PERSON = '0199c5d2-7b1a-7c3e-9f00-2a6b4c8d0e11';

async function openPlace(user: ReturnType<typeof userEvent.setup>) {
    await user.click(
        screen.getByRole('button', { name: 'Place a legal hold' }),
    );

    return screen.getByRole('dialog', { name: 'Place a legal hold' });
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/legal-holds', {
        permissions: ['foundation.legal_holds.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'legal holds, %s',
    (_name, look) => {
        it('has the title, the holds and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<LegalHolds {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Legal holds' : 'আইনি সংরক্ষণ',
                }),
            ).toBeInTheDocument();
            expect(
                within(screen.getByRole('table')).getByText(
                    en ? 'Active' : 'চালু',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('the form of a new hold has no axe violation', async () => {
            applyTheme(look.theme);
            const user = userEvent.setup();
            renderKit(<LegalHolds {...props} />, { locale: look.locale });

            await user.click(
                screen.getByRole('button', {
                    name:
                        look.locale === 'en'
                            ? 'Place a legal hold'
                            : 'আইনি সংরক্ষণ দিন',
                }),
            );

            await expectNoAxeViolations(screen.getByRole('dialog'));
        });
    },
);

describe('legal holds', () => {
    it('shows who placed and who released a hold, and why', () => {
        renderKit(<LegalHolds {...props} />);
        const table = within(screen.getByRole('table'));
        const live = within(table.getByRole('row', { name: /Amina Begum/ }));
        const done = within(table.getByRole('row', { name: /Karim Uddin/ }));

        expect(
            live.getByText('Court letter 114 asks for the record'),
        ).toBeInTheDocument();
        expect(live.getByText('Person')).toBeInTheDocument();
        expect(done.getByText('Consult')).toBeInTheDocument();
        expect(done.getByText('Released')).toBeInTheDocument();
        expect(done.getByText('The complaint is closed')).toBeInTheDocument();
        expect(done.queryByRole('button')).toBeNull();
    });

    it('places a hold on a person, after saying what it does', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...props} />);
        const sheet = await openPlace(user);

        expect(
            within(sheet).getByText(
                'While the hold stands, a deletion request for this person is refused and this data is kept.',
            ),
        ).toBeInTheDocument();

        await user.type(
            within(sheet).getByRole('textbox', { name: /^Person ID/ }),
            PERSON,
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the hold/,
            }),
            'Court letter 115 asks for this',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Place the hold' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/admin/legal-holds',
            { person_id: PERSON, reason: 'Court letter 115 asks for this' },
            expect.any(Object),
        );
    });

    it('a reason under 20 characters or no id is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...props} />);
        const sheet = await openPlace(user);

        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the hold/,
            }),
            'Nineteen characters',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Place the hold' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            within(sheet).getByText('Type the person ID.'),
        ).toBeInTheDocument();
        expect(
            within(sheet).getByText(
                'Write a reason of at least 20 characters.',
            ),
        ).toBeInTheDocument();
    });

    it('shows beside the id what the server says about the person', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...props} />);
        const sheet = await openPlace(user);

        await user.type(
            within(sheet).getByRole('textbox', { name: /^Person ID/ }),
            PERSON,
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the hold/,
            }),
            'Court letter 115 asks for this',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Place the hold' }),
        );
        const sent = post.mock.calls[0]?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ person_id: 'No person has this ID.' }));

        expect(
            within(screen.getByRole('dialog')).getByRole('textbox', {
                name: /^Person ID/,
            }),
        ).toHaveAccessibleDescription(/No person has this ID\./);
    });

    it('a release says what it lets happen and who is told, and needs a reason', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...props} />);

        await user.click(
            screen.getByRole('button', {
                name: /^Release the hold on Amina Begum/,
            }),
        );
        const dialog = screen.getByRole('alertdialog', {
            name: 'Release the legal hold on Amina Begum?',
        });

        expect(
            within(dialog).getByText(
                "After the release, this hold no longer stops the deletion of this person's data. If no other hold stands, a deletion request can run again. Every active admin is told who released the hold, when and why.",
            ),
        ).toBeInTheDocument();

        const confirm = within(dialog).getByRole('button', {
            name: 'Release the hold',
        });
        expect(confirm).toBeDisabled();

        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'The case is closed',
        );
        await user.click(confirm);

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(
            '/admin/legal-holds/h1',
            expect.objectContaining({
                method: 'delete',
                data: { reason: 'The case is closed' },
            }),
        );
    });

    it('says why a release was not done', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...props} />);

        await user.click(
            screen.getByRole('button', {
                name: /^Release the hold on Amina Begum/,
            }),
        );
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'The case is closed',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Release the hold' }),
        );
        const sent = visit.mock.calls[0]?.[1] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ hold: 'This hold is already released.' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByText('This hold is already released.'),
        ).toBeInTheDocument();
    });

    it('without a hold it shows the empty state', () => {
        renderKit(<LegalHolds {...props} holds={pageOf([])} />);

        expect(screen.getByText('No legal holds')).toBeInTheDocument();
    });

    it.each(['+8801711000222', '01711000222', 'Amina Begum'])(
        'says that %s is not a person ID, before anything is sent',
        async (typed) => {
            const user = userEvent.setup();
            renderKit(<LegalHolds {...props} />);
            const sheet = within(await openPlace(user));
            const id = sheet.getByRole('textbox', { name: /^Person ID/ });
            await user.type(id, typed);
            await user.type(
                sheet.getByRole('textbox', { name: /^Reason for the hold/ }),
                'Court letter 115 asks for this',
            );
            await user.click(
                sheet.getByRole('button', { name: 'Place the hold' }),
            );

            expect(id).toHaveAccessibleDescription(
                /a long line of letters and digits, not the phone number/,
            );
            expect(post).not.toHaveBeenCalled();
        },
    );
});
