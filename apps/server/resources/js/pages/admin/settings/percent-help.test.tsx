// WP-09 step 5 follow-up D5d (screens.md R1-17; the owner's round of 21 Dec): the AD-32 help line
// of a key edited as percent says percent words, not "in basis points (2000 = 20%)". The page
// shows a percent help line of its own (admin_settings.percent_help.<key>, bn and en); the
// settings catalogue text, which the spec yardstick reads, stays as it is. Other keys keep the
// catalogue line.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import {
    FEE_URL,
    PIN_URL,
    pinLimitShow,
    settingShow,
} from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import SettingShow from './show';

const root = process.cwd();

/** The keys the catalogue types `bp`: the editor shows them as a percent (plan-WP-09 decision 9). */
const percentKeys = [
    ...readFileSync(
        join(root, 'database/data/settings-catalogue.php'),
        'utf8',
    ).matchAll(/'key' => '([a-z0-9_.]+)',[^\n]*'type' => 'bp'/g),
].map((match) => match[1]!);

function adminSettingsWords(locale: 'bn' | 'en'): Record<string, string> {
    return JSON.parse(
        readFileSync(
            join(root, `lang/json/admin_settings/${locale}.json`),
            'utf8',
        ),
    ) as Record<string, string>;
}

const feeLine = {
    en: 'Platform share of the consult fee, as a percent.',
    bn: 'পরামর্শ ফি-তে প্ল্যাটফর্মের অংশ, শতাংশে।',
} as const;

const basisPoints = /basis point|বেসিস পয়েন্ট/i;

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('AD-32 help line of a key edited as percent (D5d)', () => {
    it('reads the percent keys from the catalogue', () => {
        expect(percentKeys).toContain('payments.platform_fee_bp');
        expect(percentKeys).not.toContain('ai.confidence_bands');
    });

    it.each(['en', 'bn'] as const)(
        'every percent key has a percent help line in %s, with no basis points',
        (locale) => {
            const words = adminSettingsWords(locale);

            for (const key of percentKeys) {
                const line = words[`admin_settings.percent_help.${key}`];

                expect(typeof line, key).toBe('string');
                expect(line, key).not.toMatch(basisPoints);
            }
        },
    );

    it.each(['en', 'bn'] as const)(
        'the platform fee editor shows the percent line, not basis points, %s',
        (locale) => {
            setAdminPage(FEE_URL, { permissions: ['settings.edit'] });
            renderKit(<SettingShow {...settingShow()} />, { locale });

            expect(screen.getByText(feeLine[locale])).toBeInTheDocument();
            expect(screen.queryByText(basisPoints)).toBeNull();
        },
    );

    it.each(['en', 'bn'] as const)(
        'FIN, read only, sees the same percent line, %s',
        (locale) => {
            setAdminPage(FEE_URL, {
                permissions: ['admin.settings.read_money'],
            });
            renderKit(<SettingShow {...settingShow({ canEdit: false })} />, {
                locale,
            });

            expect(screen.getByText(feeLine[locale])).toBeInTheDocument();
            expect(screen.queryByText(basisPoints)).toBeNull();
        },
    );

    it.each(['en', 'bn'] as const)(
        'a key not edited as percent keeps its catalogue line, %s',
        (locale) => {
            setAdminPage(PIN_URL, { permissions: ['settings.edit'] });
            renderKit(<SettingShow {...pinLimitShow()} />, { locale });

            expect(
                screen.getByText(
                    w(
                        locale,
                        'settings_catalogue.pin.max_attempts.description',
                    ),
                ),
            ).toBeInTheDocument();
        },
    );

    it('leaves the settings catalogue text as the spec yardstick reads it', () => {
        expect(
            w('en', 'settings_catalogue.payments.platform_fee_bp.description'),
        ).toBe(
            'Platform share of the consult fee, in basis points (2000 = 20%).',
        );
    });
});
