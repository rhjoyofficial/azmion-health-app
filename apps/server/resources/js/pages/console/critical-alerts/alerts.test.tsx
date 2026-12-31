// The desk of the critical value alerts (plan-WP-18 decisions 32 to 34 and 38): the list names nobody, one press takes an alert, and
// the number to call comes only when it is asked for.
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
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import {
    dutyAlerts,
    joinedAlert,
    leftAlert,
    ownAlert,
    waitingAlert,
} from '@/kit/test/vault-value-pages';
import List from './index';
import Show from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const desk = '/console/critical-alerts';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, desk);
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(looks)('the desk of the alerts, %s, %s', (locale, theme) => {
    it.each([
        ['the list', <List key="1" {...dutyAlerts} />],
        ['one that waits', <Show key="2" {...waitingAlert} />],
        ['the own one', <Show key="3" {...ownAlert} />],
        ['one that was left', <Show key="4" {...leftAlert} />],
        ['one with two values', <Show key="5" {...joinedAlert} />],
    ])('has no axe violation: %s', async (_name, page) => {
        wear(theme);
        const { container } = renderKit(page, { locale });
        await expectNoAxeViolations(container);
    });
});

describe('the list', () => {
    it('says how long an alert waits, and first that the app reached nobody', () => {
        renderKit(<List {...dutyAlerts} />);
        const [first, second] = within(
            screen.getByRole('list', { name: 'Critical value alerts' }),
        ).getAllByRole('listitem');

        expect(first).toHaveTextContent('11 minutes left');
        expect(first).toHaveTextContent('Waits for a doctor');
        expect(second).toHaveTextContent(
            /The app reached nobody: please call.*the patient was warned/,
        );
        expect(document.body).not.toHaveTextContent('6.80');
    });

    it('says why it is empty when the shift is over', () => {
        renderKit(<List {...dutyAlerts} alerts={[]} isOnDuty={false} />);

        expect(screen.getByText('You are not on duty now')).toBeInTheDocument();
        expect(screen.queryByText('No alert waits now')).toBeNull();
    });
});

describe('one alert', () => {
    it('is taken with one press', async () => {
        renderKit(<Show {...waitingAlert} />);
        expect(screen.queryByText('Show the number')).toBeNull();
        expect(screen.queryByText('Write the outcome')).toBeNull();
        await userEvent.click(
            screen.getByRole('button', {
                name: 'I have seen it and take it',
            }),
        );

        expect(post).toHaveBeenCalledWith(
            `${desk}/a1/acknowledge`,
            {},
            expect.anything(),
        );
    });

    it('takes over from the doctor the page showed', async () => {
        renderKit(<Show {...leftAlert} />);
        expect(screen.getByText('Rang three times.')).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', { name: 'Take over' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${desk}/a1/take-over`,
            { seen_doctor_id: 'u1' },
            expect.anything(),
        );
    });

    it('wants a note for a false alarm, and sends it', async () => {
        renderKit(<Show {...ownAlert} />);
        const write = screen.getByRole('button', {
            name: 'Write the outcome',
        });
        await userEvent.click(write);
        expect(screen.getByText('Choose the outcome.')).toBeInTheDocument();

        await userEvent.click(
            screen.getByRole('radio', { name: /False alarm/ }),
        );
        await userEvent.click(write);
        expect(post).not.toHaveBeenCalled();

        await userEvent.type(screen.getByLabelText(/^Note/), 'Typed wrong');
        await userEvent.click(write);
        expect(post).toHaveBeenCalledWith(
            `${desk}/a1/outcome`,
            { outcome: 'false_alarm', note: 'Typed wrong' },
            expect.anything(),
        );
    });

    it('calls in the app with one press, and only for the doctor who has it', async () => {
        const { unmount } = renderKit(<Show {...waitingAlert} />);
        expect(
            screen.queryByRole('button', { name: 'Call in the app' }),
        ).toBeNull();
        unmount();

        renderKit(<Show {...ownAlert} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Call in the app' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${desk}/a1/call`,
            {},
            expect.anything(),
        );
    });

    it('shows the number only after the press, and whose it is', async () => {
        const fetch = vi.fn(async () =>
            Response.json({
                data: {
                    number: '+8801711000001',
                    whose: 'Karim Uddin',
                    isOwn: false,
                },
            }),
        );
        vi.stubGlobal('fetch', fetch);
        renderKit(<Show {...ownAlert} />);
        expect(document.body).not.toHaveTextContent('01711');
        await userEvent.click(
            screen.getByRole('button', { name: 'Show the number' }),
        );

        expect(
            await screen.findByRole('link', { name: /01711/ }),
        ).toHaveAttribute('href', 'tel:+8801711000001');
        expect(
            screen.getByText('The number of Karim Uddin, not of the patient'),
        ).toBeInTheDocument();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('shows the value that joined the alert as the latest one, beside the first', () => {
        renderKit(<Show {...joinedAlert} />);

        const latest = screen.getByRole('region', {
            name: 'The latest value',
        });
        expect(latest).toHaveTextContent('7.4');
        expect(latest).not.toHaveTextContent('6.80');
        expect(
            screen.getByRole('region', { name: 'The first value' }),
        ).toHaveTextContent('6.80');
    });

    it('has no way to the report and says that the side of the patient typed the value', () => {
        renderKit(<Show {...ownAlert} />);

        expect(
            screen.getByText(/Entered on the side of the patient/),
        ).toBeInTheDocument();
        expect(
            screen
                .getAllByRole('link')
                .filter((link) => link.getAttribute('href')?.includes('items')),
        ).toEqual([]);
    });
});
