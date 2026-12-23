// PA-93 Preferences (WB-27 tab, plan-WP-08 decision 10): language, digits, large text and low-data
// mode. The page shows the current choices from the shared `prefs`, and Save sends all four in one
// PUT to the URL from the props. Error, saving, saved and refused states; both languages and looks.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, tabs, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { PreferencesPageProps } from '@/types/accounts-pages';
import type { UiPrefs } from '@/types/ui-kit';
import Preferences from './preferences';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: PreferencesPageProps = {
    tabs,
    actions: { save: '/app/account/preferences' },
};

const prefs: UiPrefs = {
    locale: 'bn',
    locales: ['bn', 'en'],
    digits: 'latin',
    number_grouping: 'lakh',
    large_text: false,
    low_data: true,
    theme: 'light',
};

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({ prefs }, '/app/account/preferences');
});

describe.each(looks)('preferences, %s, %s', (locale, theme) => {
    it('has one h1 and no axe violation, with a field error', async () => {
        wear(theme);
        signedIn(
            { prefs, errors: { digits: 'Choose one of the two.' } },
            '/app/account/preferences',
        );

        const { container } = renderKit(<Preferences {...props} />, {
            locale,
        });

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        await expectNoAxeViolations(container);
    });
});

describe('preferences', () => {
    it('is the Preferences tab of the Account area', () => {
        renderKit(<Preferences {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Preferences',
        );
        expect(
            screen.getByRole('link', { name: 'Preferences', current: 'page' }),
        ).toHaveAttribute('href', '/app/tab/preferences');
    });

    it('shows the current choices of the shared prefs', () => {
        renderKit(<Preferences {...props} />);

        expect(
            screen.getByRole('radiogroup', { name: 'Language' }),
        ).toBeVisible();
        expect(screen.getByRole('radio', { name: 'বাংলা' })).toBeChecked();
        expect(
            screen.getByRole('radio', { name: 'English' }),
        ).not.toBeChecked();
        expect(
            screen.getByRole('radiogroup', { name: 'Digits' }),
        ).toBeVisible();
        expect(screen.getByRole('radio', { name: '1 2 3' })).toBeChecked();
        expect(screen.getByRole('radio', { name: '১ ২ ৩' })).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Large text' }),
        ).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Low-data mode' }),
        ).toBeChecked();
    });

    it('sends nothing until Save is pressed', async () => {
        const user = userEvent.setup();
        renderKit(<Preferences {...props} />);

        await user.click(screen.getByRole('radio', { name: 'English' }));
        await user.click(screen.getByRole('checkbox', { name: 'Large text' }));

        expect(visit).not.toHaveBeenCalled();
    });

    it('Save sends the four choices in one PUT to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<Preferences {...props} />);

        await user.click(screen.getByRole('radio', { name: 'English' }));
        await user.click(screen.getByRole('radio', { name: '১ ২ ৩' }));
        await user.click(screen.getByRole('checkbox', { name: 'Large text' }));
        await user.click(
            screen.getByRole('checkbox', { name: 'Low-data mode' }),
        );
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(
            '/app/account/preferences',
            expect.objectContaining({
                method: 'put',
                data: {
                    locale: 'en',
                    digits: 'bangla',
                    large_text: true,
                    low_data_mode: false,
                },
            }),
        );
    });

    it('with one language on there is no language choice, and the current one is sent', async () => {
        const user = userEvent.setup();
        signedIn(
            { prefs: { ...prefs, locales: ['bn'] } },
            '/app/account/preferences',
        );
        renderKit(<Preferences {...props} />);

        expect(
            screen.queryByRole('radiogroup', { name: 'Language' }),
        ).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit).toHaveBeenCalledWith(
            '/app/account/preferences',
            expect.objectContaining({
                method: 'put',
                data: {
                    locale: 'bn',
                    digits: 'latin',
                    large_text: false,
                    low_data_mode: true,
                },
            }),
        );
    });

    it('saving: the button is busy and a second press sends nothing', async () => {
        const user = userEvent.setup();
        renderKit(<Preferences {...props} />);

        const save = screen.getByRole('button', { name: 'Save' });
        await user.click(save);

        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('says the choices are saved when the server took them, until a choice changes', async () => {
        const user = userEvent.setup();
        renderKit(<Preferences {...props} />);

        expect(screen.queryByText('Your choices are saved.')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Save' }));

        const options = visit.mock.calls[0]?.[1];
        act(() => {
            options?.onSuccess?.({ props: { errors: {} } } as never);
            options?.onFinish?.({} as never);
        });

        expect(
            screen
                .getByText('Your choices are saved.')
                .closest('[role="status"]'),
        ).not.toBeNull();
        expect(
            screen.getByRole('button', { name: 'Save' }),
        ).not.toHaveAttribute('aria-busy');

        await user.click(screen.getByRole('checkbox', { name: 'Large text' }));
        expect(screen.queryByText('Your choices are saved.')).toBeNull();
    });

    // The refusal comes back as a page the client calls a success (a 303 with `problem`).
    it('never says the choices are saved for a save the server refused', async () => {
        const user = userEvent.setup();
        renderKit(<Preferences {...props} />);

        await user.click(screen.getByRole('button', { name: 'Save' }));

        const options = visit.mock.calls[0]?.[1];
        act(() => {
            options?.onSuccess?.({
                props: {
                    errors: {},
                    problem: { code: 'cooloff_active', minutes: 90 },
                },
            } as never);
            options?.onFinish?.({} as never);
        });

        expect(screen.queryByText('Your choices are saved.')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Save' }),
        ).not.toHaveAttribute('aria-busy');
    });

    it('shows the error of each field as the server sent it', () => {
        signedIn(
            {
                prefs,
                errors: {
                    locale: 'This language is not on.',
                    digits: 'Choose one of the two.',
                    large_text: 'Choose yes or no for large text.',
                    low_data_mode: 'Choose yes or no for low data.',
                },
            },
            '/app/account/preferences',
        );
        renderKit(<Preferences {...props} />);

        expect(screen.getByText('This language is not on.')).toBeVisible();
        expect(screen.getByText('Choose one of the two.')).toBeVisible();
        expect(
            screen.getByText('Choose yes or no for large text.'),
        ).toBeVisible();
        expect(
            screen.getByText('Choose yes or no for low data.'),
        ).toBeVisible();
        expect(
            screen.getByRole('checkbox', { name: /Large text/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('shows a refusal of the whole form', () => {
        signedIn(
            { prefs, errors: { form: 'This cannot be saved right now.' } },
            '/app/account/preferences',
        );
        renderKit(<Preferences {...props} />);

        expect(
            screen
                .getByText('This cannot be saved right now.')
                .closest('[role="alert"]'),
        ).not.toBeNull();
    });
});
