// AD-23 one data rights request (plan-WP-08 decisions 32, 33, 35): the request with the masked
// phone of who asked, assign to me, the next status with a note and an outcome, the profile fields
// of a correction sent with the row version, a failed export made again, and the deletion run: it
// says what happens and to whom, needs the last 3 digits of the masked phone, and shows a refusal
// as the message with one line per blocking data type. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DataRequestPageProps } from '@/types/admin-pages';
import DataRequest from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const URL = '/admin/data-requests/r1';

const deletion: DataRequestPageProps = {
    request: {
        requestId: 'r1',
        type: 'deletion',
        status: 'in_progress',
        origin: 'request',
        requester: { name: 'Amina Begum', phoneMasked: '*******678' },
        person: { personId: 'p1', name: 'Rafi Ahmed' },
        details: null,
        outcome: null,
        assignedToName: null,
        createdAt: '2026-12-01T09:00:00+06:00',
        dueAt: '2026-12-31T09:00:00+06:00',
        overdue: false,
        closedAt: null,
        export: null,
    },
    correction: null,
    nextStatuses: ['waiting_patient', 'done', 'refused'],
    actions: {
        update: URL,
        assignToMe: URL,
        runDeletion: `${URL}/run-deletion`,
        retryExport: null,
        history: `${URL}/history`,
        back: '/admin/data-requests',
    },
};

const correction: DataRequestPageProps = {
    ...deletion,
    request: {
        ...deletion.request,
        type: 'correction',
        details: 'My blood group is O+, not A+',
    },
    correction: {
        version: 'v-7',
        name: 'Rafi Ahmed',
        birthDate: '2015-03-09',
        sex: 'male',
        preferredLanguage: 'bn',
        bloodGroup: 'A+',
    },
    actions: { ...deletion.actions, runDeletion: null },
};

function onPage(errors: Record<string, unknown> = {}) {
    setAdminPage(URL, {
        permissions: ['accounts.data_rights.process'],
        extra: { errors },
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    onPage();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'data rights request, %s',
    (_name, look) => {
        it('a deletion request: the title, the facts and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<DataRequest {...deletion} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Deletion request' : 'মুছে ফেলার অনুরোধ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('heading', { level: 2, name: 'Rafi Ahmed' }),
            ).toBeInTheDocument();
            expect(
                screen.getByText('Amina Begum (*******678)'),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('button', {
                    name: en ? 'Run the deletion' : 'মুছে ফেলা চালান',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('a correction request has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<DataRequest {...correction} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name:
                        look.locale === 'en'
                            ? 'Correction request'
                            : 'সংশোধনের অনুরোধ',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('data rights request', () => {
    it('shows the request, the due day and the links', () => {
        renderKit(<DataRequest {...deletion} />);

        expect(screen.getByText('In progress')).toBeInTheDocument();
        expect(screen.getByText('Asked by the patient')).toBeInTheDocument();
        expect(screen.getByText('31/12/2026')).toBeInTheDocument();
        expect(screen.getByText('Nobody')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'History' })).toHaveAttribute(
            'href',
            `${URL}/history`,
        );
        expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
            'href',
            '/admin/data-requests',
        );
    });

    it('shows what the patient wrote with a care note', () => {
        renderKit(<DataRequest {...correction} />);

        expect(
            screen.getByText('My blood group is O+, not A+'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'This may hold health details. Do not copy it anywhere else.',
            ),
        ).toBeInTheDocument();
    });

    it('assigns the request to me, never to another person', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...deletion} />);

        await user.click(screen.getByRole('button', { name: 'Assign to me' }));

        expect(visit).toHaveBeenCalledWith(
            URL,
            expect.objectContaining({
                method: 'patch',
                data: { assign: 'me' },
            }),
        );
    });

    it('no "assign to me" when it is mine already', () => {
        renderKit(
            <DataRequest
                {...deletion}
                actions={{ ...deletion.actions, assignToMe: null }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Assign to me' }),
        ).toBeNull();
    });

    it('a refusal needs an outcome for the patient', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...deletion} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Next step/ }),
            'refused',
        );
        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).not.toHaveBeenCalled();
        expect(
            screen.getByText('Write the outcome for the patient.'),
        ).toBeInTheDocument();

        await user.type(
            screen.getByRole('textbox', { name: /^Outcome for the patient/ }),
            'The account has an unpaid bill',
        );
        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).toHaveBeenCalledWith(
            URL,
            expect.objectContaining({
                method: 'patch',
                data: {
                    status: 'refused',
                    note: '',
                    outcome: 'The account has an unpaid bill',
                },
            }),
        );
    });

    it('offers only the next statuses the server names', () => {
        renderKit(<DataRequest {...deletion} />);
        const select = screen.getByRole('combobox', { name: /^Next step/ });

        expect(
            within(select).getByRole('option', {
                name: 'Ask the patient and wait',
            }),
        ).toBeInTheDocument();
        expect(
            within(select).getByRole('option', { name: 'Close as done' }),
        ).toBeInTheDocument();
        expect(
            within(select).getByRole('option', { name: 'Refuse' }),
        ).toBeInTheDocument();
        expect(
            within(select).queryByRole('option', { name: 'Start the work' }),
        ).toBeNull();
    });

    it('nothing is saved without a next step', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...deletion} />);

        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByText('Choose the next step.')).toBeInTheDocument();
    });

    it('asks the patient with the words the patient reads and a note, without correction fields', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correction} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Next step/ }),
            'waiting_patient',
        );
        await user.type(
            screen.getByRole('textbox', { name: /^Note/ }),
            'Asked for a lab report',
        );
        // The server refuses this step without an outcome: it is what the patient reads.
        await user.type(
            screen.getByRole('textbox', { name: /^Outcome for the patient/ }),
            'Which blood group is right? Please send the paper.',
        );
        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).toHaveBeenCalledWith(
            URL,
            expect.objectContaining({
                method: 'patch',
                data: {
                    status: 'waiting_patient',
                    note: 'Asked for a lab report',
                    outcome:
                        'Which blood group is right? Please send the paper.',
                },
            }),
        );
    });

    it('a changed correction field goes with the row version', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correction} />);

        expect(screen.getByRole('textbox', { name: /^Name/ })).toHaveValue(
            'Rafi Ahmed',
        );
        expect(
            screen.getByRole('combobox', { name: /^Blood group/ }),
        ).toHaveValue('A+');

        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Blood group/ }),
            'O+',
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Next step/ }),
            'done',
        );
        await user.type(
            screen.getByRole('textbox', { name: /^Outcome for the patient/ }),
            'Blood group corrected',
        );
        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).toHaveBeenCalledWith(
            URL,
            expect.objectContaining({
                method: 'patch',
                data: {
                    status: 'done',
                    note: '',
                    outcome: 'Blood group corrected',
                    name: 'Rafi Ahmed',
                    birth_date: '2015-03-09',
                    sex: 'male',
                    preferred_language: 'bn',
                    blood_group: 'O+',
                    version: 'v-7',
                },
            }),
        );
    });

    it('a failed export can be made again', async () => {
        const user = userEvent.setup();
        renderKit(
            <DataRequest
                {...deletion}
                request={{
                    ...deletion.request,
                    type: 'export',
                    export: { status: 'failed', expiresAt: null },
                }}
                actions={{
                    ...deletion.actions,
                    runDeletion: null,
                    retryExport: URL,
                }}
            />,
        );

        expect(screen.getByText('File could not be made')).toBeInTheDocument();

        await user.click(
            screen.getByRole('button', { name: 'Make the file again' }),
        );

        expect(visit).toHaveBeenCalledWith(
            URL,
            expect.objectContaining({
                method: 'patch',
                data: { retry_export: true },
            }),
        );
    });

    it('the deletion says what happens and to whom before its button works', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...deletion} />);

        expect(
            screen.getByRole('heading', {
                name: 'Delete the account and data of Rafi Ahmed',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'This removes or anonymises the profile and the health data of Rafi Ahmed and closes the account. It cannot be undone.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Payment and consent records the law needs are kept under an anonymous id, never with a name or a phone.',
            ),
        ).toBeInTheDocument();

        const run = screen.getByRole('button', { name: 'Run the deletion' });
        expect(run).toBeDisabled();

        await user.type(
            screen.getByRole('textbox', {
                name: /^Last 3 digits of the phone \*{7}678/,
            }),
            '67',
        );
        expect(run).toBeDisabled();
        expect(post).not.toHaveBeenCalled();
    });

    it('wrong last digits are not sent', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...deletion} />);

        await user.type(
            screen.getByRole('textbox', { name: /^Last 3 digits/ }),
            '123',
        );
        await user.click(
            screen.getByRole('button', { name: 'Run the deletion' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('These are not the last 3 digits of *******678.'),
        ).toBeInTheDocument();
    });

    it('runs the deletion with the typed last 3 digits, in a POST body', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...deletion} />);

        await user.type(
            screen.getByRole('textbox', { name: /^Last 3 digits/ }),
            '678',
        );
        await user.click(
            screen.getByRole('button', { name: 'Run the deletion' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${URL}/run-deletion`,
            { last3: '678' },
            expect.any(Object),
        );
    });

    it('a refused deletion shows the message, then one line per blocking data type', () => {
        onPage({
            runDeletion:
                'This account cannot be deleted yet. Some of its data still has to be kept.\nWallet balance\nA booking that is still open',
        });
        renderKit(<DataRequest {...deletion} />);
        const alert = screen.getByRole('alert');

        expect(
            within(alert).getByText(
                'This account cannot be deleted yet. Some of its data still has to be kept.',
            ),
        ).toBeInTheDocument();
        expect(
            within(alert)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['Wallet balance', 'A booking that is still open']);
    });

    it('a refusal that comes as a list of lines reads the same', () => {
        onPage({
            runDeletion: ['A legal hold is on this person.', 'Legal hold'],
        });
        renderKit(<DataRequest {...deletion} />);
        const alert = screen.getByRole('alert');

        expect(
            within(alert).getByText('A legal hold is on this person.'),
        ).toBeInTheDocument();
        expect(
            within(alert)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['Legal hold']);
    });

    it('a closed request offers no work and no deletion', () => {
        renderKit(
            <DataRequest
                {...deletion}
                request={{
                    ...deletion.request,
                    status: 'cancelled',
                    closedAt: '2026-12-05T10:00:00+06:00',
                    outcome: null,
                }}
                nextStatuses={[]}
                actions={{
                    update: null,
                    assignToMe: null,
                    runDeletion: null,
                    retryExport: null,
                    history: `${URL}/history`,
                    back: '/admin/data-requests',
                }}
            />,
        );

        expect(screen.getByText('Cancelled')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Save change' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Run the deletion' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Assign to me' }),
        ).toBeNull();
    });

    it('a request that is done shows its outcome', () => {
        renderKit(
            <DataRequest
                {...correction}
                request={{
                    ...correction.request,
                    status: 'done',
                    closedAt: '2026-12-05T10:00:00+06:00',
                    outcome: 'Blood group corrected',
                }}
                correction={null}
                nextStatuses={[]}
                actions={{
                    ...correction.actions,
                    update: null,
                    assignToMe: null,
                }}
            />,
        );

        expect(screen.getByText('Blood group corrected')).toBeInTheDocument();
        expect(screen.getByText('05/12/2026 10:00 am')).toBeInTheDocument();
    });
});
