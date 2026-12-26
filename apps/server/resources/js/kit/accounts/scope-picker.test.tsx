// The ticks of a caregiver link and of a family share (plan-WP-08 decisions 17 and 21, PA-90, PA-91):
// one tick per thing the other person may see or do, in the glossary words. Nothing is ticked that
// the person did not tick; "Give the consult consent for me" needs "Join calls" (RT-03).
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CaregiverScope, FamilyShareScope } from '@/types/accounts-pages';
import { ScopePicker, withScopeRules } from './scope-picker';
import { looks, useLooks, wear } from '@/kit/test/accounts';

const caregiverScopes: CaregiverScope[] = [
    'bookings',
    'consults',
    'consult_on_behalf',
    'prescriptions',
    'vault_all',
    'payments',
    'act_for',
    'recordings',
];

const shareScopes: FamilyShareScope[] = [
    'profile',
    'bookings',
    'consults',
    'prescriptions',
    'vault_all',
    'payments',
];

function Harness({
    start = [],
    onChange,
    offered = caregiverScopes,
    shared,
    error,
}: {
    start?: CaregiverScope[];
    onChange?: (next: CaregiverScope[]) => void;
    offered?: CaregiverScope[];
    shared?: boolean;
    error?: string;
}) {
    const [value, setValue] = useState<CaregiverScope[]>(start);

    return (
        <ScopePicker
            legend="What they may see and do"
            offered={offered}
            shared={shared}
            value={value}
            error={error}
            onChange={(next) => {
                setValue(next);
                onChange?.(next);
            }}
        />
    );
}

useLooks();

describe.each(looks)('ScopePicker, %s, %s', (locale, theme) => {
    it('has no axe violation, with an error', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <Harness start={['bookings']} error="Choose at least one." />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('ScopePicker', () => {
    it('offers each scope as one tick in the glossary words, none ticked', () => {
        renderKit(<Harness />);

        const names = [
            'Book consults, see them, and read and hear what is told to the doctor',
            'Join calls',
            'Give the consult consent for me',
            'See prescriptions',
            'See health records',
            'Pay',
            'Update profile details for me',
            'See recordings',
        ];

        for (const name of names) {
            expect(screen.getByRole('checkbox', { name })).not.toBeChecked();
        }

        expect(screen.getAllByRole('checkbox')).toHaveLength(names.length);
        expect(
            screen.getByRole('group', { name: 'What they may see and do' }),
        ).toBeVisible();
    });

    it('has a word for every scope in both languages', () => {
        for (const locale of ['en', 'bn'] as const) {
            const words = messagesFor(locale);

            for (const scope of [...caregiverScopes, ...shareScopes]) {
                expect(words[`accounts.scopes.${scope}`], scope).toBeTruthy();
            }

            expect(words['accounts.scopes.bookings_shared']).toBeTruthy();
        }
    });

    it('says less for a share than for a caregiver: who only sees the consults books nothing', () => {
        renderKit(<Harness offered={['bookings']} shared />);

        expect(
            screen.getByRole('checkbox', { name: 'See my consults' }),
        ).toBeVisible();
    });

    it('shows only the scopes offered', () => {
        renderKit(
            <Harness
                offered={caregiverScopes.filter((s) => s !== 'recordings')}
            />,
        );

        expect(
            screen.queryByRole('checkbox', { name: 'See recordings' }),
        ).toBeNull();
    });

    it('gives back the ticks in the order offered', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(<Harness onChange={onChange} />);

        await user.click(screen.getByRole('checkbox', { name: 'Pay' }));
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Book consults, see them, and read and hear what is told to the doctor',
            }),
        );

        expect(onChange).toHaveBeenLastCalledWith(['bookings', 'payments']);

        await user.click(screen.getByRole('checkbox', { name: 'Pay' }));

        expect(onChange).toHaveBeenLastCalledWith(['bookings']);
    });

    it('keeps "Give the consult consent for me" off until "Join calls" is ticked', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(<Harness onChange={onChange} />);

        const onBehalf = screen.getByRole('checkbox', {
            name: 'Give the consult consent for me',
        });

        expect(onBehalf).toBeDisabled();
        expect(screen.getByText('Tick "Join calls" first.')).toBeVisible();

        await user.click(screen.getByRole('checkbox', { name: 'Join calls' }));
        expect(onBehalf).toBeEnabled();
        await user.click(onBehalf);
        expect(onChange).toHaveBeenLastCalledWith([
            'consults',
            'consult_on_behalf',
        ]);
    });

    it('takes the consult consent away when "Join calls" is unticked', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                start={['consults', 'consult_on_behalf', 'payments']}
                onChange={onChange}
            />,
        );

        await user.click(screen.getByRole('checkbox', { name: 'Join calls' }));

        expect(onChange).toHaveBeenLastCalledWith(['payments']);
    });

    it('shows the family share scopes, with "See name, age and sex" for profile', () => {
        renderKit(
            <ScopePicker<FamilyShareScope>
                legend="Share with Karim"
                offered={shareScopes}
                value={['profile']}
                onChange={() => undefined}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: 'See name, age and sex' }),
        ).toBeChecked();
        expect(screen.getAllByRole('checkbox')).toHaveLength(6);
    });

    it('can be shown read-only', () => {
        renderKit(
            <ScopePicker<CaregiverScope>
                legend="What they may see and do"
                offered={caregiverScopes}
                value={['bookings']}
                onChange={() => undefined}
                disabled
            />,
        );

        for (const box of screen.getAllByRole('checkbox')) {
            expect(box).toBeDisabled();
        }
    });
});

describe('withScopeRules', () => {
    it('drops the consult consent without the calls and keeps the offered order', () => {
        expect(
            withScopeRules(
                ['payments', 'consult_on_behalf', 'bookings'],
                caregiverScopes,
            ),
        ).toEqual(['bookings', 'payments']);
        expect(
            withScopeRules(['consult_on_behalf', 'consults'], caregiverScopes),
        ).toEqual(['consults', 'consult_on_behalf']);
    });

    it('drops a scope that is not offered', () => {
        expect(
            withScopeRules(
                ['recordings', 'bookings'],
                caregiverScopes.filter((scope) => scope !== 'recordings'),
            ),
        ).toEqual(['bookings']);
    });
});
