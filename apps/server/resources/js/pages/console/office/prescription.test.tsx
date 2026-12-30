// A supervisor reads a signed prescription on the console (plan-WP-17 decision 20): a supervisor is a doctor and has no way into the admin
// area. What the page does stands in pages/admin/prescriptions/show.test.tsx: both show the same paper of kit/rx/office-paper.tsx.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { RxOfficePageProps } from '@/types/prescriptions-pages';
import OfficePrescription from './prescription';

const props: RxOfficePageProps = {
    number: 'RX-2027-000001',
    reasonMinChars: 5,
    actions: {
        read: '/console/office/prescriptions/p1/read',
        privateWarnings: null,
        cancel: null,
    },
};
const fetched = vi.fn(
    async (_url: string, _options?: RequestInit) =>
        new Response(JSON.stringify({ versions: [] }), {
            headers: { 'Content-Type': 'application/json' },
        }),
);

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('fetch', fetched);
    setPageProps({ auth: { user: { name: 'Dr. Shift Boss' } } });
});

it.each(['en', 'bn'] as const)(
    'asks for the reason first and offers no cancel, %s',
    async (locale) => {
        const { container } = renderKit(<OfficePrescription {...props} />, {
            locale,
        });

        expect(
            screen.getByRole('heading', {
                name: w(locale, 'rx_office.title', { number: props.number }),
            }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', {
                name: w(locale, 'rx_office.cancel.button'),
            }),
        ).toBeNull();
        expect(container).not.toHaveTextContent('rx_office.');
        expect(fetched).not.toHaveBeenCalled();
        await expectNoAxeViolations(container);

        await userEvent.type(screen.getByRole('textbox'), 'She complains');
        await userEvent.click(
            screen.getByRole('button', {
                name: w(locale, 'rx_office.read.send'),
            }),
        );
        expect(fetched.mock.calls[0]?.[0]).toContain(props.actions.read);
        expect(fetched.mock.calls[0]?.[1]?.method).toBe('POST');
    },
);
