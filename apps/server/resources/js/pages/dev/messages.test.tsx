// AD-61 message log (plan-WP-07 decision 8, R22): rows in Dhaka time with the masked number, a
// search by exact phone (filter[phone]), the empty state, both languages.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { MessageLogPageProps } from '@/types/auth-pages';
import MessageLog from './messages';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const props: MessageLogPageProps = {
    rows: [
        {
            id: 'm1',
            channel: 'sms',
            toMasked: '*******678',
            purpose: 'otp.sign_in',
            sentAt: '2026-12-15T04:00:00Z',
            body: 'Your Dorodi code is 482913. It works for 5 minutes. Never share it.',
        },
    ],
    phoneFilter: null,
    actions: { search: '/dev/messages' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('message log, %s', (locale) => {
    it.each([
        ['rows', props],
        ['empty', { ...props, rows: [] as MessageLogPageProps['rows'] }],
    ] as const)('%s: no axe violation', async (_name, page) => {
        const { container } = renderKit(<MessageLog {...page} />, { locale });

        expect(screen.getByRole('heading', { level: 1 })).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('message log', () => {
    it('shows the row with the code, the masked number and Dhaka time', () => {
        renderKit(<MessageLog {...props} />);
        const table = screen.getByRole('table', {
            name: 'Latest messages, newest first',
        });
        const row = within(table).getAllByRole('row')[1]!;

        expect(row).toHaveTextContent('15/12/2026 10:00 am');
        expect(row).toHaveTextContent('*******678');
        expect(row).toHaveTextContent('otp.sign_in');
        expect(row).toHaveTextContent('Your Dorodi code is 482913');
    });

    it('searches by the exact phone as filter[phone]', async () => {
        const user = userEvent.setup();
        renderKit(<MessageLog {...props} />);

        await user.type(
            screen.getByRole('searchbox', { name: /Phone number/ }),
            '+8801712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Search' }));

        expect(get).toHaveBeenCalledWith(
            '/dev/messages',
            { filter: { phone: '+8801712345678' } },
            expect.any(Object),
        );
    });

    it('a filter with no match says so and can be cleared', async () => {
        const user = userEvent.setup();
        renderKit(
            <MessageLog {...props} rows={[]} phoneFilter="+8801712345678" />,
        );

        expect(
            screen.getByText('No message went to this number.'),
        ).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Clear' }));
        expect(get).toHaveBeenCalledWith(
            '/dev/messages',
            {},
            expect.any(Object),
        );
    });
});
