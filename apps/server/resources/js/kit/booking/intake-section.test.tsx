// The form before the consult: what was typed is never lost, and never saved over what somebody else saved (plan-WP-12, decision 27).
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { IntakeStep } from '@/types/booking-pages';
import { IntakeSection } from './intake-section';
import { PAGE, intakeStep } from './test-fixtures';
import {
    lastVisit,
    lineDies,
    serverAnswers,
    serverRefuses,
    visit,
} from './visits';

const problem = () => screen.getByRole('textbox', { name: /What is wrong/ });
const save = () => screen.getByRole('button', { name: 'Save what I wrote' });

function saved(problemText: string, version = 'v-1'): IntakeStep {
    return {
        ...intakeStep,
        version,
        answers: [{ question: 'problem', answer: problemText }],
    };
}

beforeEach(() => visit.mockReset());

describe('IntakeSection', () => {
    it('sends the answers with the version it was read in, without the empty ones', async () => {
        const user = userEvent.setup();

        renderKit(<IntakeSection step={intakeStep} readers={null} />);
        await user.type(problem(), '  Fever for three days ');
        await user.click(screen.getByRole('radio', { name: 'A few days' }));
        await user.click(save());

        const [url, options] = lastVisit();

        expect(url).toBe(`${PAGE}/intake`);
        expect(options).toMatchObject({
            method: 'put',
            preserveState: true,
            data: {
                answers: { problem: 'Fever for three days', since: 'days' },
                version: null,
            },
        });
        serverAnswers({ intake: saved('Fever for three days') });
        expect(screen.getByRole('status')).toHaveTextContent('Saved.');
    });

    it('asks for what must be answered before it sends, and goes there', async () => {
        const user = userEvent.setup();

        renderKit(<IntakeSection step={intakeStep} readers={null} />);
        await user.type(problem(), 'ab');
        await user.click(save());

        expect(visit).not.toHaveBeenCalled();
        expect(problem()).toHaveAccessibleDescription(/Write a little more/);
        await expect.poll(() => document.activeElement).toBe(problem());
    });

    it('sends one time for a double press', async () => {
        const user = userEvent.setup();

        renderKit(<IntakeSection step={saved('Fever')} readers={null} />);
        await user.dblClick(save());
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('keeps the words when the line dies, and says so', async () => {
        const user = userEvent.setup();

        renderKit(<IntakeSection step={intakeStep} readers={null} />);
        await user.type(problem(), 'Fever');
        await user.click(save());
        lineDies();

        expect(problem()).toHaveValue('Fever');
        expect(screen.queryByRole('alert')).toBeNull();
        expect(
            screen
                .getByText(/What you typed is still here/)
                .closest('[role="status"]'),
        ).toHaveAttribute('data-tone', 'warning');
        await user.click(save());
        expect(visit).toHaveBeenCalledTimes(2);
    });

    it('shows a refusal beside its question and keeps the words', async () => {
        const user = userEvent.setup();

        renderKit(<IntakeSection step={intakeStep} readers={null} />);
        await user.type(problem(), 'Fever');
        await user.click(save());
        serverRefuses({ 'answers.problem': 'Too long, says the server.' });

        expect(problem()).toHaveValue('Fever');
        expect(problem()).toHaveAccessibleDescription(
            /Too long, says the server/,
        );
    });

    it('shows the text of the other tab beside the own one, and saves over it only when told to', async () => {
        const user = userEvent.setup();
        const view = renderKit(
            <IntakeSection step={saved('Fever')} readers={null} />,
        );

        await user.type(problem(), ' and cough');
        await user.click(save());
        // The refusal comes back with the fresh props.
        view.rerender(
            <IntakeSection
                step={saved('Fever, from the other tab', 'v-2')}
                readers={null}
            />,
        );
        serverRefuses({ form: 'Saved somewhere else.' });

        expect(problem()).toHaveValue('Fever and cough');
        expect(screen.getByText('Fever, from the other tab')).toBeVisible();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Saved somewhere else.',
        );
        expect(
            screen.queryByRole('button', { name: 'Save what I wrote' }),
        ).toBeNull();

        await user.click(
            screen.getByRole('button', { name: 'Save what I typed' }),
        );
        expect(lastVisit()[1].data).toEqual({
            answers: { problem: 'Fever and cough' },
            version: 'v-2',
        });
    });

    it('takes the saved text when asked', async () => {
        const user = userEvent.setup();
        const view = renderKit(
            <IntakeSection step={saved('Fever')} readers={null} />,
        );

        await user.type(problem(), ' and cough');
        view.rerender(
            <IntakeSection step={saved('Newer', 'v-2')} readers={null} />,
        );
        await user.click(
            screen.getByRole('button', { name: 'Use the saved text' }),
        );

        expect(problem()).toHaveValue('Newer');
    });

    it('keeps the letters that were typed while the save was on its way', async () => {
        const user = userEvent.setup();
        const view = renderKit(
            <IntakeSection step={intakeStep} readers={null} />,
        );

        await user.type(problem(), 'Fever');
        await user.click(save());
        await user.type(problem(), ' and cough');
        serverAnswers({ intake: saved('Fever') });
        view.rerender(<IntakeSection step={saved('Fever')} readers={null} />);

        expect(problem()).toHaveValue('Fever and cough');
        await user.click(save());
        expect(lastVisit()[1].data).toMatchObject({ version: 'v-1' });
    });

    it('offers the words of the booking that ran out, and saves nothing by itself', async () => {
        const user = userEvent.setup();

        renderKit(
            <IntakeSection
                step={{
                    ...intakeStep,
                    earlier: {
                        answers: [
                            {
                                question: 'problem',
                                answer: 'Fever since Monday',
                            },
                        ],
                        writtenAt: '2027-01-15T05:50:00Z',
                    },
                }}
                readers={null}
            />,
        );
        expect(problem()).toHaveValue('');
        await user.click(
            screen.getByRole('button', { name: 'Use my earlier words' }),
        );

        expect(problem()).toHaveValue('Fever since Monday');
        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByText('Not saved yet.')).toBeVisible();
    });

    it('says who else can read it', () => {
        renderKit(
            <IntakeSection
                step={intakeStep}
                readers={{ names: ['Karim'], personName: 'Rahima' }}
            />,
        );
        expect(screen.getByText(/Karim/)).toHaveTextContent('Rahima');
    });

    it('is only to read after the consult began, with the words of a choice', () => {
        renderKit(
            <IntakeSection
                step={{
                    ...intakeStep,
                    saveUrl: null,
                    version: 'v-1',
                    answers: [
                        { question: 'problem', answer: 'Fever' },
                        { question: 'since', answer: 'days' },
                    ],
                }}
                readers={null}
            />,
        );
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.getByText('Fever')).toBeVisible();
        expect(screen.getByText('A few days')).toBeVisible();
        // Also after a cancellation: nobody will read it before a call, and nothing can be changed (WALK-W12A, finding 6).
        expect(
            screen.queryByText(w('en', 'booking_steps.form.intro')),
        ).toBeNull();
    });

    it('leaves nothing in the storage of the phone', async () => {
        const user = userEvent.setup();

        renderKit(<IntakeSection step={intakeStep} readers={null} />);
        await user.type(problem(), 'Fever');
        await user.click(save());
        lineDies();

        expect(JSON.stringify(Object.entries(localStorage))).not.toContain(
            'Fever',
        );
        expect(JSON.stringify(Object.entries(sessionStorage))).not.toContain(
            'Fever',
        );
        expect(window.location.href).not.toContain('Fever');
    });
});
