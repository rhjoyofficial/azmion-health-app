// The preferences part of DC-30 (plan-WP-08 decision 10), the card of the console and the admin
// security page: the current choices from the shared `prefs`, one PUT with all four on Save, the
// refused and the saved state, and no old choice put back after a change made elsewhere. Both
// languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { UiPrefs } from '@/types/ui-kit';
import { StaffPreferences } from './staff-preferences';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const URL = '/admin/account/preferences';

const prefs: UiPrefs = {
    locale: 'en',
    locales: ['bn', 'en'],
    digits: 'latin',
    number_grouping: 'lakh',
    large_text: false,
    low_data: true,
    theme: 'light',
};

function sharePrefs(over: Partial<UiPrefs> = {}) {
    setAdminPage('/admin/settings/security', {
        extra: { prefs: { ...prefs, ...over } },
    });
}

type Sent = {
    method: string;
    data: Record<string, unknown>;
    onSuccess: (page: unknown) => void;
    onError: (errors: Record<string, string>) => void;
    onFinish: () => void;
};

const sent = (at = 0) => visit.mock.calls[at]?.[1] as unknown as Sent;

const save = () => screen.getByRole('button', { name: 'Save display choices' });

beforeEach(() => {
    vi.clearAllMocks();
    sharePrefs();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'staff display choices, %s',
    (_name, look) => {
        it('has its heading and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <StaffPreferences saveUrl={URL} />,
                { locale: look.locale },
            );

            expect(
                screen.getByRole('region', {
                    name:
                        look.locale === 'en'
                            ? 'Display choices'
                            : 'দেখানোর পছন্দ',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('staff display choices', () => {
    it('shows the current choices', () => {
        renderKit(<StaffPreferences saveUrl={URL} />);

        expect(screen.getByRole('radio', { name: 'English' })).toBeChecked();
        expect(screen.getByRole('radio', { name: '1 2 3' })).toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Large text' }),
        ).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Low-data mode' }),
        ).toBeChecked();
    });

    it('sends all four in one PUT, and nothing before Save', async () => {
        const user = userEvent.setup();
        renderKit(<StaffPreferences saveUrl={URL} />);

        await user.click(screen.getByRole('radio', { name: 'বাংলা' }));
        await user.click(screen.getByRole('radio', { name: '১ ২ ৩' }));
        await user.click(screen.getByRole('checkbox', { name: 'Large text' }));
        expect(visit).not.toHaveBeenCalled();

        await user.click(save());

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(
            URL,
            expect.objectContaining({
                method: 'put',
                data: {
                    locale: 'bn',
                    digits: 'bangla',
                    large_text: true,
                    low_data_mode: true,
                },
            }),
        );
    });

    it('says that the choices are saved, until one is changed again', async () => {
        const user = userEvent.setup();
        renderKit(<StaffPreferences saveUrl={URL} />);

        await user.click(save());
        act(() => {
            sent().onSuccess({ props: {} });
            sent().onFinish();
        });
        expect(screen.getByText('Your choices are saved.')).toBeInTheDocument();

        await user.click(screen.getByRole('checkbox', { name: 'Large text' }));
        expect(screen.queryByText('Your choices are saved.')).toBeNull();
    });

    it('shows a refusal at its field and keeps what was chosen', async () => {
        const user = userEvent.setup();
        renderKit(<StaffPreferences saveUrl={URL} />);

        await user.click(screen.getByRole('radio', { name: '১ ২ ৩' }));
        await user.click(save());
        act(() => {
            sent().onError({ digits: 'Choose one of the two.' });
            sent().onFinish();
        });

        expect(
            screen.getByRole('radiogroup', { name: 'Digits' }),
        ).toHaveAccessibleDescription(/Choose one of the two\./);
        expect(screen.getByRole('radio', { name: '১ ২ ৩' })).toBeChecked();
        expect(screen.queryByText('Your choices are saved.')).toBeNull();
    });

    it('with one language on there is no language choice', () => {
        sharePrefs({ locales: ['en'] });
        renderKit(<StaffPreferences saveUrl={URL} />);

        expect(
            screen.queryByRole('radiogroup', { name: 'Language' }),
        ).toBeNull();
    });

    it('never puts back a choice that was changed somewhere else', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<StaffPreferences saveUrl={URL} />);

        await user.click(screen.getByRole('checkbox', { name: 'Large text' }));
        // The language button of the top bar was used: the page is kept, `prefs` is new.
        sharePrefs({ locale: 'bn' });
        rerender(<StaffPreferences saveUrl={URL} />);
        await user.click(save());

        expect(sent().data).toEqual({
            locale: 'bn',
            digits: 'latin',
            large_text: true,
            low_data_mode: true,
        });
    });
});
