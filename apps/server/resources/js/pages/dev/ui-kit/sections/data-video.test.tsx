// The gallery shows the video player (plan-WP-10 decision 24a), so the gallery's browser run checks it with contrast on.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import DataSection from './data';

it('shows the player before the press, twice, with no address in it', () => {
    renderKit(<DataSection />);

    expect(screen.getAllByRole('button', { name: 'Play' })).toHaveLength(2);
    for (const film of document.querySelectorAll('video')) {
        expect(film).not.toHaveAttribute('src');
    }
});
