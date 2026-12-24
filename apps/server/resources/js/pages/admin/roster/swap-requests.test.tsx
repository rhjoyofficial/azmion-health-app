// AD-14, the tab "Swap requests" (plan-WP-11 decision 45, group E2): operations decide, always with a reason.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { rosterPage } from '@/kit/doctors/roster-samples';
import { accepted, givenUp, waiting } from '@/kit/doctors/swap-samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SwapDecisionRow } from '@/types/doctors-pages';
import Roster from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Planner' } } });
});

const tab = (swapRequests: SwapDecisionRow[]) => (
    <Roster {...rosterPage} tab="swap_requests" swapRequests={swapRequests} />
);

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-14, swap requests, %s',
    (_name, { locale, theme }) => {
        it('shows every kind of row, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(tab([givenUp, accepted, waiting]), {
                locale,
            });

            expect(
                screen.getAllByText(/Dr\. Nadia Rahman/).length,
            ).toBeGreaterThan(0);
            await expectNoAxeViolations(container);
        });
    },
);

describe('AD-14, swap requests', () => {
    it('says when there is none', () => {
        renderKit(tab([]));

        expect(screen.getByText('No requests')).toBeInTheDocument();
    });

    it('approves with a doctor of the right role and a reason', async () => {
        renderKit(tab([{ ...givenUp, role: 'supervisor' }]));
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Approve the request of Dr. Nadia Rahman',
            }),
        );
        const sheet = screen.getByRole('dialog');
        const send = within(sheet).getByRole('button', { name: 'Approve' });
        // Only who holds the role of the seat: Dr. Nadia Rahman is a duty doctor.
        expect(
            within(sheet)
                .getAllByRole('option')
                .map((option) => option.textContent),
        ).not.toContain('Dr. Nadia Rahman');
        await userEvent.selectOptions(
            within(sheet).getByRole('combobox'),
            'd-4',
        );
        expect(send).toBeDisabled();
        await userEvent.type(within(sheet).getByRole('textbox'), 'Ill');
        await userEvent.click(send);

        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/decide/r-2',
            {
                decision: 'approve',
                doctor_id: 'd-4',
                reason: 'Ill',
                version: 'W/"5"',
            },
        ]);
    });

    it('names nobody again when the colleague said yes', async () => {
        renderKit(tab([accepted]));
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Approve the request of Dr. Karim Uddin',
            }),
        );
        const sheet = screen.getByRole('dialog');
        expect(within(sheet).queryByRole('combobox')).toBeNull();
        await userEvent.type(within(sheet).getByRole('textbox'), 'Fine');
        await userEvent.click(
            within(sheet).getByRole('button', { name: 'Approve' }),
        );

        expect(post.mock.calls[0][1]).toEqual({
            decision: 'approve',
            doctor_id: null,
            reason: 'Fine',
            version: 'W/"5"',
        });
    });

    it.each([
        ['a named colleague: told on the page', accepted, 0],
        ['an open request: told at the field of the form', givenUp, 1],
    ])('a refusal about the doctor, %s', async (_name, row, dialogs) => {
        const words = 'This doctor has a patient at that time.';
        const { rerender } = renderKit(tab([row]));
        await userEvent.click(screen.getByRole('button', { name: /^Approve/ }));
        const sheet = screen.getByRole('dialog');
        if (row.needsColleague) {
            await userEvent.selectOptions(
                within(sheet).getByRole('combobox'),
                'd-4',
            );
        }
        await userEvent.type(within(sheet).getByRole('textbox'), 'Fine');
        await userEvent.click(
            within(sheet).getByRole('button', { name: 'Approve' }),
        );

        const errors = { doctor_id: words };
        setPageProps({ auth: { user: { name: 'Planner' } }, errors });
        act(() => post.mock.calls[0][2]?.onError?.(errors));
        rerender(tab([row]));

        expect(screen.queryAllByRole('dialog')).toHaveLength(dialogs);
        const place = dialogs === 1 ? screen.getByRole('dialog') : null;
        expect(
            within(place ?? screen.getByRole('alert')).getByText(words),
        ).toBeInTheDocument();
    });

    it('leaves a request about the reader to somebody else, on either side of it', () => {
        renderKit(tab([{ ...accepted, decideUrl: null }]));

        expect(
            screen.getByText(
                'This request is about you. Somebody else decides it.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Refuse/ })).toBeNull();
    });
});
