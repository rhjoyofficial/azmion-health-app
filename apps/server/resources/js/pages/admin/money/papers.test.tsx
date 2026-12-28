// Finance looks at the papers (plan-WP-13 decision 36): kind, number, sum and time of each, and a link only where a file is.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { FinancePaperRow, FinancePapersPage } from '@/types/payment-pages';
import FinancePapers from './papers';

const FILE = '/admin/money/papers/p1?file=f1&expires=1&signature=s';
const row = (over: Partial<FinancePaperRow> = {}): FinancePaperRow => ({
    number: 'RCT-2027-000001',
    kind: 'receipt',
    totalTaka: 125_000,
    issuedAt: '2027-01-15T14:05:00Z',
    url: FILE,
    ...over,
});
const papers = (
    data: FinancePaperRow[],
    has_more = false,
): FinancePapersPage => ({
    papers: {
        data,
        meta: { limit: 20, has_more, next_cursor: has_more ? 'next' : null },
    },
});

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/money/papers', {
        permissions: ['payments.ledger.read'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the papers, %s',
    (_name, look) => {
        it('has words for everything, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <FinancePapers
                    {...papers([
                        row({
                            number: 'CRN-2027-000001',
                            kind: 'credit_note',
                            url: null,
                        }),
                        row({ number: 'INV-2027-000001', kind: 'invoice' }),
                        row(),
                    ])}
                />,
                { locale: look.locale },
            );

            expect(container.textContent).not.toMatch(
                /papers\.|admin_nav\.|undefined|null/,
            );
            await expectNoAxeViolations(container);
        });
    },
);

it('shows number, kind, time and sum of a paper, and opens its file with a link that is no page of ours', () => {
    renderKit(<FinancePapers {...papers([row()])} />, { locale: 'en' });

    const shown = screen.getByRole('row', { name: /RCT-2027-000001/ });
    expect(shown).toHaveTextContent('Receipt');
    expect(shown).toHaveTextContent('15/01/2027 8:05 pm');
    expect(shown).toHaveTextContent('1,25,000৳');
    expect(
        within(shown).getByRole('link', {
            name: w('en', 'papers.page.open_label', {
                number: 'RCT-2027-000001',
            }),
        }),
    ).toHaveAttribute('href', FILE);
});

it('says that a file is being made, and gives no link that leads nowhere', () => {
    renderKit(<FinancePapers {...papers([row({ url: null })])} />, {
        locale: 'en',
    });

    const shown = screen.getByRole('row', { name: /RCT-2027-000001/ });
    expect(shown).toHaveTextContent(w('en', 'papers.page.making'));
    expect(within(shown).queryByRole('link')).toBeNull();
});

it('offers more only when there is more, and says when there is nothing', () => {
    const more = () =>
        screen.queryByRole('button', {
            name: w('en', 'data.pagination.load_more'),
        });
    const { unmount } = renderKit(
        <FinancePapers {...papers([row()], true)} />,
        {
            locale: 'en',
        },
    );
    expect(more()).toBeInTheDocument();
    unmount();

    renderKit(<FinancePapers {...papers([])} />, { locale: 'en' });
    expect(more()).toBeNull();
    expect(screen.getByText(w('en', 'papers.page.empty'))).toBeInTheDocument();
});
