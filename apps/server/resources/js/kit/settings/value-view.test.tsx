// ValueView (plan-WP-09 decision 9): a setting value shown by its type. bp as a percent with two
// decimals, money in whole taka, a duration with its unit from the key, bool On / Off, lists as
// chips, the json shapes readable; both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ValueView } from './value-view';

describe('ValueView', () => {
    it('shows basis points as a percent with two decimals', () => {
        renderKit(
            <ValueView
                type="bp"
                value={2000}
                settingKey="payments.platform_fee_bp"
            />,
        );

        expect(screen.getByText('20.00 %')).toBeInTheDocument();
    });

    it('shows money in whole taka', () => {
        renderKit(
            <ValueView
                type="money_taka"
                value={2000}
                settingKey="money.two_person_threshold_taka"
            />,
        );

        expect(screen.getByText('2,000৳')).toBeInTheDocument();
    });

    it('gives a number its unit from the key', () => {
        renderKit(
            <ValueView
                type="int"
                value={10}
                settingKey="noshow.patient_grace_minutes"
            />,
        );

        expect(screen.getByText('10 minutes')).toBeInTheDocument();
    });

    it.each([
        ['vault.max_stored_mb', 2048, '2,048 MB'],
        ['uploads.target_kb', 500, '500 KB'],
    ])('gives a size its unit from the key: %s', (settingKey, value, words) => {
        renderKit(
            <ValueView type="int" value={value} settingKey={settingKey} />,
        );

        expect(screen.getByText(words)).toBeInTheDocument();
    });

    it('gives days to the one key that names them in its middle', () => {
        renderKit(
            <ValueView
                type="int"
                value={30}
                settingKey="booking.max_days_ahead"
            />,
        );

        expect(screen.getByText('30 days')).toBeInTheDocument();
    });

    it('shows a switch as On or Off', () => {
        renderKit(
            <ValueView type="bool" value={true} settingKey="dues.allowed" />,
            { locale: 'en' },
        );

        expect(screen.getByText('On')).toBeInTheDocument();
    });

    it('shows a list as chips', () => {
        renderKit(
            <ValueView
                type="text_list"
                value={['PAT', 'DOC']}
                settingKey="two_step.roles_may_disable"
            />,
        );

        expect(screen.getByText('PAT')).toBeInTheDocument();
        expect(screen.getByText('DOC')).toBeInTheDocument();
    });

    it('shows a bilingual text in the page language', () => {
        renderKit(
            <ValueView
                type="json"
                value={{ bn: 'বাংলা লেখা', en: 'English text' }}
                settingKey="coverage.outside_text"
            />,
            { locale: 'bn' },
        );

        expect(screen.getByText('বাংলা লেখা')).toBeInTheDocument();
    });

    it('shows a rate limit as count per minutes', () => {
        renderKit(
            <ValueView
                type="json"
                value={[120, 1]}
                settingKey="rate_limits.api"
            />,
        );

        expect(screen.getByText('120 per 1 min')).toBeInTheDocument();
    });

    it('shows a named map field by field', () => {
        renderKit(
            <ValueView
                type="json"
                value={{ patient: 90, doctor: 30 }}
                settingKey="sessions.mobile_max_days"
            />,
        );

        expect(screen.getByText('patient: 90')).toBeInTheDocument();
        expect(screen.getByText('doctor: 30')).toBeInTheDocument();
    });

    it('says when nothing is set', () => {
        renderKit(
            <ValueView type="text" value={null} settingKey="brand.name_bn" />,
        );

        expect(screen.getByText('Not set')).toBeInTheDocument();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'has no axe violation, %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ul>
                    <li>
                        <ValueView
                            type="bp"
                            value={1850}
                            settingKey="payments.platform_fee_bp"
                        />
                    </li>
                    <li>
                        <ValueView
                            type="int_list"
                            value={[60, 1440]}
                            settingKey="reminders.minutes_before"
                        />
                    </li>
                </ul>,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        },
    );
});
