// The duty switch of a doctor whose work is stopped (browser walk L4): locked, and it says why.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { DutyStatusSwitch } from './duty-status-switch';

it.each([
    ['suspended', 'en'],
    ['suspended', 'bn'],
    ['registration_ended', 'en'],
    ['registration_ended', 'bn'],
] as const)('%s, %s', async (blockedBy, locale) => {
    const { container } = renderKit(
        <DutyStatusSwitch
            duty={{
                isOnShift: false,
                shiftEndsAt: null,
                availability: null,
                blockedBy,
                setUrl: null,
            }}
        />,
        { locale },
    );

    expect(container).toHaveTextContent(
        w(locale, `roster.duty.blocked.${blockedBy}`),
    );
    expect(container).not.toHaveTextContent(w(locale, 'roster.duty.hint.off'));
    for (const radio of screen.getAllByRole('radio')) {
        expect(radio).toBeDisabled();
    }
    await expectNoAxeViolations(container);
});
