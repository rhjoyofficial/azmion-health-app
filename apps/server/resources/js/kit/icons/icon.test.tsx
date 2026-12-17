import { render, screen } from '@testing-library/react';
import { HeartPulse } from 'lucide-react';
import { describe, expect, it } from 'vite-plus/test';
import { Icon } from './icon';

describe('Icon', () => {
    it('is hidden from screen readers without a label', () => {
        const { container } = render(<Icon icon={HeartPulse} />);
        const svg = container.querySelector('svg');

        expect(svg).toHaveAttribute('aria-hidden', 'true');
        expect(svg?.getAttribute('class')).toContain('size-[var(--size-icon)]');
        expect(svg).toHaveAttribute('stroke-width', '1.75');
    });

    it('is an image with a name when labelled, small size and primary tone', () => {
        render(
            <Icon
                icon={HeartPulse}
                label="Heart rate"
                size="sm"
                tone="primary"
            />,
        );
        const svg = screen.getByRole('img', { name: 'Heart rate' });

        expect(svg.getAttribute('class')).toContain(
            'size-[var(--size-icon-sm)]',
        );
        expect(svg.getAttribute('class')).toContain('text-icon-primary');
    });
});
