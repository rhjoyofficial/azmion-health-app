// The id of a person on a staff page (review RW8E2, H1): plain text in the mono face that a click
// marks whole, and a button that copies it and says so. A hold, a request for a removed dependant
// and the consent log ask for it. Both languages, axe clean.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { AMINA } from '@/kit/test/accounts-admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { PersonId } from './person-id';

describe('person id', () => {
    it.each([
        ['en', 'Copy the ID of Amina Begum', 'Copied'],
        ['bn', 'Amina Begum-এর আইডি কপি করুন', 'কপি হয়েছে'],
    ] as const)(
        'shows the id as text and copies it, %s',
        async (locale, button, copied) => {
            const user = userEvent.setup();
            const writeText = vi.fn(async () => undefined);
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: { writeText },
            });
            const { container } = renderKit(
                <PersonId id={AMINA} name="Amina Begum" />,
                { locale },
            );

            expect(screen.getByText(AMINA)).toHaveClass(
                'text-mono',
                'select-all',
            );

            await user.click(screen.getByRole('button', { name: button }));

            expect(writeText).toHaveBeenCalledExactlyOnceWith(AMINA);
            expect(await screen.findByRole('status')).toHaveTextContent(copied);
            await expectNoAxeViolations(container);
        },
    );
});
