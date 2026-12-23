// WB-29, the website's own error page (plan-WP-10 decisions 15, 17 and 41, lead decision K7).
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import SiteError from './error';

describeSitePage(SiteError, 'error');

it('404: the way home and to a doctor, the number, and no "try again"', () => {
    showSitePage(SiteError, 'error');

    expect(screen.getByText('Error 404')).toBeVisible();
    expect(
        main().getByRole('link', { name: 'Go to the home page' }),
    ).toHaveAttribute('href', '/en');
    expect(main().getByRole('link', { name: 'Find a doctor' })).toHaveAttribute(
        'href',
        '/en/doctors',
    );
    expect(main().getByRole('link', { name: 'Call 999' })).toHaveAttribute(
        'href',
        'tel:999',
    );
    expect(main().queryByRole('button')).toBeNull();
});

it.each([429, 500, 503] as const)('%i can be tried again', (status) => {
    showSitePage(SiteError, 'error', { props: { status } });

    expect(
        main().getByRole('button', { name: 'Reload the page' }),
    ).toBeVisible();
    expect(
        main().getByRole('link', { name: 'Go to the home page' }),
    ).toBeVisible();
});
