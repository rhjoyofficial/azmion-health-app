// The profile completeness bar (FR-ACC-17, PA-84, plan-WP-08 decision 5): "Profile {n}% complete" as
// a progress bar a screen reader can read, and under 100% the prompt with the fields still missing.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RequiredProfileField } from '@/types/accounts-pages';
import { CompletenessBar } from './completeness-bar';
import { looks, useLooks, wear } from '@/kit/test/accounts';

const every: RequiredProfileField[] = [
    'name',
    'birth_date',
    'sex',
    'area',
    'blood_group',
    'preferred_language',
];

useLooks();

describe.each(looks)('CompletenessBar, %s, %s', (locale, theme) => {
    it('has no axe violation, part done and full', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <CompletenessBar pct={75} missing={['area']} />
                <CompletenessBar pct={100} missing={[]} />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('CompletenessBar', () => {
    it('reads the percent in words and as a progress bar', () => {
        renderKit(<CompletenessBar pct={75} missing={['area']} />);

        const bar = screen.getByRole('progressbar', {
            name: 'Profile 75% complete',
        });

        expect(bar).toHaveAttribute('aria-valuenow', '75');
        expect(bar).toHaveAttribute('aria-valuemin', '0');
        expect(bar).toHaveAttribute('aria-valuemax', '100');
    });

    it('asks to complete the profile and names what is missing', () => {
        renderKit(
            <CompletenessBar pct={50} missing={['birth_date', 'area']} />,
        );

        expect(screen.getByText('Complete your profile')).toBeVisible();
        expect(screen.getByText('Birth date')).toBeVisible();
        expect(screen.getByText('Area')).toBeVisible();
    });

    it('asks for nothing at 100%', () => {
        renderKit(<CompletenessBar pct={100} missing={[]} />);

        expect(
            screen.getByRole('progressbar', { name: 'Profile 100% complete' }),
        ).toBeVisible();
        expect(screen.queryByText('Complete your profile')).toBeNull();
    });

    it('keeps a wrong percent inside 0 to 100', () => {
        renderKit(<CompletenessBar pct={140} missing={[]} />);

        expect(screen.getByRole('progressbar')).toHaveAttribute(
            'aria-valuenow',
            '100',
        );
    });

    it('writes the percent in Bangla digits when the person chose them', () => {
        renderKit(<CompletenessBar pct={75} missing={[]} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(
            screen.getByRole('progressbar', { name: 'প্রোফাইল ৭৫% সম্পূর্ণ' }),
        ).toBeVisible();
    });

    it('has a word for every field that can be missing, in both languages', () => {
        for (const locale of ['en', 'bn'] as const) {
            const words = messagesFor(locale);

            for (const field of every) {
                expect(
                    words[`accounts.completeness.field.${field}`],
                    field,
                ).toBeTruthy();
            }
        }
    });
});
