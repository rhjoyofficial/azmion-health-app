// A supervisor ends a consult for a doctor: only with a reason, once for one press, and with the words of the server when it says no.
import { router } from '@inertiajs/react';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Unfinished from './unfinished';

beforeEach(() => {
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Morium Khatun' },
                permissions: [],
            },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/console/office/unfinished',
    );
});

const rows = [
    {
        doctorName: 'Kamal Uddin',
        endedAt: '2027-01-15T04:00:00Z',
        closeUrl: '/console/office/consults/c1/close-for-doctor',
    },
];
const answer = (status: number, body: unknown) =>
    vi.stubGlobal(
        'fetch',
        vi.fn(() =>
            Promise.resolve(
                new Response(JSON.stringify(body), {
                    status,
                    headers: { 'Content-Type': 'application/json' },
                }),
            ),
        ),
    );
const press = async () => {
    fireEvent.click(
        screen.getByRole('button', {
            name: /^Close for the doctor: Kamal Uddin/,
        }),
    );
    const dialog = within(await screen.findByRole('alertdialog'));
    const confirm = dialog.getByRole('button', {
        name: 'Close for the doctor',
    });
    expect(confirm).toBeDisabled();
    fireEvent.change(dialog.getByRole('textbox'), {
        target: { value: 'The doctor is in hospital' },
    });
    fireEvent.click(confirm);
};

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

describe('what a doctor left open', () => {
    it('closes with a reason and asks for the list again', async () => {
        answer(200, { status: 'closed' });
        const { container } = renderKit(
            <Unfinished rows={rows} reasonMinChars={10} ownStepUp={null} />,
        );
        await expectNoAxeViolations(container);
        await press();

        await screen.findByText(
            'The consult is closed. The patient has been told.',
        );
        await waitFor(() =>
            expect(reload).toHaveBeenCalledWith({ only: ['rows'] }),
        );
    });

    it('says the words of a refusal and keeps the reason', async () => {
        answer(409, { code: 'x', detail: 'The doctor has just signed.' });
        renderKit(
            <Unfinished rows={rows} reasonMinChars={10} ownStepUp={null} />,
        );
        await press();

        expect(
            await screen.findByText('The doctor has just signed.'),
        ).toBeInTheDocument();
        expect(screen.getByRole('textbox')).toHaveValue(
            'The doctor is in hospital',
        );
    });
});
