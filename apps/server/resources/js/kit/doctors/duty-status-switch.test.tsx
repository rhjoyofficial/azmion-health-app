// The duty switch (plan-WP-11 decision 43, group E1): it shows the server's word, sends one of the
// three words, and says why it cannot be used.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ShiftsPageProps } from '@/types/doctors-pages';
import { DutyStatusSwitch } from './duty-status-switch';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const onDuty: ShiftsPageProps['duty'] = {
    isOnShift: true,
    shiftEndsAt: '2027-01-15T18:00:00+06:00',
    availability: 'off',
    blockedBy: null,
    setUrl: '/console/duty/status',
};

afterEach(() => vi.useRealTimers());
beforeEach(() => {
    // The day of the samples: a time alone is a time of today.
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2027-01-15T06:00:00Z'),
    });
    vi.clearAllMocks();
});

describe('duty switch', () => {
    it.each(['bn', 'en'] as const)('has words in %s', async (locale) => {
        const { container } = renderKit(<DutyStatusSwitch duty={onDuty} />, {
            locale,
        });

        for (const key of ['available', 'break', 'off']) {
            expect(
                screen.getByRole('radio', {
                    name: w(locale, `roster.duty.${key}`),
                }),
            ).toBeEnabled();
        }
        expect(screen.getByText(new RegExp('6:00 pm'))).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('sends the word and goes on showing what the server said', async () => {
        renderKit(<DutyStatusSwitch duty={onDuty} />);
        await userEvent.click(screen.getByRole('radio', { name: 'On duty' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/console/duty/status',
            { status: 'available' },
        ]);
        expect(screen.getByRole('radio', { name: 'Off' })).toBeChecked();
    });

    it('sends a break as "break"', async () => {
        renderKit(
            <DutyStatusSwitch
                duty={{ ...onDuty, availability: 'available' }}
            />,
        );
        await userEvent.click(
            screen.getByRole('radio', { name: 'Short break' }),
        );

        expect(post.mock.calls[0][1]).toEqual({ status: 'break' });
    });

    it.each([
        ['not_on_shift', null, 'Off'],
        ['doctor_consent_required', 'off', 'Off'],
        ['in_consult', 'busy', 'On duty'],
    ] as const)(
        'says why it is locked: %s',
        (blockedBy, availability, shown) => {
            renderKit(
                <DutyStatusSwitch
                    duty={{ ...onDuty, blockedBy, availability, setUrl: null }}
                />,
            );

            expect(screen.getByRole('radio', { name: shown })).toBeChecked();
            for (const radio of screen.getAllByRole('radio')) {
                expect(radio).toBeDisabled();
            }
            expect(
                screen.getByText(
                    new RegExp(w('en', `roster.duty.blocked.${blockedBy}`)),
                ),
            ).toBeInTheDocument();
        },
    );
});
