// WP-09 step 5 follow-up D5b (screens.md R1-18; the owner's round of 21 Dec): the AD-34 empty
// state sits inside a card, as the other WP-09 pages put theirs (the same AdminCard as the import
// card below it), in both languages.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { areasProps } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import AreasIndex from './index';

describe.each(['en', 'bn'] as const)('AD-34 empty, %s', (locale) => {
    it('puts the empty state in a card like the import card of the page', () => {
        setAdminPage('/admin/areas/d1/children', {
            permissions: ['admin.areas.manage'],
        });
        renderKit(<AreasIndex {...areasProps({ nodes: [] })} />, { locale });

        const emptyCard = screen
            .getByText(w(locale, 'admin_areas.empty.title'))
            .closest('section');
        const importCard = screen
            .getByRole('heading', {
                name: w(locale, 'admin_areas.import.title'),
            })
            .closest('section');

        expect(importCard).not.toBeNull();
        expect(emptyCard).not.toBeNull();
        expect(emptyCard).not.toBe(importCard);
        expect(emptyCard?.className).toBe(importCard?.className);
        expect(
            screen.getByText(w(locale, 'admin_areas.empty.message')),
        ).toBeInTheDocument();
    });
});
