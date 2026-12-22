// The gallery shows the one doctor card in its states (shared base of WP-10 and WP-11), so the
// gallery's browser run checks it with contrast on, in Light and Night, bn and en.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import DataSection from './data';

describe('gallery, data section', () => {
    it('shows the doctor card full, as a link, and with nothing optional; every sample name says so', () => {
        renderKit(<DataSection />);

        const cards = screen.getAllByRole('article');
        expect(cards).toHaveLength(3);
        for (const card of cards) {
            expect(card).toHaveTextContent('(Sample)');
        }
        expect(cards[0]).toHaveTextContent('Next free time');
        expect(cards[1]?.querySelector('h4 a')).not.toBeNull();
        expect(cards[2]).toHaveTextContent('No free time listed');
    });
});
