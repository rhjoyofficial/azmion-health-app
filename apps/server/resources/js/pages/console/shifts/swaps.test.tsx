// DC-18, the swap parts (plan-WP-11 decision 45, group E2): ask about the own seat, answer a colleague,
// and for the supervisor the decision. Who reads what is in the words of the forms.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { shiftsPage } from '@/kit/doctors/roster-samples';
import {
    accepted,
    ask,
    asked,
    colleagues,
    givenUp,
    mine,
    waiting,
} from '@/kit/doctors/swap-samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { OwnShift, ShiftsPageProps } from '@/types/doctors-pages';
import ConsoleShifts from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } });
});

const pageNode = (props: Partial<ShiftsPageProps>) => (
    <ConsoleShifts
        {...shiftsPage}
        supervised={[]}
        colleagues={colleagues}
        shifts={[mine]}
        {...props}
    />
);

const page = (props: Partial<ShiftsPageProps>) => renderKit(pageNode(props));

const press = (name: string, inside: HTMLElement = document.body) =>
    userEvent.click(within(inside).getByRole('button', { name }));

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'DC-18 with swap requests, %s',
    (_name, { locale, theme }) => {
        it('is axe clean with every part on the page', async () => {
            applyTheme(theme);
            const { container } = renderKit(
                <ConsoleShifts
                    {...shiftsPage}
                    shifts={[{ ...mine, swapRequest: asked }]}
                    swapAsks={[ask]}
                    swapDecisions={[givenUp, accepted, waiting]}
                />,
                { locale },
            );

            expect(
                screen.getByRole('heading', {
                    name: w(locale, 'roster_swaps.ask.title'),
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('asking', () => {
    it('hands the shift to a colleague who can take this seat', async () => {
        page({});
        await press('Hand over or give up');
        const sheet = screen.getByRole('dialog');
        expect(
            within(sheet).getByText(
                'Your colleague, the supervisor and the operations team can read this.',
            ),
        ).toBeInTheDocument();
        await userEvent.click(
            within(sheet).getByRole('radio', {
                name: 'Hand the shift to a colleague',
            }),
        );
        const send = within(sheet).getByRole('button', {
            name: 'Send request',
        });
        expect(send).toBeDisabled();
        // Dr. Tania Alam is a supervisor only and is not offered for a duty seat.
        expect(
            within(sheet).queryByRole('option', { name: 'Dr. Tania Alam' }),
        ).toBeNull();
        await userEvent.selectOptions(
            within(sheet).getByRole('combobox'),
            'd-3',
        );
        await userEvent.type(within(sheet).getByRole('textbox'), ' My exam ');
        await userEvent.click(send);

        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/console/shifts/s-night/swap-requests',
            { kind: 'swap', to_doctor_id: 'd-3', note: 'My exam' },
        ]);
    });

    it('gives the shift up without a name and without a note', async () => {
        page({});
        await press('Hand over or give up');
        const sheet = screen.getByRole('dialog');
        await userEvent.click(
            within(sheet).getByRole('radio', { name: 'Give the shift up' }),
        );
        await press('Send request', sheet);

        expect(post.mock.calls[0][1]).toEqual({
            kind: 'give_up',
            to_doctor_id: null,
            note: null,
        });
    });

    it('offers nothing when nothing can be asked now', () => {
        page({ shifts: [{ ...mine, requestSwapUrl: null }] });

        expect(
            screen.queryByRole('button', { name: 'Hand over or give up' }),
        ).toBeNull();
    });
});

describe('the own request', () => {
    const own = (
        values: Partial<NonNullable<OwnShift['swapRequest']>>,
        url: string | null = null,
    ) =>
        page({
            shifts: [
                {
                    ...mine,
                    requestSwapUrl: url,
                    swapRequest: { ...asked, withdrawUrl: null, ...values },
                },
            ],
        });

    it.each([
        [{}, 'Waiting for the answer of Dr. Rafi Khan'],
        [
            { colleagueAnswer: 'accepted' },
            'Dr. Rafi Khan said yes. Waiting for a decision.',
        ],
        [
            { kind: 'give_up', colleagueName: null, colleagueAnswer: null },
            'Waiting for a decision',
        ],
        [
            { status: 'colleague_declined', colleagueAnswer: 'declined' },
            'Dr. Rafi Khan cannot take the shift. You can ask again.',
        ],
        [{ status: 'expired' }, 'The shift started before a decision'],
    ] as const)('says where it stands: %o', (values, words) => {
        own(values);

        expect(screen.getByText(words)).toBeInTheDocument();
    });

    it('shows the reason of a no and lets the doctor ask again', () => {
        own(
            { status: 'declined', decidedReason: 'Nobody is free' },
            mine.requestSwapUrl,
        );

        expect(screen.getByText('Reason: Nobody is free')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Hand over or give up' }),
        ).toBeInTheDocument();
    });

    it('is taken back after one question', async () => {
        page({
            shifts: [{ ...mine, requestSwapUrl: null, swapRequest: asked }],
        });
        await press('Take back');
        await press('Take back', screen.getByRole('alertdialog'));

        expect(visit.mock.calls[0][0]).toBe(asked.withdrawUrl);
        expect(visit.mock.calls[0][1]).toMatchObject({ method: 'delete' });
    });
});

describe('a colleague asks', () => {
    it.each([
        ['I can take it', 'accept'],
        ['I cannot', 'decline'],
    ])(
        '%s: sends the answer with the version, after one question',
        async (name, answer) => {
            page({ swapAsks: [ask] });
            expect(
                screen.getByText(
                    'Dr. Nadia Rahman asks you to take this shift',
                ),
            ).toBeInTheDocument();
            expect(screen.getByText('Note: My exam')).toBeInTheDocument();
            await press(name);
            expect(post).not.toHaveBeenCalled();
            await press(name, screen.getByRole('alertdialog'));

            expect(post.mock.calls[0].slice(0, 2)).toEqual([
                ask.answerUrl,
                { answer, version: 'W/"3"' },
            ]);
        },
    );
});

describe('the supervisor decides', () => {
    it('chooses who takes a seat nobody is named for; a reason is not asked', async () => {
        page({
            swapDecisions: [givenUp],
            seatChoices: [
                {
                    doctorId: 'd-3',
                    name: 'Dr. Rafi Khan',
                    roles: ['duty_doctor'],
                },
            ],
        });
        expect(screen.getByText('Note: I am ill')).toBeInTheDocument();
        await press('Approve the request of Dr. Nadia Rahman');
        const sheet = screen.getByRole('dialog');
        const send = within(sheet).getByRole('button', { name: 'Approve' });
        expect(send).toBeDisabled();
        expect(within(sheet).queryByRole('textbox')).toBeNull();
        await userEvent.selectOptions(
            within(sheet).getByRole('combobox'),
            'd-3',
        );
        await userEvent.click(send);

        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/decide/r-2',
            {
                decision: 'approve',
                doctor_id: 'd-3',
                reason: null,
                version: 'W/"5"',
            },
        ]);
    });

    it('refuses only with a reason, and says who reads it', async () => {
        page({ swapDecisions: [accepted] });
        await press('Refuse the request of Dr. Karim Uddin');
        const dialog = screen.getByRole('alertdialog');
        expect(dialog).toHaveTextContent(
            'Dr. Karim Uddin reads the reason you write here.',
        );
        expect(
            within(dialog).getByRole('button', { name: 'Refuse' }),
        ).toBeDisabled();
        await userEvent.type(within(dialog).getByRole('textbox'), 'Too late');
        await press('Refuse', dialog);

        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/decide/r-3',
            {
                decision: 'decline',
                doctor_id: null,
                reason: 'Too late',
                version: 'W/"5"',
            },
        ]);
    });

    it.each([
        ['doctor_id', 'This doctor cannot take the shift.'],
        ['reason', 'Write why you refuse.'],
    ])(
        'tells a refusal the form has no field for on the page: %s',
        async (field, words) => {
            const props = { swapDecisions: [accepted] };
            const { rerender } = page(props);
            await press('Approve the request of Dr. Karim Uddin');
            await press('Approve', screen.getByRole('dialog'));

            const errors = { [field]: words };
            setPageProps({ auth: { user: { name: 'Dr. Boss' } }, errors });
            act(() => post.mock.calls[0][2]?.onError?.(errors));
            rerender(pageNode(props));

            expect(screen.queryByRole('dialog')).toBeNull();
            expect(
                within(screen.getByRole('alert')).getByText(words),
            ).toBeInTheDocument();
        },
    );

    it('stays open when the page was open too long and nothing was done', async () => {
        const props = { swapDecisions: [accepted] };
        const { rerender } = page(props);
        await press('Approve the request of Dr. Karim Uddin');
        await press('Approve', screen.getByRole('dialog'));

        const errors = { expired: '' };
        setPageProps({ auth: { user: { name: 'Dr. Boss' } }, errors });
        act(() => post.mock.calls[0][2]?.onError?.(errors));
        rerender(pageNode(props));

        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('waits for the answer of the colleague', () => {
        page({ swapDecisions: [waiting] });

        expect(
            screen.getByText(
                'Dr. Rafi Khan has not answered yet. You can decide after the answer.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Approve/ })).toBeNull();
    });
});
