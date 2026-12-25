// Round 1 bugs 2 and 3 (screenshot loop 13 Dec): every toolbar group marks the option in effect,
// even before any switch is followed, and the gallery does not move focus on load.
import { screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import BasicsSection from './ui-kit/sections/basics';
import UiKit from './ui-kit';

vi.mock('./ui-kit/sections/forms', () => ({ default: () => null }));
vi.mock('./ui-kit/sections/feedback', () => ({ default: () => null }));
vi.mock('./ui-kit/sections/data', () => ({ default: () => null }));
vi.mock('./ui-kit/sections/navigation', () => ({ default: () => null }));
vi.mock('./ui-kit/sections/schedule', () => ({ default: () => null }));
vi.mock('./ui-kit/sections/booking-find', () => ({
    default: () => <p>before a booking</p>,
}));
vi.mock('./ui-kit/sections/booking-steps', () => ({
    default: () => <p>the steps</p>,
}));

const noSwitches = {
    lang: null,
    theme: null,
    digits: null,
    large: null,
    low: null,
    brand: null,
};

function prefs(change: Record<string, unknown> = {}) {
    return {
        locale: 'en',
        locales: ['bn', 'en'],
        digits: 'latin',
        number_grouping: 'lakh',
        large_text: false,
        low_data: false,
        theme: 'light',
        ...change,
    };
}

function current(groupLabel: string): string[] {
    const toolbar = screen.getByRole('navigation', { name: 'Switches' });
    const group = within(toolbar).getByText(groupLabel).parentElement!;

    return within(group)
        .getAllByRole('link')
        .filter((link) => link.getAttribute('aria-current') === 'true')
        .map((link) => link.textContent ?? '');
}

describe('gallery toolbar', () => {
    it('marks the language, theme and digits in effect before any switch', () => {
        setPageProps({ prefs: prefs(), switches: noSwitches });
        renderKit(<UiKit switches={noSwitches} />);

        expect(current('Language')).toEqual(['English']);
        expect(current('Theme')).toEqual(['Light']);
        expect(current('Digits')).toEqual(['Latin']);
        expect(current('Large text')).toEqual(['Off']);
    });

    it('marks Night, Bangla digits and Bangla language from the page settings', () => {
        setPageProps({
            prefs: prefs({ locale: 'bn', theme: 'dark', digits: 'bangla' }),
            switches: noSwitches,
        });
        renderKit(<UiKit switches={noSwitches} />);

        expect(current('Language')).toEqual(['বাংলা']);
        expect(current('Theme')).toEqual(['Night']);
        expect(current('Digits')).toEqual(['Bangla']);
    });

    it('offers and marks Device when the theme follows the device', () => {
        setPageProps({
            prefs: prefs({ theme: 'system' }),
            switches: noSwitches,
        });
        renderKit(<UiKit switches={noSwitches} />);

        expect(current('Theme')).toEqual(['Device']);
        expect(screen.getByRole('link', { name: 'Device' })).toHaveAttribute(
            'href',
            '/dev/ui-kit?theme=device',
        );
    });
});

describe('gallery sections', () => {
    it.each([
        ['Before a booking', 'before a booking'],
        ['The steps of a booking', 'the steps'],
    ])('shows "%s" under its own heading', (name, shown) => {
        setPageProps({ prefs: prefs(), switches: noSwitches });
        renderKit(<UiKit switches={noSwitches} />);

        const section = screen.getByRole('region', { name });
        expect(within(section).getByText(shown)).toBeVisible();
    });
});

describe('gallery on load', () => {
    it('does not move focus to the sample error summary', () => {
        setPageProps({ prefs: prefs(), switches: noSwitches });
        renderKit(<BasicsSection />);

        expect(document.body).toHaveFocus();
    });
});
