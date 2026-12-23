// WB-09, the legal texts (plan-WP-10 decision 23): the list, one text, the consent texts.
import { fireEvent, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import LegalConsent from './legal-consent';
import LegalIndex from './legal-index';
import LegalPage from './legal-page';

describeSitePage(LegalIndex, 'legal-index');
describeSitePage(LegalPage, 'legal-page');
describeSitePage(LegalConsent, 'legal-consent');

const DRAFT =
    'This text is a draft. It is not final until a lawyer has approved it.';

afterEach(() => vi.restoreAllMocks());

describe('the list', () => {
    it('links every page, and the consent texts with their titles', () => {
        showSitePage(LegalIndex, 'legal-index');

        expect(
            main().getByRole('link', { name: 'Privacy policy' }),
        ).toHaveAttribute('href', '/en/legal/privacy');
        expect(
            main().getByRole('link', { name: 'Read the consent texts' }),
        ).toHaveAttribute('href', '/en/legal/consent');
        expect(
            screen.getByText('Consent to keep health records'),
        ).toBeVisible();
    });

    it('a group with nothing in it is away; with nothing at all it says so', () => {
        const { unmount } = showSitePage(LegalIndex, 'legal-index', {
            props: { consent: null },
        });
        expect(main().getAllByRole('heading', { level: 2 })).toHaveLength(1);
        unmount();

        showSitePage(LegalIndex, 'legal-index', {
            props: { pages: [], consent: null },
        });
        expect(screen.getByText('There is no text here yet')).toBeVisible();
    });
});

describe('one text', () => {
    it('a draft says so beside its title and in a line that is printed', () => {
        showSitePage(LegalPage, 'legal-page');

        expect(main().getByText('Draft')).toBeVisible();
        expect(
            screen.getByText(DRAFT).closest('[data-legal-draft]'),
        ).not.toBeNull();
    });

    it('a final text has neither', () => {
        showSitePage(LegalPage, 'legal-page', { props: { isDraft: false } });

        expect(main().queryByText('Draft')).toBeNull();
        expect(screen.queryByText(DRAFT)).toBeNull();
        expect(document.querySelector('[data-legal-draft]')).toBeNull();
    });

    it('its parts are links to the headings on the page', () => {
        showSitePage(LegalPage, 'legal-page');
        const links = within(
            screen.getByRole('navigation', { name: 'On this page' }),
        ).getAllByRole('link');

        expect(links).toHaveLength(4);
        for (const link of links) {
            const target = document.getElementById(
                link.getAttribute('href')!.slice(1),
            );
            expect(target).toHaveTextContent(link.textContent!);
        }
    });

    it('one part or none: no such list', () => {
        const page = siteContentProps('en')['legal-page'];
        showSitePage(LegalPage, 'legal-page', {
            props: { blocks: page.blocks.slice(0, 2) },
        });

        expect(main().queryByRole('navigation')).toBeNull();
    });

    it('prints with the print of the browser', () => {
        const print = vi
            .spyOn(window, 'print')
            .mockImplementation(() => undefined);
        showSitePage(LegalPage, 'legal-page');

        fireEvent.click(screen.getByRole('button', { name: 'Print' }));
        expect(print).toHaveBeenCalledOnce();
    });
});

describe('the consent texts', () => {
    it('each with its version; only a draft has the mark and the line', () => {
        showSitePage(LegalConsent, 'legal-consent');

        expect(screen.getByText('Version 2')).toBeVisible();
        expect(screen.getByText('Version 1')).toBeVisible();
        expect(main().getAllByText('Draft')).toHaveLength(1);
        expect(screen.getAllByText(DRAFT)).toHaveLength(1);
    });

    it('none published: the empty state, and nothing to print', () => {
        showSitePage(LegalConsent, 'legal-consent', { props: { texts: [] } });

        expect(screen.getByText('There is no text here yet')).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Print' })).toBeNull();
    });
});
