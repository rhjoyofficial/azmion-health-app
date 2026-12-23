// A consent text of an Accounts form (plan-WP-08 decisions 13, 14, 21, 26 and 50): the text to read
// in a box the keyboard reaches, the draft mark while it is a draft, and its own tick with the
// words the page gives it. The payload names the version the form showed.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AccountConsentText } from '@/types/accounts-pages';
import { ConsentTextBlock, consentTextPayload } from './consent-text';
import { looks, useLooks, wear } from '@/kit/test/accounts';

const family: AccountConsentText = {
    key: 'family_membership',
    version: 2,
    locale: 'en',
    required: true,
    title: 'Joining a family',
    body: ['The other adults see your name.', 'You choose what else to share.'],
    isDraft: true,
};

const optional: AccountConsentText = {
    key: 'signup_optional',
    version: 5,
    locale: 'en',
    required: false,
    title: 'Offers',
    body: ['We may send offers.'],
    isDraft: false,
};

useLooks();

describe.each(looks)('ConsentTextBlock, %s, %s', (locale, theme) => {
    it('has no axe violation, with an error', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <ConsentTextBlock
                    text={family}
                    checked={false}
                    onCheckedChange={() => undefined}
                    error="Tick to agree."
                />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('ConsentTextBlock', () => {
    it('shows the title, the draft mark, every paragraph and a required tick', () => {
        renderKit(
            <ConsentTextBlock
                text={family}
                checked={false}
                onCheckedChange={() => undefined}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Joining a family' }),
        ).toBeVisible();
        expect(screen.getByText('Draft')).toBeVisible();

        const box = screen.getByRole('region', {
            name: 'Text of Joining a family',
        });

        expect(box).toHaveAttribute('tabindex', '0');
        expect(box).toHaveTextContent('The other adults see your name.');
        expect(box).toHaveTextContent('You choose what else to share.');
        expect(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        ).not.toBeChecked();
    });

    it('says optional for an optional text and shows no draft mark', () => {
        renderKit(
            <ConsentTextBlock
                text={optional}
                checked
                onCheckedChange={() => undefined}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: 'I agree (optional)' }),
        ).toBeChecked();
        expect(screen.queryByText('Draft')).toBeNull();
    });

    it('uses the words of the page for the tick and reports the tick', async () => {
        const user = userEvent.setup();
        const onCheckedChange = vi.fn();
        renderKit(
            <ConsentTextBlock
                text={family}
                label="Karim has agreed that I manage their health care on Dorodi"
                checked={false}
                onCheckedChange={onCheckedChange}
            />,
        );

        await user.click(
            screen.getByRole('checkbox', {
                name: /Karim has agreed that I manage their health care on Dorodi/,
            }),
        );

        expect(onCheckedChange).toHaveBeenCalledWith(true);
    });

    it('shows the error of the tick', () => {
        renderKit(
            <ConsentTextBlock
                text={family}
                checked={false}
                onCheckedChange={() => undefined}
                error="Tick to agree."
            />,
        );

        expect(screen.getByText('Tick to agree.')).toBeVisible();
        expect(screen.getByRole('checkbox')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
    });
});

describe('consentTextPayload', () => {
    it('sends every tick as true or false with the version shown', () => {
        expect(
            consentTextPayload([family, optional], { family_membership: true }),
        ).toEqual({
            ticks: { family_membership: true, signup_optional: false },
            versions: { family_membership: 2, signup_optional: 5 },
            shownLocale: 'en',
        });
    });
});
