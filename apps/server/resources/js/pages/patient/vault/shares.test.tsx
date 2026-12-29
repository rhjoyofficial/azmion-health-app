// PA-59, "My shares" (plan-WP-18 decisions 41 and 46, CR-29): who can open what and until when, a stop
// in one tap, a later end, and the trace of a share that is over.
import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import VaultShares from './shares';

/* oxlint-disable typescript/unbound-method */
const visit = vi.mocked(router.visit);
const post = vi.mocked(router.post);
/* oxlint-enable typescript/unbound-method */
const states = vaultPageStates['patient/vault/shares'];
const full = states.full.props;
const vault = '/app/people/p1/vault';

type Callbacks = {
    onSuccess: (page: object) => void;
    onError: (errors: Record<string, string>) => void;
    onFinish: () => void;
};

const page = { props: { errors: {} } };
const live = () => screen.getByRole('list', { name: 'Shared now' });

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-24T06:00:00Z'),
    });
    signedIn({}, `${vault}/shares`);
});

afterEach(() => {
    vi.useRealTimers();
});

describe.each(looks)('my shares, %s, %s', (locale, theme) => {
    it.each(['full', 'empty', 'expired'] as const)(
        'has no axe violation: %s',
        async (name) => {
            wear(theme);

            const { container } = renderKit(
                <VaultShares {...states[name].props} />,
                { locale },
            );

            await expectNoAxeViolations(container);
        },
    );
});

describe('my shares', () => {
    it('says which doctor can open which papers, and until when', () => {
        renderKit(<VaultShares {...full} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'My shares' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/health records of Rahima Begum/),
        ).toBeVisible();
        expect(
            within(live()).getByRole('heading', { name: 'Dr. Anwar Hossain' }),
        ).toBeInTheDocument();
        expect(live()).toHaveTextContent('BMDC registration no. SAMPLE-1001');
        expect(live()).toHaveTextContent('Shared until 27/12/2026 10:00 am');
        expect(live()).toHaveTextContent('Blood test');
        expect(live()).toHaveTextContent(
            'Shared by Rahima Begum on 20/12/2026',
        );
        expect(
            screen.getByRole('link', { name: 'Share with a doctor' }),
        ).toHaveAttribute('href', `${vault}/shares/new`);
    });

    it('stops one paper in one tap, without a question', async () => {
        renderKit(<VaultShares {...full} />);

        const stop = within(live()).getAllByRole('button', {
            name: 'Stop sharing',
        });

        expect(stop[1]).toHaveAccessibleDescription('X-ray of the left hand');
        await userEvent.click(stop[1]);

        const [url, options] = visit.mock.lastCall ?? [];

        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(url).toBe(`${vault}/shares/g2`);
        expect(options).toMatchObject({ method: 'delete' });
        // A second tap while the first is on its way sends nothing.
        await userEvent.click(stop[0]);
        expect(visit).toHaveBeenCalledTimes(1);

        act(() => {
            const { onSuccess, onFinish } = options as unknown as Callbacks;
            onSuccess(page);
            onFinish();
        });
        expect(
            screen
                .getByText('The sharing has stopped.')
                .closest('[role=status]'),
        ).not.toBeNull();
    });

    it('does not say "stopped" for a stop the server refused', async () => {
        renderKit(<VaultShares {...full} />);
        await userEvent.click(
            within(live()).getAllByRole('button', { name: 'Stop sharing' })[0],
        );
        act(() => {
            const { onSuccess, onFinish } = visit.mock
                .lastCall![1] as unknown as Callbacks;
            onSuccess({ props: { problem: { code: 'locked' } } });
            onFinish();
        });

        expect(
            screen.queryByText('The sharing has stopped.'),
        ).not.toBeInTheDocument();
    });

    it('stops everything for a doctor, also when the papers have two ends', async () => {
        const [row] = full.live;
        const one = { ...row, papers: row.papers.slice(0, 1) };
        const { unmount } = renderKit(<VaultShares {...full} />);
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Stop everything for this doctor',
            }),
        );
        expect(visit.mock.lastCall?.[0]).toBe(`${vault}/shares/doctors/d1`);
        unmount();

        // One paper, one end: the stop of the paper says it all.
        const single = renderKit(<VaultShares {...full} live={[one]} />);
        expect(
            screen.queryByRole('button', { name: /Stop everything/ }),
        ).not.toBeInTheDocument();
        single.unmount();

        renderKit(
            <VaultShares
                {...full}
                live={[
                    one,
                    {
                        ...row,
                        endsAt: '2026-12-30T04:00:00Z',
                        papers: row.papers.slice(1),
                    },
                ]}
            />,
        );
        expect(
            screen.getAllByRole('button', { name: /Stop everything/ }),
        ).toHaveLength(2);
    });

    it('gives a share a later end, and offers no earlier one', async () => {
        renderKit(<VaultShares {...full} />);
        await userEvent.click(
            within(live()).getAllByRole('button', { name: 'Extend' })[0],
        );

        const sheet = within(
            screen.getByRole('dialog', { name: 'Extend this share' }),
        );

        // The share ends in 70 hours.
        expect(
            sheet
                .getAllByRole('radio')
                .map((radio) => radio.id.split('-').at(-1)),
        ).toEqual(['72', '168', '720', 'day']);
        await userEvent.click(sheet.getByRole('button', { name: 'Extend' }));
        expect(sheet.getByText('Choose how long.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();

        await userEvent.click(sheet.getByRole('radio', { name: '7 days' }));
        expect(
            sheet.getByText('Ends on 31/12/2026 12:00 pm'),
        ).toBeInTheDocument();
        await userEvent.click(sheet.getByRole('button', { name: 'Extend' }));

        const [url, data, options] = post.mock.lastCall ?? [];

        expect(url).toBe(`${vault}/shares/g1/extend`);
        expect(data).toEqual({ ends_at: '2026-12-31T06:00:00.000Z' });
        act(() => {
            const { onSuccess, onFinish } = options as unknown as Callbacks;
            onSuccess(page);
            onFinish();
        });
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        expect(
            screen
                .getByText('The share has a new end.')
                .closest('[role=status]'),
        ).not.toBeNull();
    });

    it.each([
        ['one day ahead', '2026-12-25T06:00:00Z'],
        ['one day behind', '2026-12-23T06:00:00Z'],
    ])(
        'offers and says the same later ends on a device that is %s',
        async (_what, device) => {
            vi.setSystemTime(new Date(device));
            renderKit(<VaultShares {...full} />);
            await userEvent.click(
                within(live()).getAllByRole('button', { name: 'Extend' })[0],
            );
            const sheet = within(screen.getByRole('dialog'));

            expect(
                sheet
                    .getAllByRole('radio')
                    .map((radio) => radio.id.split('-').at(-1)),
            ).toEqual(['72', '168', '720', 'day']);
            await userEvent.click(sheet.getByRole('radio', { name: '7 days' }));
            expect(
                sheet.getByText('Ends on 31/12/2026 12:00 pm'),
            ).toBeInTheDocument();
        },
    );

    it('keeps the form open with the words about a refused end', async () => {
        renderKit(<VaultShares {...full} />);
        await userEvent.click(
            within(live()).getAllByRole('button', { name: 'Extend' })[0],
        );
        const sheet = within(screen.getByRole('dialog'));
        await userEvent.click(
            sheet.getByRole('radio', { name: 'Choose the last day' }),
        );
        await userEvent.type(sheet.getByLabelText(/Last day/), '31/12/2026');
        await userEvent.click(sheet.getByRole('button', { name: 'Extend' }));
        expect(post.mock.lastCall?.[1]).toEqual({
            ends_at: '2026-12-31T17:59:00.000Z',
        });
        act(() => {
            const { onError, onFinish } = post.mock
                .lastCall![2] as unknown as Callbacks;
            onError({ ends_at: 'This end is too late.' });
            onFinish();
        });

        expect(sheet.getByText('This end is too late.')).toBeInTheDocument();
    });

    // Third walk, W1: the form said one end and the database held a later one. What is shown is what is sent.
    describe('the end that is shown is the end that is sent', () => {
        const MINUTE = 60_000;
        const wait = (minutes: number) =>
            act(() => {
                vi.advanceTimersByTime(minutes * MINUTE);
            });
        const sheet = () => within(screen.getByRole('dialog'));
        const showsEnd = (end: string) =>
            expect(sheet().getByText(`Ends on ${end}`)).toBeInTheDocument();
        const pressExtend = () =>
            fireEvent.click(sheet().getByRole('button', { name: 'Extend' }));
        const answer = (run: (callbacks: Callbacks) => void) =>
            act(() => {
                const callbacks = post.mock
                    .lastCall![2] as unknown as Callbacks;
                run(callbacks);
                callbacks.onFinish();
            });
        const openForm = (length: string) => {
            const shown = renderKit(<VaultShares {...full} />);
            fireEvent.click(
                within(live()).getAllByRole('button', { name: 'Extend' })[0],
            );
            fireEvent.click(sheet().getByRole('radio', { name: length }));

            return shown;
        };

        beforeEach(() => {
            vi.useFakeTimers({ now: new Date('2026-12-24T06:00:00Z') });
        });

        afterEach(() => {
            vi.restoreAllMocks();
        });

        it.each([
            ['3 days', '27/12/2026 12:00 pm', '2026-12-27T06:00:00.000Z'],
            ['7 days', '31/12/2026 12:00 pm', '2026-12-31T06:00:00.000Z'],
            ['30 days', '23/01/2027 12:00 pm', '2027-01-23T06:00:00.000Z'],
        ])('sends the moment of %s, not a length', (length, end, sentEnd) => {
            openForm(length);
            showsEnd(end);
            pressExtend();

            expect(post.mock.lastCall?.[1]).toEqual({ ends_at: sentEnd });
        });

        it('moves on with every minute the form lies open', () => {
            openForm('7 days');
            wait(3);
            showsEnd('31/12/2026 12:03 pm');
            pressExtend();

            expect(post.mock.lastCall?.[1]).toEqual({
                ends_at: '2026-12-31T06:03:00.000Z',
            });
        });

        it('sends what the person has read, also when the minute has just changed', () => {
            openForm('7 days');
            const read = performance.now();
            vi.spyOn(performance, 'now').mockReturnValue(read + 1.5 * MINUTE);
            pressExtend();
            showsEnd('31/12/2026 12:00 pm');

            expect(post.mock.lastCall?.[1]).toEqual({
                ends_at: '2026-12-31T06:00:00.000Z',
            });
        });

        it('stays at what was sent while the answer is on its way, and is counted anew after a refusal', () => {
            openForm('7 days');
            pressExtend();
            wait(3);
            showsEnd('31/12/2026 12:00 pm');

            answer(({ onError }) =>
                onError({ ends_at: 'This end is too late.' }),
            );
            expect(
                sheet().getByText('This end is too late.'),
            ).toBeInTheDocument();
            showsEnd('31/12/2026 12:03 pm');
        });

        it('stands still while nobody can see the page, and is right again when somebody does', () => {
            const hidden = vi
                .spyOn(document, 'hidden', 'get')
                .mockReturnValue(true);
            openForm('7 days');
            wait(3);
            showsEnd('31/12/2026 12:00 pm');

            hidden.mockReturnValue(false);
            act(() => {
                document.dispatchEvent(new Event('visibilitychange'));
            });
            showsEnd('31/12/2026 12:03 pm');
        });
    });

    it('says that a share has the longest time already', async () => {
        renderKit(
            <VaultShares
                {...full}
                // The time of the server goes on while the page opens: a minute more than 30 days from its `now`.
                live={[{ ...full.live[0], endsAt: '2027-01-23T06:01:00Z' }]}
            />,
        );
        await userEvent.click(
            within(live()).getAllByRole('button', { name: 'Extend' })[0],
        );

        const sheet = within(screen.getByRole('dialog'));

        expect(
            sheet.getByText('This share already has the longest time.'),
        ).toBeInTheDocument();
        expect(
            sheet.queryByRole('button', { name: 'Extend' }),
        ).not.toBeInTheDocument();
    });

    it('keeps the trace of an ended share, also of a paper that is deleted since', () => {
        renderKit(<VaultShares {...states.expired.props} />);

        expect(
            screen.getByText('No doctor can open these papers now'),
        ).toBeInTheDocument();

        const ended = screen.getByRole('region', {
            name: 'Ended in the last 30 days',
        });

        expect(ended).toHaveTextContent('Dr. Selina Akter');
        expect(ended).toHaveTextContent('X-ray of the left hand');
        expect(ended).toHaveTextContent('A deleted paper');
        expect(ended).toHaveTextContent('Shared by Rahima Begum');
        expect(ended).toHaveTextContent(
            'From 10/12/2026 10:00 am to 10/12/2026 10:01 am',
        );
        expect(within(ended).queryByRole('button')).not.toBeInTheDocument();
    });

    it('can still stop a share whose doctor, paper or sharer has no name any more', async () => {
        const [row] = full.live;
        renderKit(
            <VaultShares
                {...full}
                live={[
                    {
                        ...row,
                        doctorName: null,
                        doctorNumber: null,
                        papers: [
                            {
                                ...row.papers[0],
                                title: null,
                                sharedByName: null,
                            },
                        ],
                    },
                ]}
            />,
        );

        expect(live()).toHaveTextContent('A doctor who is no longer listed');
        expect(live()).toHaveTextContent('A paper without a name');
        expect(live()).toHaveTextContent('Shared on 20/12/2026');
        await userEvent.click(
            within(live()).getByRole('button', { name: 'Stop sharing' }),
        );
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('says when nothing was ever shared', () => {
        renderKit(<VaultShares {...states.empty.props} />);

        expect(
            screen.getByText('No doctor can open these papers now'),
        ).toBeInTheDocument();
        expect(screen.queryByText(/last 30 days/)).not.toBeInTheDocument();
    });
});
