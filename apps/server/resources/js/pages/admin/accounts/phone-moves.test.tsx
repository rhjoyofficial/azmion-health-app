// The queue of open support number moves (plan-WP-08 decision 37): masked phones, the two match
// results as words, the status of each request and a link to its page. Both languages, Light and
// Night, axe clean.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { PhoneMoveRow, PhoneMovesPageProps } from '@/types/admin-pages';
import PhoneMoves from './phone-moves';

const rows: PhoneMoveRow[] = [
    {
        requestId: 'm1',
        returns: false,
        accountName: 'Amina Begum',
        oldPhoneMasked: '*******111',
        newPhoneMasked: '*******222',
        status: 'pending',
        nameMatched: true,
        birthDateMatched: false,
        earlier: { objected: 0, refused: 0, lastObjectedAt: null },
        otherClaims: 0,
        createdAt: '2026-12-20T10:00:00+06:00',
        url: '/admin/phone-moves/m1',
    },
    {
        requestId: 'm2',
        returns: false,
        accountName: 'Karim Uddin',
        oldPhoneMasked: '*******333',
        newPhoneMasked: '*******444',
        status: 'verified',
        nameMatched: true,
        birthDateMatched: true,
        earlier: { objected: 0, refused: 0, lastObjectedAt: null },
        otherClaims: 0,
        createdAt: '2026-12-21T11:00:00+06:00',
        url: '/admin/phone-moves/m2',
    },
];

const props: PhoneMovesPageProps = { moves: pageOf(rows) };

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/phone-moves', {
        permissions: ['accounts.phone_move.approve'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'number move queue, %s',
    (_name, look) => {
        it('has the title, the rows and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<PhoneMoves {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Number move requests' : 'নম্বর স্থানান্তরের অনুরোধ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', { name: 'Amina Begum' }),
            ).toHaveAttribute('href', '/admin/phone-moves/m1');
            expect(
                screen.getByText(
                    en ? 'Waiting for the check' : 'যাচাইয়ের অপেক্ষায়',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    en
                        ? 'Checked, waiting for approval'
                        : 'যাচাই হয়েছে, অনুমোদনের অপেক্ষায়',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('number move queue', () => {
    it('shows masked phones and the match results as words', () => {
        renderKit(<PhoneMoves {...props} />);
        const table = screen.getByRole('table');
        const first = within(table).getByRole('row', { name: /Amina Begum/ });

        expect(within(first).getByText('*******111')).toBeInTheDocument();
        expect(within(first).getByText('*******222')).toBeInTheDocument();
        expect(within(first).getByText('Name matches')).toBeInTheDocument();
        expect(
            within(first).getByText('Birth date differs'),
        ).toBeInTheDocument();
        expect(
            within(first).getByText('20/12/2026 10:00 am'),
        ).toBeInTheDocument();
    });

    it('no open request: the empty state', () => {
        renderKit(<PhoneMoves moves={pageOf([])} />);

        expect(screen.getByText('No open requests')).toBeInTheDocument();
    });
});

describe('the marks of a request that needs more care', () => {
    const marks = [
        'Asks for its number back',
        'Other numbers asking: 2',
        'Stopped by the owner before: 1',
        'Refused before: 3',
    ];

    it('stand in its row, and in no other', () => {
        renderKit(
            <PhoneMoves
                moves={pageOf([
                    {
                        ...rows[0],
                        returns: true,
                        otherClaims: 2,
                        earlier: {
                            objected: 1,
                            refused: 3,
                            lastObjectedAt: '2026-12-15T09:00:00+06:00',
                        },
                    },
                    rows[1],
                ])}
            />,
        );
        const table = within(screen.getByRole('table'));
        const marked = within(table.getByRole('row', { name: /Amina Begum/ }));
        const plain = within(table.getByRole('row', { name: /Karim Uddin/ }));

        for (const words of marks) {
            expect(marked.getByText(words)).toBeInTheDocument();
            expect(plain.queryByText(words)).toBeNull();
        }
    });
});
