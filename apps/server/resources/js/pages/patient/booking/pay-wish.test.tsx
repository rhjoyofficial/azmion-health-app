// A payment is a WISH of one press on "Pay" (WALK-W12A-3, finding 1). Before it goes out the words are saved and the recording is
// sent, and until then everything else the person does ends it for good. Every way it can end, at every step it can wait at.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { UserEvent } from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { forgetPayments } from '@/kit/booking/pay-desk';
import { playMicrophone } from '@/kit/booking/played-microphone';
import { PAGE, consentStep, stepsPage } from '@/kit/booking/test-fixtures';
import {
    lastVisit,
    lineDies,
    serverAnswers,
    serverFails,
    serverRefuses,
    visit,
    visitEnds,
} from '@/kit/booking/visits';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BookingStepsPage } from '@/types/booking-pages';
import BookingSteps from './steps';

const given: BookingStepsPage = {
    ...stepsPage,
    consent: { ...consentStep, state: 'given', giveUrl: null },
};
const word = (key: string) => w('en', `booking_steps.${key}`);

/** The box that says nobody knows whether the money arrived: a doubt in orange, never a failure in red. */
function doubt(): HTMLElement {
    const box = screen
        .getByText(w('en', 'booking_steps.doubt.payment'))
        .closest<HTMLElement>('[role="status"]')!;

    expect(box).toHaveAttribute('data-tone', 'warning');

    return box;
}
const button = (key: string) => screen.getByRole('button', { name: word(key) });
const problem = () => screen.getByRole('textbox', { name: /What is wrong/ });
const paid = () =>
    visit.mock.calls.filter(([url]) => (url as string).endsWith('/pay')).length;
const sentTo = () => visit.mock.calls.map(([url]) => url);
const saved = {
    intake: {
        ...stepsPage.intake!,
        version: 'v1',
        answers: [{ question: 'problem', answer: 'Fever' }],
    },
};
type View = ReturnType<typeof renderKit>;

beforeEach(() => {
    visit.mockReset();
    // oxlint-disable-next-line typescript/unbound-method
    vi.mocked(router.on).mockClear();
    signedIn({}, PAGE);
    playMicrophone();
});
afterEach(() => {
    vi.unstubAllGlobals();
    // This window remembers a payment that nobody has seen the answer of.
    forgetPayments();
    document.querySelectorAll('[data-played]').forEach((one) => one.remove());
});

async function opened(records: boolean) {
    const user = userEvent.setup();
    const view = renderKit(<BookingSteps {...given} />);

    if (records) {
        await user.click(button('voice.start'));
        await user.click(button('voice.stop'));
    }
    await user.type(problem(), 'Fever');

    return { user, view };
}

/** Where the wish waits, and what goes out next when nobody stops it. */
const places = {
    'before the recording': async () => {
        const all = await opened(true);

        await all.user.click(button('pay.practice_paid'));
        await all.user.click(button('pay.unsent_send'));
        expect(sentTo()).toEqual([`${PAGE}/intake`]);

        return all;
    },
    'before the payment, the words on their way': async () => {
        const all = await opened(false);

        await all.user.click(button('pay.practice_paid'));
        expect(sentTo()).toEqual([`${PAGE}/intake`]);

        return all;
    },
    'before the payment, the recording on its way': async () => {
        const all = await opened(true);

        await all.user.click(button('pay.practice_paid'));
        await all.user.click(button('pay.unsent_send'));
        serverAnswers(saved);
        expect(sentTo()).toEqual([`${PAGE}/intake`, `${PAGE}/voice-note`]);

        return all;
    },
};

/** What the page listens for before another visit starts. */
function anotherVisit(method: 'get' | 'post', path: string) {
    const event = {
        detail: {
            visit: {
                method,
                url: new URL(path, window.location.origin),
                async: false,
                prefetch: false,
            },
        },
    };

    act(() => {
        // oxlint-disable-next-line typescript/unbound-method
        vi.mocked(router.on).mock.calls.forEach(([name, hears]) => {
            if (name === 'before') {
                (hears as (one: object) => unknown)(event);
            }
        });
    });
}

/** "Start recording", or "Record again" where one is made. */
const recorder = () =>
    screen
        .getAllByRole('button')
        .find((one) =>
            [word('voice.start'), word('voice.again')].includes(
                one.textContent ?? '',
            ),
        )!;

const windowOpens = (role: string) => {
    const box = document.createElement('div');

    box.setAttribute('role', role);
    box.dataset.state = 'open';
    box.dataset.played = 'yes';
    box.tabIndex = -1;
    document.body.append(box);

    return box;
};

/** Each of them ends it. The page stays, except for the last ones. */
const ways: Record<string, (user: UserEvent, view: View) => unknown> = {
    '"Stop"': (user) => user.click(button('pay.stop')),
    '"Let this time go"': (user) => user.click(button('let_go.button')),
    '"Start recording"': (user) => user.click(recorder()),
    'typing again': (user) => user.type(problem(), ' since Friday'),
    'a choice in the form': (user) =>
        user.click(screen.getByRole('radio', { name: 'A few days' })),
    // One of the browser: the menu of the app is followed in pay-slow-line.browser.test.tsx.
    'a link': () =>
        fireEvent.click(
            screen.getByRole('link', { name: 'Emergency: call 999' }),
        ),
    '"Back" of the browser': () =>
        act(() => {
            window.dispatchEvent(new PopStateEvent('popstate'));
        }),
    'a visit to another page': () => anotherVisit('get', '/app'),
    'another write': () => anotherVisit('post', '/sign-out'),
    'the closing of the window, which the browser asks about': () =>
        act(() => {
            window.dispatchEvent(
                new Event('beforeunload', { cancelable: true }),
            );
        }),
    'the session that ends soon': () => windowOpens('dialog'),
    'a question that opens': () => windowOpens('alertdialog'),
    'a window that is shut again before the next step': () => {
        const box = windowOpens('dialog');

        act(() => box.focus());
        box.remove();
    },
    'the time that runs out': (_user, view) =>
        view.rerender(
            <BookingSteps {...given} serverNow="2027-01-15T06:10:00.000Z" />,
        ),
    // Whoever presses it wants to stop (WALK-W12A-4, 5).
    Escape: (user) => user.keyboard('{Escape}'),
    'the page that goes': (_user, view) => view.unmount(),
};

describe.each(Object.entries(places))('a wish that waits %s', (_name, wait) => {
    it('says what happens, with one button', async () => {
        await wait();

        expect(screen.getByText(word('pay.saving'))).toBeVisible();
        expect(button('pay.stop')).toBeEnabled();
        expect(
            screen.getByRole('button', {
                name: new RegExp(word('pay.practice_paid')),
            }),
        ).toHaveAttribute('aria-disabled', 'true');
        await expectNoAxeViolations();
    });

    it('is paid once when nobody stops it', async () => {
        await wait();

        for (let step = sentTo().length; step < 4; step++) {
            serverAnswers(saved);
        }

        expect(paid()).toBe(1);
    });

    it.each(Object.entries(ways))('is over with %s', async (_way, end) => {
        const { user, view } = await wait();
        const before = sentTo().length;

        // While a recording is on its way the recorder is shut: there is nothing to press.
        if (
            end === ways['"Start recording"'] &&
            recorder().matches(':disabled')
        ) {
            return;
        }

        await end(user, view);

        // The line is slow, and what was on its way arrives now. Nothing else of that press goes out.
        serverAnswers(saved);
        serverAnswers(saved);

        expect(paid()).toBe(0);
        expect(sentTo()).toHaveLength(before);
    });

    it.each([
        ['a refusal', () => serverRefuses({ form: 'No.' })],
        ['a dead line', () => lineDies()],
        ['a server that fails', () => serverFails()],
        ['too many tries', () => serverFails(429)],
        ['another visit in its place', () => visitEnds()],
    ])('is over with %s', async (_way, answer) => {
        await wait();
        // The quiet save before a recording is no reason to stop: the words are asked for once more, before the payment.
        if (
            _name === 'before the recording' &&
            _way !== 'another visit in its place'
        ) {
            answer();
            expect(lastVisit()[0]).toBe(`${PAGE}/voice-note`);
            serverAnswers();
            expect(lastVisit()[0]).toBe(`${PAGE}/intake`);
        }
        answer();
        // It says so, and the button is ready for a new press.
        expect(
            [
                word('pay.stopped_by_page'),
                word('pay.form_not_saved'),
                word('pay.unsent_failed'),
                word('pay.unsent_unknown'),
            ].some((line) => screen.queryByText(line) !== null),
        ).toBe(true);
        expect(button('pay.practice_paid')).toBeEnabled();

        const before = sentTo().length;

        serverAnswers();
        serverAnswers();
        expect(paid()).toBe(0);
        expect(sentTo()).toHaveLength(before);
    });

    it('is over when the answer is another page', async () => {
        await wait();
        serverAnswers(saved, 'patient/booking/show');
        serverAnswers(saved);

        expect(paid()).toBe(0);
        // Let go, over, or paid by somebody of the family. No payment went out here, so there is no doubt about one (WALK-W12A-4, 4).
        expect(screen.queryByText(word('pay.stopped'))).toBeNull();
        expect(document.body).not.toHaveTextContent(word('failed.payment'));
        expect(screen.getByText(word('pay.changed'))).toBeVisible();
        expect(button('pay.practice_paid')).toBeDisabled();
        expect(
            screen.queryByRole('button', { name: word('let_go.button') }),
        ).toBeNull();
        await expectNoAxeViolations();

        const user = userEvent.setup();
        await user.click(button('failed.look_let_go'));
        expect(lastVisit()).toMatchObject([
            window.location.pathname,
            { method: 'get' },
        ]);
        // The steps came again: it can be paid after all.
        serverAnswers();
        expect(screen.queryByText(word('pay.changed'))).toBeNull();
        expect(screen.getByText(word('failed.not_paid'))).toBeVisible();
        expect(button('pay.practice_paid')).toBeEnabled();
    });

    // The person pressed nothing (WALK-W12A-4, 5).
    it.each([
        ['the session that ends soon', ways['the session that ends soon']],
        [
            'a window that is shut again',
            ways['a window that is shut again before the next step'],
        ],
        ['a visit of the page itself', ways['another write']],
    ])('does not say "you stopped" for %s', async (_what, end) => {
        const { user, view } = await wait();

        await end(user, view);
        serverAnswers(saved);
        expect(screen.getByText(word('pay.stopped_by_page'))).toBeVisible();
        expect(screen.queryByText(word('pay.stopped'))).toBeNull();
    });

    it('says what this press did, and pays with a new press', async () => {
        const { user } = await wait();

        await user.click(button('pay.stop'));
        expect(screen.getByText(word('pay.stopped'))).toBeVisible();
        expect(screen.queryByText(word('pay.saving'))).toBeNull();
        await expectNoAxeViolations();
        serverAnswers(saved);
        serverAnswers(saved);
        expect(paid()).toBe(0);

        await user.click(button('pay.practice_paid'));
        if (screen.queryByRole('alertdialog') !== null) {
            await user.click(button('pay.unsent_without'));
        }
        expect(screen.queryByText(word('pay.stopped'))).toBeNull();
        expect(paid()).toBe(1);
    });
});

describe('the question "let this time go"', () => {
    it('opens after the wish has ended, and claims nothing about a payment', async () => {
        const { user } =
            await places['before the payment, the words on their way']();

        await user.click(button('let_go.button'));
        expect(
            screen.getByRole('alertdialog', { name: word('let_go.title') }),
        ).toBeVisible();
        expect(screen.queryByText(word('pay.saving'))).toBeNull();
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
        serverAnswers(saved);
        expect(paid()).toBe(0);
    });
});

describe('a press on "Pay" that the server refused', () => {
    it('says so beside the button, until the next press begins', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.click(button('pay.practice_failed'));
        serverRefuses({ form: 'The practice payment failed.' });

        const said = screen.getByRole('alert');
        expect(said).toHaveTextContent('The practice payment failed.');
        // The button was shut meanwhile, and the browser took the focus off it.
        expect(document.activeElement).toContainElement(said);

        // The next one saves first: the old answer is not about it.
        await user.type(problem(), 'Fever');
        await user.click(button('pay.practice_paid'));
        expect(screen.queryByText('The practice payment failed.')).toBeNull();
        serverFails();
        expect(screen.getByText(word('pay.form_not_saved'))).toBeVisible();
        expect(screen.queryByText('The practice payment failed.')).toBeNull();
    });
});

// The page was open too long: the notice of the server says it, and the press did nothing (ErrorPages::expired).
describe('a press on "Pay" that was not read because the page was too old', () => {
    it('claims nothing, and makes no empty box', async () => {
        const user = userEvent.setup();
        const view = renderKit(<BookingSteps {...given} />);
        await user.click(button('pay.practice_paid'));
        serverRefuses({ expired: '' });

        expect(screen.queryByRole('alert')).toBeNull();
        expect(button('pay.practice_paid')).toBeEnabled();
        expect(button('let_go.button')).toBeEnabled();

        // Nothing went out, so nothing is in doubt when the booking is opened again.
        view.unmount();
        renderKit(<BookingSteps {...given} />);
        expect(screen.queryByText(word('pay.left'))).toBeNull();
    });

    it('leaves an earlier payment as unknown as it was', async () => {
        const user = userEvent.setup();
        const view = renderKit(<BookingSteps {...given} />);
        await user.click(button('pay.practice_paid'));
        lineDies();
        await user.click(button('pay.practice_paid'));
        expect(paid()).toBe(2);
        serverRefuses({ expired: '' });

        expect(screen.getByText(word('lost.payment'))).toBeVisible();
        view.unmount();
        renderKit(<BookingSteps {...given} />);
        expect(screen.getAllByText(word('pay.left'))).toHaveLength(2);
    });

    it('keeps what was typed as not saved', async () => {
        const user = userEvent.setup();
        renderKit(<BookingSteps {...given} />);
        await user.type(problem(), 'Fever');
        await user.click(button('pay.practice_paid'));
        serverRefuses({ expired: '' });

        expect(paid()).toBe(0);
        expect(screen.getByText(word('pay.form_not_saved'))).toBeVisible();
        expect(problem()).toHaveValue('Fever');
    });
});

// The keys themselves are pressed in pay-one-press.browser.test.tsx. Here is what that browser does not do (WALK-W12A-5, 1).
describe('a key that opened the question', () => {
    /** Some browsers give the click of a key a count and a place, as if a mouse had made it. */
    const clickOfKey = (key: string) =>
        fireEvent.click(button(key), { detail: 1, clientX: 90, clientY: 300 });
    const later = () => new Promise((done) => setTimeout(done, 550));

    async function asked() {
        await opened(true);
        await later();
        const pay = button('pay.practice_paid');

        pay.focus();
        fireEvent.keyDown(pay, { key: 'Enter' });
        clickOfKey('pay.practice_paid');
        expect(screen.getByRole('alertdialog')).toBeVisible();
    }

    it('does not answer it while it is held, whatever its click looks like', async () => {
        await asked();
        await later();
        fireEvent.keyDown(button('pay.unsent_send'), {
            key: 'Enter',
            repeat: true,
        });
        clickOfKey('pay.unsent_send');

        expect(screen.getByRole('alertdialog')).toBeVisible();
        expect(visit).not.toHaveBeenCalled();
    });

    it('is a new press when the window lost the keyboard and the key was let go elsewhere', async () => {
        await asked();
        fireEvent.blur(window);
        await later();
        fireEvent.keyDown(button('pay.unsent_send'), { key: 'Enter' });
        clickOfKey('pay.unsent_send');

        expect(sentTo()).toEqual([`${PAGE}/intake`]);
    });

    it('leaves the question to a press that comes from no key and no pointer, as a screen reader sends it', async () => {
        await asked();
        fireEvent.keyUp(button('pay.unsent_send'), { key: 'Enter' });
        await later();
        fireEvent.click(button('pay.unsent_send'));

        expect(sentTo()).toEqual([`${PAGE}/intake`]);
    });
});

describe('a page that was left while the payment was out', () => {
    async function leftAndBack() {
        const user = userEvent.setup();
        const first = renderKit(<BookingSteps {...given} />);

        await user.click(button('pay.practice_paid'));
        expect(paid()).toBe(1);
        first.unmount();

        return { user, first };
    }

    it('says so when the booking is opened again, until somebody has looked', async () => {
        const { user } = await leftAndBack();
        // Inertia ends the visit that another one took the place of.
        visitEnds();
        const view = renderKit(<BookingSteps {...given} />);

        // At the top, with the way to look, and beside "Pay": "Back" opens the page where it was left.
        const [atTop, besidePay] = screen.getAllByText(word('pay.left'));
        expect(atTop).toBeVisible();
        expect(besidePay).toBeVisible();
        expect(
            atTop.compareDocumentPosition(button('pay.practice_paid')) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(
            besidePay.compareDocumentPosition(button('pay.practice_paid')) &
                Node.DOCUMENT_POSITION_PRECEDING,
        ).toBeTruthy();
        // Its question speaks of a booking that is not paid.
        expect(
            screen.queryByRole('button', { name: word('let_go.button') }),
        ).toBeNull();
        await expectNoAxeViolations();

        await user.click(button('failed.look'));
        serverAnswers();
        expect(screen.queryByText(word('pay.left'))).toBeNull();
        expect(screen.getByText(word('failed.not_paid'))).toBeVisible();
        expect(button('let_go.button')).toBeEnabled();

        view.unmount();
        renderKit(<BookingSteps {...given} />);
        expect(screen.queryByText(word('pay.left'))).toBeNull();
    });

    it('says nothing when the answer came', async () => {
        await leftAndBack();
        serverAnswers();
        renderKit(<BookingSteps {...given} />);

        expect(screen.queryByText(word('pay.left'))).toBeNull();
    });

    it('says nothing about another booking', async () => {
        await leftAndBack();
        renderKit(
            <BookingSteps
                {...given}
                pay={{
                    kind: 'practice',
                    url: '/app/people/p1/bookings/b2/pay',
                }}
            />,
        );

        expect(screen.queryByText(word('pay.left'))).toBeNull();
    });
});

describe('a microphone that is allowed late', () => {
    it('does not begin to record once the payment is out', async () => {
        let allow: (stream: object) => void = () => {};
        const off = vi.fn();
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: {
                getUserMedia: () =>
                    new Promise((resolve) => {
                        allow = resolve;
                    }),
            },
        });
        const user = userEvent.setup();
        renderKit(<BookingSteps {...given} />);

        await user.click(button('voice.start'));
        await user.click(button('pay.practice_paid'));
        expect(paid()).toBe(1);
        await act(async () => {
            allow({ getTracks: () => [{ stop: off }] });
            await Promise.resolve();
        });

        // The page that comes would take the recording away.
        expect(screen.queryByText(word('voice.recording'))).toBeNull();
        expect(off).toHaveBeenCalled();
        serverRefuses({ form: 'No.' });
        expect(button('voice.start')).toBeEnabled();
    });
});

describe('a payment that is out', () => {
    async function out() {
        const user = userEvent.setup();
        const view = renderKit(<BookingSteps {...given} />);

        await user.click(button('pay.practice_paid'));
        expect(paid()).toBe(1);

        return { user, view };
    }

    it('cannot be stopped, and nothing on the page says otherwise', async () => {
        await out();

        expect(screen.getByText(word('pay.paying'))).toBeVisible();
        expect(
            screen.queryByRole('button', { name: word('pay.stop') }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: word('let_go.button') }),
        ).toBeNull();
        expect(problem()).toBeDisabled();
        expect(button('voice.start')).toBeDisabled();
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
        // Help is never shut.
        expect(
            screen.getByRole('link', { name: 'Emergency: call 999' }),
        ).toBeVisible();
        await expectNoAxeViolations();
    });

    it('is told to whoever wants to leave', async () => {
        await out();
        anotherVisit('get', '/app');

        const question = screen.getByRole('alertdialog', {
            name: word('leave.title'),
        });
        expect(question).toHaveTextContent(word('leave.payment'));
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
    });

    it('does not run out: the answer comes to this page', async () => {
        const { view } = await out();
        const late = (
            <BookingSteps {...given} serverNow="2027-01-15T06:10:00.000Z" />
        );

        view.rerender(late);
        expect(screen.getByText(word('pay.paying'))).toBeVisible();
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);

        // Nobody knows: the page goes on not claiming it.
        lineDies();
        view.rerender(late);
        // The time is over: nothing can be paid any more, only looked at.
        expect(button('pay.practice_paid')).toBeDisabled();
        expect(button('failed.look')).toBeEnabled();
        expect(doubt()).toHaveTextContent(word('lost.payment'));
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
        expect(
            screen.queryByRole('button', { name: word('let_go.button') }),
        ).toBeNull();
    });

    it.each([
        ['the line dies', () => lineDies()],
        ['the server fails', () => serverFails()],
        ['another visit takes its place', () => visitEnds()],
    ])('leaves a doubt when %s, and offers to look', async (_how, ends) => {
        const { user } = await out();

        ends();
        const box = doubt();
        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
        expect(
            screen.queryByRole('button', { name: word('let_go.button') }),
        ).toBeNull();

        await user.click(
            within(box).getByRole('button', { name: word('failed.look') }),
        );
        expect(lastVisit()).toMatchObject([
            window.location.pathname,
            { method: 'get', only: expect.arrayContaining(['booking', 'pay']) },
        ]);
        serverAnswers();
        expect(screen.getByText(word('failed.not_paid'))).toBeVisible();
        expect(button('let_go.button')).toBeEnabled();
        expect(paid()).toBe(1);
    });

    it('keeps the doubt when a later wish ends', async () => {
        const { user } = await out();

        serverFails();
        await user.type(problem(), 'Fever');
        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.stop'));

        expect(document.body).not.toHaveTextContent(/nothing was paid/i);
        expect(doubt()).toHaveTextContent(word('failed.payment'));
    });
});
