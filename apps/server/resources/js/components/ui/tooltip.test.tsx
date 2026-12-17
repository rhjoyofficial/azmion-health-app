// The tooltip arrow follows the bubble colour (plan-WP-06 step 6): callers change the colour with
// the --tooltip-bg variable, which replaces the default rather than stacking with it.
import { describe, expect, it } from 'vite-plus/test';
import { cn } from '@/lib/utils';

describe('tooltip colour', () => {
    it('keeps only the caller value of --tooltip-bg', () => {
        const merged = cn(
            '[--tooltip-bg:var(--primary)] bg-(--tooltip-bg)',
            '[--tooltip-bg:var(--color-night-900)] px-3',
        );

        expect(merged.split(' ').sort()).toEqual(
            [
                '[--tooltip-bg:var(--color-night-900)]',
                'bg-(--tooltip-bg)',
                'px-3',
            ].sort(),
        );
    });
});
