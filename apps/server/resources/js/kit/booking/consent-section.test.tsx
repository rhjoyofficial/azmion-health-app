// The yes to the consult (plan-WP-12 decision 25): to the version and the language that were shown.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { ConsentSection } from './consent-section';
import { PAGE, consentStep } from './test-fixtures';
import { lastVisit, serverRefuses, visit } from './visits';

const give = () => screen.getByRole('button', { name: 'Give consent' });

beforeEach(() => visit.mockReset());

describe('ConsentSection', () => {
    it('sends the version and the language of the text, not of the page', async () => {
        const user = userEvent.setup();

        renderKit(<ConsentSection step={consentStep} />, { locale: 'bn' });
        await user.click(screen.getByRole('checkbox'));
        await user.click(screen.getByRole('button', { name: 'সম্মতি দিন' }));

        const [url, options] = lastVisit();

        expect(url).toBe(`${PAGE}/consent`);
        expect(options).toMatchObject({
            method: 'post',
            data: { consent: true, version: 1, shown_locale: 'en' },
        });
    });

    it('sends nothing without the tick and says what is missing', async () => {
        const user = userEvent.setup();

        renderKit(<ConsentSection step={consentStep} />);
        await user.click(give());

        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByRole('checkbox')).toHaveAccessibleDescription(
            /Tick the box first/,
        );
    });

    it('takes the tick off when a newer text comes', async () => {
        const user = userEvent.setup();
        const view = renderKit(<ConsentSection step={consentStep} />);

        await user.click(screen.getByRole('checkbox'));
        await user.click(give());
        serverRefuses({ version: 'The text has changed.' });
        view.rerender(
            <ConsentSection
                step={{
                    ...consentStep,
                    text: { ...consentStep.text!, version: 2 },
                }}
            />,
        );

        expect(screen.getByRole('checkbox')).not.toBeChecked();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'The text has changed.',
        );
    });

    it('says that it was given, that the doctor asks, or that no text is there', () => {
        const view = renderKit(
            <ConsentSection
                step={{ ...consentStep, state: 'given', giveUrl: null }}
            />,
        );

        expect(screen.getByText('Consent given.')).toBeVisible();
        expect(screen.queryByRole('checkbox')).toBeNull();
        view.rerender(
            <ConsentSection
                step={{ state: 'later', text: null, giveUrl: null }}
            />,
        );
        expect(screen.getByText(/asks the patient for consent/)).toBeVisible();
        view.rerender(
            <ConsentSection
                step={{ state: 'due', text: null, giveUrl: null }}
            />,
        );
        expect(screen.getByText(/cannot be paid yet/)).toBeVisible();
    });
});
