// AD-23 one data rights request, the correction form against a lost update (security check of
// 22 Dec): the values in the form and the row version they are sent with are ONE snapshot. A visit
// that keeps the page state and brings a newer profile (assign to me, a status change, a retry, a
// step-up repeat) must never leave old values beside the new version: the server would see a
// current version, raise no stale save and overwrite what someone else saved in between.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { DataRequestPageProps } from '@/types/admin-pages';
import DataRequest from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const URL = '/admin/data-requests/r1';

const first: DataRequestPageProps = {
    request: {
        requestId: 'r1',
        type: 'correction',
        status: 'in_progress',
        origin: 'request',
        requester: { name: 'Amina Begum', phoneMasked: '*******678' },
        person: { personId: 'p1', name: 'Rafi Ahmed' },
        details: 'My blood group is O+, not A+',
        outcome: null,
        assignedToName: null,
        createdAt: '2026-12-01T09:00:00+06:00',
        dueAt: '2026-12-31T09:00:00+06:00',
        overdue: false,
        closedAt: null,
        export: null,
    },
    correction: {
        version: 'v-7',
        name: 'Rafi Ahmed',
        birthDate: '2015-03-09',
        sex: 'male',
        preferredLanguage: 'bn',
        bloodGroup: 'A+',
    },
    nextStatuses: ['waiting_patient', 'done', 'refused'],
    actions: {
        update: URL,
        assignToMe: URL,
        runDeletion: null,
        retryExport: null,
        history: `${URL}/history`,
        back: '/admin/data-requests',
    },
};

/** The same page after someone else saved the profile: a newer version and another name. */
const second: DataRequestPageProps = {
    ...first,
    request: { ...first.request, assignedToName: 'Rafiq Hasan' },
    correction: {
        version: 'v-8',
        name: 'Rafi Ahmed Khan',
        birthDate: '2015-03-09',
        sex: 'male',
        preferredLanguage: 'bn',
        bloodGroup: 'A+',
    },
    actions: { ...first.actions, assignToMe: null },
};

/** What the patient reads; the server refuses to wait for the patient without it. */
const ASK = 'Which blood group is right? Please send the paper.';

type Sent = { method?: string; data?: Record<string, unknown> };

function lastSent(): Record<string, unknown> {
    const options = visit.mock.calls[visit.mock.calls.length - 1][1] as Sent;

    return options.data ?? {};
}

async function saveWith(
    user: ReturnType<typeof userEvent.setup>,
    status: string,
) {
    await user.selectOptions(
        screen.getByRole('combobox', { name: /^Next step/ }),
        status,
    );

    if (status === 'waiting_patient') {
        await user.type(
            screen.getByRole('textbox', { name: /^Outcome for the patient/ }),
            ASK,
        );
    }

    await user.click(screen.getByRole('button', { name: 'Save change' }));
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(URL, { permissions: ['accounts.data_rights.process'] });
});

describe('data rights request, a newer profile under a kept form', () => {
    it('an untouched form never sends the new version with the old values', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<DataRequest {...first} />);

        // The state-keeping visit: the page comes back with a newer profile.
        rerender(<DataRequest {...second} />);
        await saveWith(user, 'waiting_patient');

        const data = lastSent();

        // Never the pair "new version, old name".
        expect(data.version === 'v-8' && data.name === 'Rafi Ahmed').toBe(
            false,
        );
        // Nothing was typed, so nothing of the profile is sent at all.
        expect(data).toEqual({
            status: 'waiting_patient',
            note: '',
            outcome: ASK,
        });
    });

    it('an untouched form shows the fresh values', () => {
        const { rerender } = renderKit(<DataRequest {...first} />);

        rerender(<DataRequest {...second} />);

        expect(screen.getByRole('textbox', { name: /^Name/ })).toHaveValue(
            'Rafi Ahmed Khan',
        );
    });

    it('typed values keep the version they were typed on, and the page says the profile changed', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<DataRequest {...first} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Blood group/ }),
            'O+',
        );
        rerender(<DataRequest {...second} />);

        // What the person typed is still there, and so is the name it was typed beside.
        expect(
            screen.getByRole('combobox', { name: /^Blood group/ }),
        ).toHaveValue('O+');
        expect(screen.getByRole('textbox', { name: /^Name/ })).toHaveValue(
            'Rafi Ahmed',
        );
        expect(
            screen.getByText(
                'This profile was changed by someone else after you opened the form.',
            ),
        ).toBeInTheDocument();

        // Old values are never sent again: the save waits until the fresh profile is loaded.
        expect(
            screen.getByRole('button', { name: 'Save change' }),
        ).toBeDisabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Blood group/ }),
            'O+',
        );
        await user.type(
            screen.getByRole('textbox', { name: /^Outcome for the patient/ }),
            'Blood group corrected',
        );
        await saveWith(user, 'done');

        const data = lastSent();

        expect(data.version).toBe('v-8');
        expect(data.name).toBe('Rafi Ahmed Khan');
        expect(data.blood_group).toBe('O+');
    });

    it('after its own save went through, the form goes on from the fresh profile', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<DataRequest {...first} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Blood group/ }),
            'O+',
        );
        await saveWith(user, 'waiting_patient');
        expect(lastSent().version).toBe('v-7');

        // The server took it: the page comes back with the saved values under a new version.
        const saved: DataRequestPageProps = {
            ...first,
            correction: {
                ...first.correction!,
                version: 'v-8',
                bloodGroup: 'O+',
            },
        };
        const options = visit.mock.calls[0][1] as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };
        rerender(<DataRequest {...saved} />);
        act(() => {
            options.onSuccess({ props: saved });
            options.onFinish();
        });

        expect(
            screen.queryByText(
                'This profile was changed by someone else after you opened the form.',
            ),
        ).toBeNull();

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Sex/ }),
            'female',
        );
        await saveWith(user, 'waiting_patient');

        const data = lastSent();
        expect(data.version).toBe('v-8');
        expect(data.sex).toBe('female');
        expect(data.blood_group).toBe('O+');
    });

    it('a form with nothing typed sends no profile field after a plain visit', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<DataRequest {...first} />);

        // The same profile comes back (assign to me changes the request only).
        rerender(
            <DataRequest
                {...first}
                request={{ ...first.request, assignedToName: 'Rafiq Hasan' }}
            />,
        );
        await saveWith(user, 'waiting_patient');

        expect(lastSent()).toEqual({
            status: 'waiting_patient',
            note: '',
            outcome: ASK,
        });
    });
});
