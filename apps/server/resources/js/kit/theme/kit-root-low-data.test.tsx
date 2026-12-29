// Low data on <html> (plan-WP-10 decision 32, plan review R20): the server prints the attribute on the
// first load, the switch reloads props only, so KitRoot sets it and takes it away again.
import { render } from '@testing-library/react';
import { afterEach, expect, it } from 'vite-plus/test';
import { setPageProps } from '@/kit/test/setup';
import { KitRoot, preloadMessages } from './kit-root';

function visit(lowData: boolean) {
    setPageProps({
        brand: {
            name_en: 'Dorodi',
            name_bn: 'দরদী',
            name: 'Dorodi',
            logo_url: '/brand/dorodi-mark-full-colour.svg',
            css_vars: {},
            version: 'v1',
        },
        prefs: {
            locale: 'en',
            locales: ['bn', 'en'],
            digits: 'latin',
            number_grouping: 'lakh',
            large_text: false,
            low_data: lowData,
            theme: 'light',
        },
    });

    return (
        <KitRoot>
            <p>Page</p>
        </KitRoot>
    );
}

afterEach(() => {
    delete document.documentElement.dataset.lowData;
});

it('sets data-low-data when low data goes on and removes it when it goes off', async () => {
    await preloadMessages('en');
    const root = document.documentElement;
    const view = render(visit(false));
    expect(root).not.toHaveAttribute('data-low-data');

    view.rerender(visit(true));
    expect(root).toHaveAttribute('data-low-data');

    view.rerender(visit(false));
    expect(root).not.toHaveAttribute('data-low-data');
});

it('takes away the attribute the server printed when the page says low data is off', async () => {
    await preloadMessages('en');
    document.documentElement.dataset.lowData = '';
    render(visit(false));

    expect(document.documentElement).not.toHaveAttribute('data-low-data');
});
