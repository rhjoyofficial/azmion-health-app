// "Pay" with a recording that was made and not sent (WALK-W12A, finding 2). The words of the form are saved by paying; a recording is
// sent only when the person says so. So the page asks first, and nothing is paid while a recording is on its way or was refused.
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
import { forgetPayments } from '@/kit/booking/pay-desk';
import {
    PlayedRecorder,
    playMicrophone,
} from '@/kit/booking/played-microphone';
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
const button = (key: string) => screen.getByRole('button', { name: word(key) });
const question = () =>
    screen.queryByRole('alertdialog', { name: word('pay.unsent_title') });
const sentTo = () => visit.mock.calls.map(([url]) => url);

beforeEach(() => {
    visit.mockReset();
    signedIn({}, PAGE);
    playMicrophone();
});
afterEach(() => {
    vi.unstubAllGlobals();
    forgetPayments();
});

async function recorded() {
    const user = userEvent.setup();

    renderKit(<BookingSteps {...given} />);
    await user.click(button('voice.start'));
    await user.click(button('voice.stop'));

    return user;
}

describe('paying with a recording that is not sent', () => {
    it('asks, with "send it" first, and pays nothing meanwhile', async () => {
        const user = await recorded();

        await user.click(button('pay.practice_paid'));

        expect(visit).not.toHaveBeenCalled();
        const buttons = within(question()!).getAllByRole('button');
        expect(buttons.map((one) => one.textContent)).toEqual([
            word('pay.unsent_send'),
            word('pay.unsent_without'),
            word('pay.unsent_back'),
        ]);
        expect(buttons[0]).toHaveFocus();
        await expectNoAxeViolations();
    });

    // The words first (WALK-W12A-2, finding C): when the held time is over, the answer to the recording is another page.
    it('sends the words, then the recording, then pays', async () => {
        const user = await recorded();

        await user.type(
            screen.getByRole('textbox', { name: /What is wrong/ }),
            'Fever',
        );
        await user.click(button('pay.practice_paid'));
        await user.dblClick(button('pay.unsent_send'));
        expect(sentTo()).toEqual([`${PAGE}/intake`]);

        serverAnswers({
            intake: {
                ...stepsPage.intake!,
                version: 'v1',
                answers: [{ question: 'problem', answer: 'Fever' }],
            },
        });
        expect(sentTo()).toEqual([`${PAGE}/intake`, `${PAGE}/voice-note`]);
        serverAnswers();
        expect(lastVisit()).toMatchObject([
            `${PAGE}/pay`,
            { data: { practice: 'paid' } },
        ]);
        expect(visit).toHaveBeenCalledTimes(3);
        expect(question()).toBeNull();
    });

    it.each([
        // Without an answer nobody knows whether it arrived. That nothing was paid is known.
        ['the line dies', () => lineDies(), 'pay.unsent_unknown'],
        ['the server fails', () => serverFails(), 'pay.unsent_unknown'],
        [
            'the server refuses',
            () => serverRefuses({ recording: 'No.' }),
            'pay.unsent_failed',
        ],
        [
            'it was turned away at the door',
            () => serverFails(429),
            'pay.unsent_failed',
        ],
    ])('pays nothing when %s, and says so', async (_when, answer, says) => {
        const user = await recorded();

        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_send'));
        answer();

        expect(sentTo()).toEqual([`${PAGE}/voice-note`]);
        expect(question()).toBeNull();
        expect(
            screen.getByText(word(says)).closest('[data-tone]'),
        ).toHaveAttribute(
            'data-tone',
            says === 'pay.unsent_unknown' ? 'warning' : 'danger',
        );
        expect(
            ['pay.unsent_failed', 'pay.unsent_unknown'].filter(
                (key) => screen.queryByText(word(key)) !== null,
            ),
        ).toEqual([says]);
        expect(
            screen.getByLabelText(word('voice.listen_taken')),
        ).toBeInTheDocument();
    });

    it('pays nothing when the recording is too large to be sent', async () => {
        PlayedRecorder.bytes = 3 * 1_048_576 + 1;
        const user = await recorded();

        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_send'));

        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByText(word('pay.unsent_failed'))).toBeVisible();
    });

    it('waits for words that are on their way already, and pays then', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.type(
            screen.getByRole('textbox', { name: /What is wrong/ }),
            'Fever',
        );
        await user.click(button('form.save'));
        await user.click(button('pay.practice_paid'));
        expect(sentTo()).toEqual([`${PAGE}/intake`]);
        serverAnswers();
        expect(sentTo()).toEqual([`${PAGE}/intake`, `${PAGE}/pay`]);
    });

    it('gives up when another press takes the place of the words, and never pays later by itself', async () => {
        const user = await recorded();
        const send = () => button('voice.send');

        await user.type(
            screen.getByRole('textbox', { name: /What is wrong/ }),
            'Fever',
        );
        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_send'));
        expect(sentTo()).toEqual([`${PAGE}/intake`]);
        visitEnds();

        expect(sentTo()).toEqual([`${PAGE}/intake`]);
        expect(send()).toBeEnabled();
        // Nobody pressed anything here.
        expect(screen.getByText(word('pay.stopped_by_page'))).toBeVisible();

        // The recording alone, and it is interrupted as well.
        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_send'));
        serverAnswers();
        expect(sentTo().at(-1)).toBe(`${PAGE}/voice-note`);
        visitEnds();
        visit.mockClear();

        await user.click(send());
        serverAnswers();
        serverAnswers();
        expect(sentTo().at(-1)).toBe(`${PAGE}/voice-note`);
        expect(sentTo()).not.toContain(`${PAGE}/pay`);
    });

    // The last press counts (WALK-W12A-3, finding 1): who presses "Send" has gone on to something else.
    it('ends with a press on "Send": the recording goes, and nothing is paid', async () => {
        const user = await recorded();

        await user.type(
            screen.getByRole('textbox', { name: /What is wrong/ }),
            'Fever',
        );
        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_without'));
        await user.click(button('voice.send'));
        expect(sentTo()).toEqual([`${PAGE}/intake`]);
        serverAnswers();
        serverAnswers();

        expect(sentTo()).toEqual([`${PAGE}/intake`, `${PAGE}/voice-note`]);
        expect(screen.getByText(word('pay.stopped'))).toBeVisible();
    });

    it('pays without it when the person says so', async () => {
        const user = await recorded();

        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_without'));

        expect(sentTo()).toEqual([`${PAGE}/pay`]);
    });

    it('pays nothing on Escape', async () => {
        const user = await recorded();

        await user.click(button('pay.practice_paid'));
        await user.keyboard('{Escape}');

        expect(question()).toBeNull();
        expect(visit).not.toHaveBeenCalled();
    });

    it('stops a recording that is still running, and asks about that one', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.click(button('voice.start'));
        await user.click(button('pay.practice_paid'));
        expect(question()).toBeVisible();

        await user.click(button('pay.unsent_send'));
        expect(sentTo()).toEqual([`${PAGE}/voice-note`]);
    });

    it('waits for a recording that is on its way already, and sends it once', async () => {
        const user = await recorded();

        await user.click(button('voice.send'));
        await user.click(button('pay.practice_paid'));
        await user.click(button('pay.unsent_send'));
        expect(sentTo()).toEqual([`${PAGE}/voice-note`]);

        serverAnswers();
        expect(sentTo()).toEqual([`${PAGE}/voice-note`, `${PAGE}/pay`]);
        expect(question()).toBeNull();
    });

    it('asks nothing without a recording', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.click(button('pay.practice_paid'));

        expect(sentTo()).toEqual([`${PAGE}/pay`]);
    });
});
