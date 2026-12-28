// AD-23 data rights queue (plan-WP-08 decision 35): the server-paged table with status, type,
// overdue and "assigned to me" filters, overdue rows marked in words, and "open a request for a
// removed dependant" with a reason of 10 to 300 characters in the body of a POST. Both languages,
// Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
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
import type {
    AdminDataRequestRow,
    DataRequestsPageProps,
} from '@/types/admin-pages';
import DataRequests from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const rows: AdminDataRequestRow[] = [
    {
        requestId: 'r1',
        personName: 'Amina Begum',
        type: 'deletion',
        status: 'in_progress',
        origin: 'consent_withdrawal',
        assignedToName: 'Nadia Rahman',
        createdAt: '2026-12-01T09:00:00+06:00',
        dueAt: '2026-12-15T09:00:00+06:00',
        overdue: true,
        url: '/admin/data-requests/r1',
    },
    {
        requestId: 'r2',
        personName: 'Karim Uddin',
        type: 'export',
        status: 'waiting_patient',
        origin: 'request',
        assignedToName: null,
        createdAt: '2026-12-18T09:00:00+06:00',
        dueAt: '2027-01-01T09:00:00+06:00',
        overdue: false,
        url: '/admin/data-requests/r2',
    },
];

const props: DataRequestsPageProps = {
    requests: pageOf(rows),
    filters: { status: null, type: null, overdue: false, mine: false },
    actions: { openForRemoved: '/admin/data-requests' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/data-requests', {
        permissions: ['accounts.data_rights.process'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'data rights queue, %s',
    (_name, look) => {
        it('has the title, the rows and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<DataRequests {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Data rights requests' : 'ডেটা অধিকারের অনুরোধ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', { name: 'Amina Begum' }),
            ).toHaveAttribute('href', '/admin/data-requests/r1');

            const table = screen.getByRole('table');
            expect(
                within(table).getByText(en ? 'Deletion' : 'মুছে ফেলা'),
            ).toBeInTheDocument();
            expect(
                within(table).getByText(en ? 'Overdue' : 'সময় পেরিয়ে গেছে'),
            ).toBeInTheDocument();
            expect(
                within(table).getByText(
                    en ? 'Waiting for the patient' : 'রোগীর উত্তরের অপেক্ষায়',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    en ? 'What deletion keeps' : 'মুছে ফেলার পরও যা থাকে',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('data rights queue', () => {
    it('shows who works on a request, where it came from and the days', () => {
        renderKit(<DataRequests {...props} />);
        const table = screen.getByRole('table');
        const first = within(table).getByRole('row', { name: /Amina Begum/ });
        const second = within(table).getByRole('row', { name: /Karim Uddin/ });

        expect(within(first).getByText('Nadia Rahman')).toBeInTheDocument();
        expect(
            within(first).getByText('Consent withdrawn'),
        ).toBeInTheDocument();
        expect(within(first).getByText('01/12/2026')).toBeInTheDocument();
        expect(within(first).getByText('15/12/2026')).toBeInTheDocument();
        expect(within(second).getByText('Nobody')).toBeInTheDocument();
        expect(within(second).queryByText('Overdue')).toBeNull();
    });

    it('filters by status through the address of the list', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Status' }),
            'waiting_patient',
        );

        expect(get).toHaveBeenCalledWith(
            '/admin/data-requests',
            expect.objectContaining({ filter: { status: 'waiting_patient' } }),
            expect.objectContaining({ only: ['requests'] }),
        );
    });

    it('filters by kind, overdue and "assigned to me"', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Kind' }),
            'correction',
        );
        expect(get).toHaveBeenLastCalledWith(
            '/admin/data-requests',
            expect.objectContaining({ filter: { type: 'correction' } }),
            expect.any(Object),
        );

        await user.click(screen.getByRole('button', { name: 'Overdue' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/data-requests',
            // No answer yet: it goes on from what was asked last.
            expect.objectContaining({
                filter: { type: 'correction', overdue: '1' },
            }),
            expect.any(Object),
        );

        await user.click(
            screen.getByRole('button', { name: 'Assigned to me' }),
        );
        expect(get).toHaveBeenLastCalledWith(
            '/admin/data-requests',
            expect.objectContaining({
                filter: { type: 'correction', overdue: '1', mine: '1' },
            }),
            expect.any(Object),
        );
    });

    it('opens a request for a removed dependant with a reason, in a POST body', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.click(
            screen.getByRole('button', {
                name: 'Open a request for a removed dependant',
            }),
        );
        const sheet = screen.getByRole('dialog', {
            name: 'Open a request for a removed dependant',
        });
        await user.type(
            within(sheet).getByRole('textbox', { name: /^Person ID/ }),
            'p-77',
        );
        await user.selectOptions(
            within(sheet).getByRole('combobox', { name: /^Kind/ }),
            'export',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: /^Reason for opening/ }),
            'The mother asked by phone for the old records',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Open the request' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/data-requests',
            {
                person_id: 'p-77',
                type: 'export',
                reason: 'The mother asked by phone for the old records',
            },
            expect.any(Object),
        );
    });

    it('does not send a request with a short reason, no person or no kind', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.click(
            screen.getByRole('button', {
                name: 'Open a request for a removed dependant',
            }),
        );
        const sheet = screen.getByRole('dialog');
        await user.type(
            within(sheet).getByRole('textbox', { name: /^Reason for opening/ }),
            'too short',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Open the request' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            within(sheet).getByText(
                'Write a reason of at least 10 characters.',
            ),
        ).toBeInTheDocument();
        expect(
            within(sheet).getByText('Type the person ID.'),
        ).toBeInTheDocument();
        expect(
            within(sheet).getByText('Choose the kind of request.'),
        ).toBeInTheDocument();
    });

    it('a reader without the address gets no "open a request" button', () => {
        renderKit(
            <DataRequests {...props} actions={{ openForRemoved: null }} />,
        );

        expect(
            screen.queryByRole('button', {
                name: 'Open a request for a removed dependant',
            }),
        ).toBeNull();
    });

    it('no request yet: the empty state', () => {
        renderKit(<DataRequests {...props} requests={pageOf([])} />);

        expect(screen.getByText('No requests')).toBeInTheDocument();
        expect(
            screen.getByText('Patient data requests show here.'),
        ).toBeInTheDocument();
    });
});
