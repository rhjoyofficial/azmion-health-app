// A request about a signed paper goes to the doctor who signed it (plan-WP-19 decision 27): operations type the number on the paper.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DataRequestPageProps } from '@/types/admin-pages';
import DataRequest from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const URL = '/admin/data-requests/r1';
const word = (key: string) => w('en', `accounts.admin.request.signer.${key}`);

const page: DataRequestPageProps = {
    request: {
        requestId: 'r1',
        type: 'correction',
        status: 'received',
        origin: 'request',
        requester: { name: 'Amina Begum', phoneMasked: '*******678' },
        person: { personId: 'p1', name: 'Rafi Ahmed' },
        details: 'The paper says left knee, it was the right one.',
        outcome: null,
        assignedToName: null,
        createdAt: '2026-12-01T09:00:00+06:00',
        dueAt: '2026-12-31T09:00:00+06:00',
        overdue: false,
        closedAt: null,
        export: null,
    },
    correction: null,
    nextStatuses: ['in_progress'],
    actions: {
        update: URL,
        assignToMe: URL,
        retryExport: null,
        giveToSigner: URL,
        history: `${URL}/history`,
        back: '/admin/data-requests',
    },
};
const give = () =>
    userEvent.click(screen.getByRole('button', { name: word('give') }));

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(URL, { permissions: ['accounts.data_rights.process'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the request, %s',
    (_name, { locale, theme }) => {
        it('is axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<DataRequest {...page} />, {
                locale,
            });
            await expectNoAxeViolations(container);
        });
    },
);

it('asks for the number, sends it, and says at the field when no paper has it', async () => {
    renderKit(<DataRequest {...page} />, { locale: 'en' });
    await give();
    expect(visit).not.toHaveBeenCalled();
    expect(screen.getByText(word('missing'))).toBeInTheDocument();

    const field = screen.getByRole('textbox', {
        name: new RegExp(word('number')),
    });
    await userEvent.type(field, ' BK-2027-000123 ');
    await give();
    expect(visit).toHaveBeenCalledExactlyOnceWith(
        URL,
        expect.objectContaining({
            method: 'patch',
            data: { doctor_of: 'BK-2027-000123' },
        }),
    );
    act(() =>
        visit.mock.lastCall?.[1]?.onError?.({
            doctor_of: 'This patient has no such paper.',
        }),
    );
    expect(screen.getAllByText('This patient has no such paper.')).toHaveLength(
        1,
    );
});

it('is not offered when the server gives no address for it', () => {
    renderKit(
        <DataRequest
            {...page}
            actions={{ ...page.actions, giveToSigner: null }}
        />,
        { locale: 'en' },
    );
    expect(screen.queryByRole('button', { name: word('give') })).toBeNull();
});
