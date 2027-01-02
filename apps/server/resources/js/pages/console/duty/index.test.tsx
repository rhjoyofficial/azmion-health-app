// The duty desk (plan-WP-12 decisions 38 to 40, group G): four looks axe clean, the offer with its clock and two answers, the ring, the
// patient after the yes, and a page that keeps asking.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { forgetTimes } from '@/kit/booking/held-seconds';
import { forgetRings } from '@/kit/duty/use-ring';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SharedDutyAlerts } from '@/types/auth';
import type { DutyDeskPage } from '@/types/queue-pages';
import DutyDesk from './index';
import { desk, offer, patient, waitingValue } from './samples';

const live = vi.hoisted(() => ({
    news: undefined as undefined | (() => void),
    channel: '',
}));

vi.mock('@/lib/echo', () => ({
    useEcho: (channel: string, _event: string, news: () => void) => {
        Object.assign(live, { channel, news });
    },
}));

type Options = {
    only?: string[];
    headers?: Record<string, string>;
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onNetworkError?: () => boolean;
    onFinish?: () => void;
};

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const lastReload = () => reload.mock.lastCall?.[0] as unknown as Options;
const lastPost = () => post.mock.lastCall?.[2] as unknown as Options;
const button = (key: string) =>
    screen.getByRole('button', { name: w('en', key) });
const pass = (ms: number) =>
    act(() => {
        vi.advanceTimersByTime(ms);
    });
const show = (props: Partial<DutyDeskPage> = {}) =>
    renderKit(<DutyDesk {...desk} {...props} />);

/** What the frame of the console shares: the dangerous values that nobody has taken yet. */
const withValues = (dutyAlerts: SharedDutyAlerts | null) =>
    setPageProps(
        {
            auth: { user: { name: 'Dr. Karim' } },
            ...(dutyAlerts === null ? {} : { dutyAlerts }),
        },
        '/console/duty',
    );
const press = () =>
    act(async () => {
        fireEvent.pointerUp(document.body);
        await Promise.resolve();
    });
const MINUTE = 60_000;

/** The ring: how many tones were started. */
let tones = 0;

class FakeSound {
    state = 'running';
    currentTime = 0;
    destination = {};
    resume = () => Promise.resolve();
    close = () => Promise.resolve();
    createOscillator = () => ({
        frequency: { value: 0 },
        connect: (next: unknown) => next,
        start: () => {
            tones += 1;
        },
        stop: () => undefined,
    });
    createGain = () => ({
        gain: {
            setValueAtTime: () => undefined,
            exponentialRampToValueAtTime: () => undefined,
        },
        connect: (next: unknown) => next,
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    vi.stubGlobal('AudioContext', FakeSound);
    forgetTimes();
    tones = 0;
    forgetRings();
    withValues(null);
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the duty desk, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['quiet', {}],
            ['with an offer', { offer }],
            ['with a patient', { patient, switch: 'busy' as const }],
            ['without a shift', { shiftEndsAt: null, switch: null }],
        ])('stands, %s, axe clean', async (_state, props) => {
            vi.useRealTimers();
            applyTheme(theme);
            const { container } = renderKit(
                <DutyDesk {...desk} {...props} lineUrl="/console/duty/queue" />,
                { locale },
            );

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'duty_desk.title'),
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('the offer', () => {
    it('takes the focus, counts by the clock of the server, and says nothing of the patient', () => {
        show({ offer });

        expect(
            screen.getByRole('heading', { name: 'A patient for you' }),
        ).toHaveFocus();
        expect(screen.getByRole('timer')).toHaveTextContent('30');
        pass(12_000);
        expect(screen.getByRole('timer')).toHaveTextContent('18');
        expect(
            screen.getByText('20 seconds left to answer'),
        ).toBeInTheDocument();
    });

    it('takes a yes and a no, one press each', () => {
        show({ offer });
        fireEvent.click(button('duty_desk.offer.accept'));
        fireEvent.click(button('duty_desk.offer.accept'));
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.lastCall?.[0]).toBe(offer.acceptUrl);

        act(() => lastPost().onFinish?.());
        fireEvent.click(button('duty_desk.offer.decline'));
        expect(post.mock.lastCall?.[0]).toBe(offer.declineUrl);
    });

    it('can not be answered once the time is over, and asks what is now', () => {
        show({ offer });
        pass(30_500);

        expect(button('duty_desk.offer.accept')).toBeDisabled();
        expect(button('duty_desk.offer.decline')).toBeDisabled();
        expect(screen.getAllByText(/The time is over/)).not.toHaveLength(0);
        expect(reload).toHaveBeenCalled();
    });

    it('keeps the words of a refusal while the page goes on asking', () => {
        show({ offer });
        fireEvent.click(button('duty_desk.offer.accept'));
        act(() => {
            lastPost().onError?.({ form: 'This offer is no longer yours.' });
            lastPost().onFinish?.();
        });
        act(() => lastReload().onSuccess?.({}));

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This offer is no longer yours.',
        );
    });
});

describe('the ring', () => {
    it('rings only after a press on the page, and until the offer is answered', async () => {
        const view = show();
        expect(button('duty_desk.sound.on')).toBeInTheDocument();
        view.rerender(<DutyDesk {...desk} offer={offer} />);
        pass(3_500);
        expect(tones).toBe(0);

        await act(async () => {
            fireEvent.pointerUp(document.body);
            await Promise.resolve();
        });
        expect(tones).toBe(2);
        pass(3_000);
        expect(tones).toBe(4);

        view.rerender(<DutyDesk {...desk} />);
        pass(9_000);
        expect(tones).toBe(4);
        expect(
            screen.getByText(w('en', 'duty_desk.sound.ready')),
        ).toBeInTheDocument();
    });
});

describe('a dangerous value', () => {
    const word = w('en', 'duty_desk.alerts.one');
    const line = () => screen.queryByText(word);

    it('that comes while the desk stands open is a word with a way there, and a ring of its own', async () => {
        const view = show();
        await press();
        expect(line()).toBeNull();

        withValues(waitingValue);
        view.rerender(<DutyDesk {...desk} />);

        expect(screen.getByRole('alert')).toHaveTextContent(word);
        expect(
            screen.getByRole('link', {
                name: w('en', 'duty_desk.alerts.open'),
            }),
        ).toHaveAttribute('href', '/console/critical-alerts');
        // Three tones and not two: who hears it knows that it is not a patient in the line.
        expect(tones).toBe(3);
        pass(30_000);
        expect(tones).toBe(15);
    });

    it('rings again after the minutes a doctor has to take it, and at once for the next one', async () => {
        withValues(waitingValue);
        const view = show();
        await press();
        pass(14 * MINUTE);
        expect(tones).toBe(15);
        pass(MINUTE + 30_000);
        expect(tones).toBe(30);

        withValues({
            ...waitingValue,
            waiting: 2,
            newestAt: '2027-01-15T06:20:00Z',
        });
        view.rerender(<DutyDesk {...desk} />);
        expect(tones).toBe(33);
        expect(
            screen.getByText('2 dangerous values are waiting'),
        ).toBeInTheDocument();
    });

    it('is still when somebody has taken it', async () => {
        withValues(waitingValue);
        const view = show();
        await press();
        withValues(null);
        view.rerender(<DutyDesk {...desk} />);
        const before = tones;
        pass(20 * MINUTE);

        expect(tones).toBe(before);
        expect(line()).toBeNull();
    });

    it('does not ring into a call: the word alone', async () => {
        withValues({ ...waitingValue, isInCall: true });
        const view = show({ patient, switch: 'busy' });
        await press();
        pass(MINUTE);
        expect(tones).toBe(0);
        expect(line()).toBeInTheDocument();

        withValues(waitingValue);
        view.rerender(<DutyDesk {...desk} />);
        expect(tones).toBe(3);
    });

    it('makes no sound while the sound is not on, and shows the word', () => {
        withValues(waitingValue);
        show();
        pass(MINUTE);

        expect(tones).toBe(0);
        expect(line()).toBeInTheDocument();
        expect(button('duty_desk.sound.on')).toBeInTheDocument();
    });

    it('lets the patient of an offer ring first, and rings after the answer', async () => {
        withValues(waitingValue);
        const view = show({ offer });
        await press();
        expect(tones).toBe(2);
        view.rerender(<DutyDesk {...desk} />);

        expect(tones).toBe(5);
    });

    it('does not ring anew when the doctor comes back to the desk', async () => {
        withValues(waitingValue);
        const first = show();
        await press();
        pass(30_000);
        first.unmount();
        show();
        await press();
        pass(30_000);

        expect(tones).toBe(15);
    });

    it('shows a supervisor without a shift the word, and does not ring', async () => {
        withValues(waitingValue);
        show({ shiftEndsAt: null, switch: null });
        await press();
        pass(MINUTE);

        expect(line()).toBeInTheDocument();
        expect(tones).toBe(0);
    });
});

describe('the patient after the yes', () => {
    it('shows name, signs and the form, and takes the focus of the button that is gone', () => {
        const view = show({ offer });
        fireEvent.click(button('duty_desk.offer.accept'));
        act(() => {
            lastPost().onSuccess?.({});
            lastPost().onFinish?.();
        });
        view.rerender(<DutyDesk {...desk} switch="busy" patient={patient} />);

        expect(
            screen.getByRole('heading', { name: patient.name! }),
        ).toHaveFocus();
        expect(screen.getByText('Chest pain')).toBeInTheDocument();
        expect(
            screen.getByRole('link', {
                name: w('en', 'duty_desk.patient.open'),
            }),
        ).toHaveAttribute('href', '/console/bookings/b-1');
        fireEvent.click(button('duty_desk.patient.finish'));
        expect(post.mock.lastCall?.[0]).toBe(patient.finishUrl);
    });

    it('leads into the call as a page of its own: only its own answer allows the camera', () => {
        show({
            patient: {
                ...patient,
                callUrl: '/console/consults/c1/call',
                finishUrl: null,
            },
        });
        const link = screen.getByRole('link', {
            name: w('en', 'duty_desk.patient.call'),
        });

        expect(link).toHaveAttribute('href', '/console/consults/c1/call');
        // The browser goes there itself; a visit of ours would have stopped it.
        expect(fireEvent.click(link)).toBe(true);
        expect(
            screen.queryByText(w('en', 'duty_desk.patient.no_call')),
        ).toBeNull();
    });

    it('has no practice button elsewhere, and says so when no sign was ticked', () => {
        show({
            patient: { ...patient, finishUrl: null, signs: [], name: null },
        });

        expect(
            screen.queryByRole('button', {
                name: w('en', 'duty_desk.patient.finish'),
            }),
        ).toBeNull();
        expect(
            screen.getByText('No danger sign was ticked.'),
        ).toBeInTheDocument();
        expect(screen.getByText('Patient without a name')).toBeInTheDocument();
    });
});

describe('a page that stays fresh', () => {
    it('asks every ten seconds, as a page and not as a person', () => {
        show();
        pass(10_000);

        expect(reload).toHaveBeenCalledTimes(1);
        expect(lastReload().headers).toEqual({ 'X-Dorodi-Poll': '1' });
        expect(lastReload().only).toEqual(
            expect.arrayContaining([
                'serverNow',
                'offer',
                'patient',
                'dutyAlerts',
                'menuCounts',
            ]),
        );
        pass(3_000);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('asks at once when the live line has news, once for a burst', async () => {
        vi.useRealTimers();
        show();
        await vi.waitFor(() => expect(live.channel).toBe('doctors.d-1'));
        live.news?.();
        live.news?.();
        await vi.waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('says that it is old after two questions without an answer, and no more after the next answer', () => {
        show();
        const title = w('en', 'duty_desk.stale.title');
        for (let i = 0; i < 2; i += 1) {
            pass(10_000);
            act(() => {
                lastReload().onNetworkError?.();
                lastReload().onFinish?.();
            });
        }

        expect(screen.getByText(title)).toBeInTheDocument();
        fireEvent.click(button('duty_desk.stale.again'));
        act(() => lastReload().onSuccess?.({}));
        expect(screen.queryByText(title)).toBeNull();
    });

    it('drops a question that hangs, and asks again', () => {
        show();
        pass(20_000);
        expect(reload).toHaveBeenCalledTimes(2);
    });
});

it('leads to the line only when the server says so, and to the shifts without one', () => {
    const view = show();
    const name = w('en', 'duty_desk.now.line');
    expect(screen.queryByRole('link', { name })).toBeNull();
    view.rerender(<DutyDesk {...desk} lineUrl="/console/duty/queue" />);
    expect(screen.getByRole('link', { name })).toHaveAttribute(
        'href',
        '/console/duty/queue',
    );
    view.rerender(<DutyDesk {...desk} shiftEndsAt={null} switch={null} />);
    expect(
        screen.getByRole('link', { name: w('en', 'duty_desk.closed.shifts') }),
    ).toHaveAttribute('href', '/console/shifts');
});

it('locks the switch while the doctor has a patient', () => {
    show({ patient, switch: 'busy' });
    expect(
        screen.getByText(/You are with a patient\. You can change this/),
    ).toBeInTheDocument();
});
