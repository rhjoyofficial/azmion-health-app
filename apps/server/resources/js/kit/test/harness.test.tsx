import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { expectNoAxeViolations } from './setup';

function Counter() {
    const [count, setCount] = useState(0);

    return (
        <main>
            <h1>Harness</h1>
            <button type="button" onClick={() => setCount(count + 1)}>
                Pressed {count}
            </button>
        </main>
    );
}

describe('test harness', () => {
    it('runs in jsdom with Testing Library, jest-dom matchers and user-event', async () => {
        expect(typeof window).toBe('object');

        render(<Counter />);
        const button = screen.getByRole('button', { name: 'Pressed 0' });
        expect(button).toBeInTheDocument();

        await userEvent.setup().click(button);

        expect(button).toHaveTextContent('Pressed 1');
    });

    it('runs axe-core on a rendered tree', async () => {
        const { container } = render(<Counter />);

        await expectNoAxeViolations(container);
    });

    it('lets axe-core report a real violation', async () => {
        const { container } = render(
            <main>
                {/* oxlint-disable-next-line jsx-a11y/control-has-associated-label -- the missing name is the point */}
                <button type="button" />
            </main>,
        );

        await expect(expectNoAxeViolations(container)).rejects.toThrow(
            /button-name/,
        );
    });
});
