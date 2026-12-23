// PA-91 tab "Who opened my record" (plan-WP-08 decision 20): every opening of the viewer's record,
// or of a dependant's, by someone else, newest first: who, in what role, on what basis, when in
// Dhaka time; emergency openings are marked and say whether they were reviewed. The server filters
// and pages; the page only asks (ListQuery names, `filter[person]`).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, tabs, useLooks, wear } from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AccessLogPageProps, AccessLogRow } from '@/types/accounts-pages';
import AccessLog from './access-log';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const me = { personId: 'p1', name: 'Rahima Begum' };
const child = { personId: 'p2', name: 'Nusrat Jahan' };

const entries: AccessLogRow[] = [
    {
        id: 'a1',
        // 14:05 UTC = 8:05 pm in Dhaka on the same day.
        occurredAt: '2026-12-04T14:05:00Z',
        person: me,
        viewerLabel: 'Dr. Anwar Hossain',
        viewerRole: 'DOC',
        basis: 'consult',
        reviewedAt: null,
    },
    {
        id: 'a2',
        occurredAt: '2026-12-03T05:00:00Z',
        person: child,
        viewerLabel: 'Dr. Shirin Akter',
        viewerRole: 'DUT',
        basis: 'emergency',
        reviewedAt: '2026-12-05T05:00:00Z',
    },
    {
        id: 'a3',
        occurredAt: '2026-12-02T05:00:00Z',
        person: me,
        viewerLabel: 'Dr. Kamal Hasan',
        viewerRole: 'DUT',
        basis: 'emergency',
        reviewedAt: null,
    },
    {
        id: 'a4',
        occurredAt: '2026-12-01T05:00:00Z',
        person: me,
        viewerLabel: 'Support 4F2A',
        viewerRole: 'OPS2',
        basis: 'staff_permission',
        reviewedAt: null,
    },
    {
        id: 'a5',
        occurredAt: '2026-11-30T05:00:00Z',
        person: me,
        viewerLabel: 'Karim Uddin',
        viewerRole: 'CG',
        basis: 'acting_for',
        reviewedAt: null,
    },
];

function page(
    data: AccessLogRow[],
    current = 1,
    last = 1,
): AccessLogPageProps['entries'] {
    return {
        data,
        meta: { page: current, limit: 20, total: last * 20, last_page: last },
        links: {},
    };
}

const props: AccessLogPageProps = {
    tabs,
    people: [me, child],
    filters: { person: null },
    entries: page(entries),
};

const empty: AccessLogPageProps = {
    tabs,
    people: [me],
    filters: { person: null },
    entries: page([]),
};

/** The list row whose heading is `name`. */
function row(name: string): HTMLElement {
    const item = screen.getByRole('heading', { name }).closest('li');

    if (item === null) {
        throw new Error(`No list row with the heading ${name}`);
    }

    return item;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/account/access-log');
});

describe.each(looks)('access log page, %s, %s', (locale, theme) => {
    it('has no axe violation, filled with pages, and empty', async () => {
        wear(theme);

        const first = renderKit(
            <AccessLog {...props} entries={page(entries, 2, 3)} />,
            { locale },
        );

        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(<AccessLog {...empty} />, { locale });

        await expectNoAxeViolations(second.container);
    });
});

describe('access log page', () => {
    it('says which openings are listed', () => {
        renderKit(<AccessLog {...props} />);

        expect(
            screen.getByText(
                'Each time someone else opens health information, it is written here. Opening only the page with the name and address is not listed, and neither are your own visits.',
            ),
        ).toBeVisible();
    });

    it.each([null, '', ' '])(
        'a row without a name (%j) stands with the role alone',
        (viewerLabel) => {
            renderKit(
                <AccessLog
                    {...props}
                    entries={page([{ ...entries[3], viewerLabel }])}
                />,
            );

            const item = row('Staff');

            expect(within(item).getAllByText('Staff')).toHaveLength(1);
            expect(item).not.toHaveTextContent('null');
        },
    );

    it('says who opened it, in what role, why, whose record and when in Dhaka time', () => {
        renderKit(<AccessLog {...props} />);

        const first = row('Dr. Anwar Hossain');

        expect(within(first).getByText('Doctor')).toBeVisible();
        expect(within(first).getByText('For a consult')).toBeVisible();
        expect(within(first).getByText('Record of Rahima Begum')).toBeVisible();
        expect(within(first).getByText('04/12/2026 8:05 pm')).toBeVisible();
        expect(within(first).queryByText('Emergency access')).toBeNull();

        expect(
            within(row('Dr. Shirin Akter')).getByText('Record of Nusrat Jahan'),
        ).toBeVisible();

        const caregiver = row('Karim Uddin');

        expect(within(caregiver).getByText('Caregiver')).toBeVisible();
        expect(
            within(caregiver).getByText('Acting for the patient'),
        ).toBeVisible();
    });

    it('keeps the order the server sent (newest first)', () => {
        renderKit(<AccessLog {...props} />);

        expect(
            within(screen.getByRole('list', { name: 'Who opened my record' }))
                .getAllByRole('heading', { level: 3 })
                .map((heading) => heading.textContent),
        ).toEqual([
            'Dr. Anwar Hossain',
            'Dr. Shirin Akter',
            'Dr. Kamal Hasan',
            'Support 4F2A',
            'Karim Uddin',
        ]);
    });

    it('marks an emergency opening and says whether it was reviewed', () => {
        renderKit(<AccessLog {...props} />);

        const reviewed = row('Dr. Shirin Akter');

        expect(within(reviewed).getByText('Emergency access')).toBeVisible();
        expect(
            within(reviewed).getByText('Reviewed on 05/12/2026'),
        ).toBeVisible();
        expect(within(reviewed).getByText('Duty doctor')).toBeVisible();

        const waiting = row('Dr. Kamal Hasan');

        expect(within(waiting).getByText('Emergency access')).toBeVisible();
        expect(within(waiting).getByText('Not reviewed yet')).toBeVisible();
    });

    it('calls a role it has no word for "Staff"', () => {
        renderKit(<AccessLog {...props} />);

        const staff = row('Support 4F2A');

        expect(within(staff).getByText('Staff')).toBeVisible();
        expect(within(staff).queryByText('OPS2')).toBeNull();
        expect(
            within(staff).getByText('Staff, as part of their work'),
        ).toBeVisible();
    });

    it('has a word for every basis in both languages', () => {
        for (const locale of ['en', 'bn'] as const) {
            const words = messagesFor(locale);

            for (const basis of [
                'acting_for',
                'consult',
                'share',
                'emergency',
                'partner_order',
                'staff_permission',
            ]) {
                expect(
                    words[`accounts.access_log.basis.${basis}`],
                    basis,
                ).toBeTruthy();
            }
        }
    });

    it('filters by person through the server, with the ListQuery name', async () => {
        const user = userEvent.setup();
        renderKit(<AccessLog {...props} />);

        const select = screen.getByRole('combobox', { name: 'Whose record' });

        expect(select).toHaveValue('');
        expect(
            within(select)
                .getAllByRole('option')
                .map((option) => option.textContent),
        ).toEqual(['Everyone', 'Rahima Begum', 'Nusrat Jahan']);

        await user.selectOptions(select, 'p2');

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]?.[0]).toBe('/app/account/access-log');
        expect(get.mock.calls[0]?.[1]).toEqual({ filter: { person: 'p2' } });
        expect(get.mock.calls[0]?.[2]).toMatchObject({ only: ['entries'] });
    });

    it('shows the person the server filtered by, and "Everyone" clears the filter', async () => {
        const user = userEvent.setup();
        signedIn({}, '/app/account/access-log?filter[person]=p2&page=2');
        renderKit(
            <AccessLog
                {...props}
                filters={{ person: 'p2' }}
                entries={page([entries[1]], 2, 2)}
            />,
        );

        const select = screen.getByRole('combobox', { name: 'Whose record' });

        expect(select).toHaveValue('p2');

        await user.selectOptions(select, '');

        expect(get.mock.calls[0]?.[1]).toEqual({});
    });

    it('has no person filter and no "Record of" line when the viewer manages only themself', () => {
        renderKit(<AccessLog {...empty} entries={page([entries[0]])} />);

        expect(screen.queryByRole('combobox')).toBeNull();
        expect(screen.queryByText('Record of Rahima Begum')).toBeNull();
    });

    it('pages through the server', async () => {
        const user = userEvent.setup();
        renderKit(<AccessLog {...props} entries={page(entries, 1, 3)} />);

        await user.click(screen.getByRole('button', { name: 'Next page' }));

        expect(get.mock.calls[0]?.[0]).toBe('/app/account/access-log');
        expect(get.mock.calls[0]?.[1]).toEqual({ page: 2 });
    });

    it('says so when nobody else opened the record', () => {
        renderKit(<AccessLog {...empty} />);

        expect(
            screen.getByText('Nobody else has opened this record.'),
        ).toBeVisible();
        expect(
            screen.queryByRole('list', { name: 'Who opened my record' }),
        ).toBeNull();
    });

    it('speaks Bangla, with the time in the digits the person chose', () => {
        renderKit(<AccessLog {...props} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'কে আমার রেকর্ড খুলেছেন',
        );
        expect(
            within(row('Dr. Anwar Hossain')).getByText('০৪/১২/২০২৬ ৮:০৫ pm'),
        ).toBeVisible();
    });
});

describe('access log page, its tab', () => {
    it('has the page title and marks the access log tab as the current page', () => {
        renderKit(<AccessLog {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Who opened my record',
        );
        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Who opened my record');
    });
});
