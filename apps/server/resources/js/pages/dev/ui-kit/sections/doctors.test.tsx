// The gallery shows the review pieces of WP-11 in their states, so the gallery's browser run checks them with contrast on.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import DoctorsSection from './doctors';

describe('gallery, doctors section', () => {
    it('shows a document in three states, the doctor, the steps and the decisions, all of them samples', () => {
        renderKit(<DoctorsSection />);

        expect(screen.getAllByRole('article')).toHaveLength(3);
        expect(
            screen.getAllByText('Karim Uddin (Sample)').length,
        ).toBeGreaterThan(0);
        expect(screen.getByText('Accepted')).toBeInTheDocument();
        expect(screen.getByText('Refused')).toBeInTheDocument();
    });
});
