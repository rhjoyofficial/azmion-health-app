import { describe, expect, it } from 'vite-plus/test';
import { cn } from './utils';

describe('cn() knows the kit utilities', () => {
    it('keeps a type style next to a text colour', () => {
        expect(cn('text-body', 'text-text-primary')).toBe(
            'text-body text-text-primary',
        );
    });

    it('lets a later type style replace an earlier one', () => {
        expect(cn('text-body', 'text-caption')).toBe('text-caption');
    });

    it('lets a later shadow and radius replace earlier ones', () => {
        expect(
            cn('rounded-sm shadow-card', 'rounded-lg shadow-modal')
                .split(' ')
                .sort(),
        ).toEqual(['rounded-lg', 'shadow-modal']);
    });
});
