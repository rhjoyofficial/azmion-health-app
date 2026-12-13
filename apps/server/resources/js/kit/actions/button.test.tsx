import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Plus } from 'lucide-react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { renderKit } from '@/kit/test/render';
import { Button } from './button';
import { IconButton } from './icon-button';

describe('Button', () => {
    it('is a 44 px button of type button that clicks', async () => {
        const click = vi.fn();
        const { container } = renderKit(
            <Button icon={Plus} onClick={click}>
                Add
            </Button>,
        );
        const button = screen.getByRole('button', { name: 'Add' });

        expect(button).toHaveAttribute('type', 'button');
        expect(button.className).toContain('min-h-touch');
        await userEvent.click(button);
        expect(click).toHaveBeenCalledOnce();
        await expectNoAxeViolations(container);
    });

    it.each(['primary', 'secondary', 'ghost', 'danger', 'ai'] as const)(
        'renders the %s type',
        (variant) => {
            renderKit(<Button variant={variant}>Go</Button>);

            expect(screen.getByRole('button', { name: 'Go' })).toBeEnabled();
        },
    );

    it('blocks clicks, says busy and announces loading while loading', async () => {
        const click = vi.fn();
        renderKit(
            <Button loading onClick={click}>
                Save
            </Button>,
            { locale: 'bn' },
        );
        const button = screen.getByRole('button');

        expect(button).toBeDisabled();
        expect(button).toHaveAttribute('aria-busy', 'true');
        expect(screen.getByRole('status')).toHaveTextContent('লোড হচ্ছে');
        await userEvent.click(button);
        expect(click).not.toHaveBeenCalled();
    });

    it('small size is the dense variant', () => {
        renderKit(<Button size="sm">Edit</Button>);

        expect(screen.getByRole('button').className).toContain('min-h-9');
    });
});

describe('IconButton', () => {
    it('takes its accessible name from the required label', async () => {
        const { container } = renderKit(
            <TooltipProvider>
                <IconButton icon={Plus} label="Add patient" variant="filled" />
            </TooltipProvider>,
        );

        expect(
            screen.getByRole('button', { name: 'Add patient' }).className,
        ).toContain('size-touch');
        await expectNoAxeViolations(container);
    });
});
