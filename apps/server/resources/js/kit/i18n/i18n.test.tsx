import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { createTranslator, I18nProvider, useI18n } from './i18n';

const en = {
    'common.greeting': 'Hello {name}',
    'common.items.one': '{count} item',
    'common.items.other': '{count} items',
    'common.emergency': 'Call 999 now',
};
const bn = {
    'common.greeting': 'নমস্কার {name}',
    'common.items.other': '{count}টি জিনিস',
    'common.emergency': 'এখনই 999 নম্বরে ফোন করুন',
};

describe('t()', () => {
    it('replaces placeholders', () => {
        const t = createTranslator('en', en, 'latin', 'lakh');

        expect(t('common.greeting', { name: 'Rahim' })).toBe('Hello Rahim');
    });

    it('chooses English plurals by count; Bangla uses .other', () => {
        const tEn = createTranslator('en', en, 'latin', 'lakh');
        const tBn = createTranslator('bn', bn, 'latin', 'lakh');

        expect(tEn('common.items', { count: 1 })).toBe('1 item');
        expect(tEn('common.items', { count: 3 })).toBe('3 items');
        expect(tBn('common.items', { count: 1 })).toBe('1টি জিনিস');
    });

    it('formats number values by the digits and grouping settings, but never literal digits in the text (R18)', () => {
        const t = createTranslator('bn', bn, 'bangla', 'lakh');

        expect(t('common.items', { count: 125000 })).toBe('১,২৫,০০০টি জিনিস');
        expect(t('common.emergency')).toBe('এখনই 999 নম্বরে ফোন করুন');
    });

    it('shows the key itself and logs an error for a missing key', () => {
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        const t = createTranslator('en', en, 'latin', 'lakh');

        expect(t('common.nope')).toBe('common.nope');
        expect(error).toHaveBeenCalledOnce();
    });
});

describe('I18nProvider', () => {
    function Greeting() {
        const { t, locale } = useI18n();

        return (
            <p>
                {locale}: {t('common.greeting', { name: 'Karim' })}
            </p>
        );
    }

    it('gives components t() and the locale', () => {
        render(
            <I18nProvider
                locale="bn"
                messages={bn}
                digits="latin"
                grouping="lakh"
            >
                <Greeting />
            </I18nProvider>,
        );

        expect(screen.getByText('bn: নমস্কার Karim')).toBeInTheDocument();
    });
});
