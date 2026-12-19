// The holding page of `/` until WP-10 builds the website home (plan-WP-09 decision 47): the kit's
// WebsiteLayout with one StateBlock, both languages, no axe violation. WP-10 removes this page and
// this test together with the route.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Holding from './holding';

beforeEach(() => {
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('holding page, %s', (locale) => {
    it('one h1, no axe violation', async () => {
        const { container } = renderKit(<Holding />, { locale });

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        await expectNoAxeViolations(container);
    });
});

describe('holding page', () => {
    it('says the website is coming, in English and in Bangla', () => {
        const { unmount } = renderKit(<Holding />, { locale: 'en' });
        expect(
            screen.getByText('The website is coming soon'),
        ).toBeInTheDocument();
        unmount();

        renderKit(<Holding />, { locale: 'bn' });
        expect(screen.getByText('ওয়েবসাইট শিগগির আসছে')).toBeInTheDocument();
    });
});
