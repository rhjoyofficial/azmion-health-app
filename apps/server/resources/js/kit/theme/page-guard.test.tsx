// One broken part of a page must not leave it white: kind words in the language of the page, a way on, and we are told.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { PageGuard } from './page-guard';

const told = vi.fn(() => Promise.resolve(new Response()));

function Broken(): never {
    throw new RangeError('A name of somebody, 01811000001');
}

beforeEach(() => {
    told.mockClear();
    vi.stubGlobal('fetch', told);
    // React writes every caught error to the console too.
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe.each(['bn', 'en'] as const)('a page that breaks, %s', (locale) => {
    it('says so and gives a way on', async () => {
        const again = vi.fn();
        renderKit(
            <PageGuard onReload={again}>
                <Broken />
            </PageGuard>,
            { locale },
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            w(locale, 'feedback.error_page.500.title'),
        );
        expect(
            screen.getByText(w(locale, 'feedback.error_page.500.message')),
        ).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', {
                name: w(locale, 'feedback.error_page.reload'),
            }),
        );
        expect(again).toHaveBeenCalledOnce();
    });
});

it('tells us the kind of the error and the page, never its words', () => {
    renderKit(
        <PageGuard>
            <Broken />
        </PageGuard>,
    );

    expect(told).toHaveBeenCalledOnce();
    const [url, options] = told.mock.calls[0] as unknown as [
        string,
        RequestInit,
    ];
    expect(url).toBe('/policy-reports');
    expect(JSON.parse(options.body as string)).toEqual({
        'page-error': {
            'document-uri': window.location.href,
            name: 'RangeError',
        },
    });
});

it('is gone with the next page', () => {
    const { rerender } = renderKit(
        <PageGuard>
            <Broken />
        </PageGuard>,
    );
    rerender(
        <PageGuard>
            <p>The next page</p>
        </PageGuard>,
    );

    expect(screen.getByText('The next page')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
});
