// WP-09 step 5 follow-up D4 (screens.md R1-14; the owner's round of 21 Dec): a percent follows the
// same digit mode as taka. With Bangla digits a bp value shows its percent in Bangla digits, as
// money does; with Latin digits nothing changes. ValueView is the one place every setting value
// is shown (the list, the editor levels, the history, the confirm dialog, the scheduled changes).
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import type { Digits } from '@/kit/i18n/format';
import type { Locale } from '@/kit/i18n/i18n';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { ValueView } from './value-view';

/** The digit mode in both places a page reads it: the shared prefs and the i18n provider. */
function renderBoth(locale: Locale, digits: Digits) {
    setPageProps({
        prefs: {
            locale,
            locales: ['bn', 'en'],
            digits,
            number_grouping: 'lakh',
            large_text: false,
            low_data: false,
            theme: 'light',
        },
    });

    return renderKit(
        <ul>
            <li>
                <ValueView
                    type="bp"
                    value={2000}
                    settingKey="payments.platform_fee_bp"
                />
            </li>
            <li>
                <ValueView
                    type="money_taka"
                    value={2000}
                    settingKey="money.two_person_threshold_taka"
                />
            </li>
            <li>
                <ValueView
                    type="bp"
                    value={1850}
                    settingKey="refunds.patient_cancel_late_bp"
                />
            </li>
        </ul>,
        { locale, digits },
    );
}

describe('ValueView, percent and the digit mode (D4)', () => {
    it('shows a percent in Bangla digits when taka is in Bangla digits', () => {
        renderBoth('bn', 'bangla');

        expect(screen.getByText('২,০০০৳')).toBeInTheDocument();
        expect(screen.getByText('২০.০০ %')).toBeInTheDocument();
        expect(screen.getByText('১৮.৫০ %')).toBeInTheDocument();
        expect(screen.queryByText('20.00 %')).toBeNull();
    });

    it('keeps Latin digits for both on a Bangla page with Latin digits', () => {
        renderBoth('bn', 'latin');

        expect(screen.getByText('2,000৳')).toBeInTheDocument();
        expect(screen.getByText('20.00 %')).toBeInTheDocument();
        expect(screen.getByText('18.50 %')).toBeInTheDocument();
    });

    it('leaves English with Latin digits unchanged', () => {
        renderBoth('en', 'latin');

        expect(screen.getByText('2,000৳')).toBeInTheDocument();
        expect(screen.getByText('20.00 %')).toBeInTheDocument();
        expect(screen.getByText('18.50 %')).toBeInTheDocument();
    });
});
