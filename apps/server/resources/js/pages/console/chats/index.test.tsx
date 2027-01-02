// The inbox of the chats (plan-WP-19 decision 24): a waiting chat names nobody, one press takes it, and a refusal is said.
import { router } from '@inertiajs/react';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Chats from './index';
import { heldByOther, inbox } from './samples';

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
        '/console/chats',
    );
});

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

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

describe('the inbox of the chats', () => {
    it('says what is late and takes the first one', async () => {
        answer(200, { url: '/console/chats/c1' });
        const { container } = renderKit(
            <Chats inbox={inbox} reasonMinChars={10} />,
        );

        expect(screen.getByText(/^Late, was due/)).toBeInTheDocument();
        await expectNoAxeViolations(container);
        fireEvent.click(screen.getByRole('button', { name: 'Take this chat' }));
        await waitFor(() =>
            expect(visit).toHaveBeenCalledWith('/console/chats/c1'),
        );
    });

    it('says it when another doctor was faster', async () => {
        answer(409, {
            code: 'chat_taken',
            detail: 'Another doctor has this chat already.',
        });
        renderKit(<Chats inbox={inbox} reasonMinChars={10} />);
        fireEvent.click(screen.getByRole('button', { name: 'Take this chat' }));

        expect(
            await screen.findByText('Another doctor has this chat already.'),
        ).toBeInTheDocument();
    });

    it('shows no waiting chat without a shift, and the own ones stay', () => {
        renderKit(
            <Chats
                inbox={{ ...inbox, isOnShift: false, waiting: [] }}
                reasonMinChars={10}
            />,
        );

        expect(
            screen.getByText('You are not on a shift now'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Open the chat of Rahima Begum' }),
        ).toHaveAttribute('href', '/console/chats/c2');
    });

    it('shows whoever only leads the shift what its doctors have, and nothing to take or to answer', async () => {
        const lead = {
            ...inbox,
            mayAnswer: false,
            waiting: [],
            mine: [],
            ofShift: [heldByOther],
        };
        const { container, rerender } = renderKit(
            <Chats inbox={lead} reasonMinChars={10} />,
        );

        expect(
            screen.getByRole('button', {
                name: 'Give it to another doctor: the chat of Kamal Uddin',
            }),
        ).toBeEnabled();
        expect(screen.queryByText('My chats')).not.toBeInTheDocument();
        expect(
            screen.queryByText('Waiting for a doctor'),
        ).not.toBeInTheDocument();
        await expectNoAxeViolations(container);

        rerender(
            <Chats inbox={{ ...lead, ofShift: [] }} reasonMinChars={10} />,
        );
        expect(
            screen.getByText('No doctor of this shift has a chat now.'),
        ).toBeInTheDocument();

        rerender(
            <Chats
                inbox={{ ...lead, isOnShift: false, ofShift: [] }}
                reasonMinChars={10}
            />,
        );
        expect(
            screen.getByText('You are not on a shift now'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'While you lead a shift, you see here which chats its doctors have.',
            ),
        ).toBeInTheDocument();
    });

    it('asks a supervisor for a reason before a chat goes to another doctor', async () => {
        answer(200, { url: '/console/chats' });
        renderKit(
            <Chats
                inbox={{ ...inbox, ofShift: [heldByOther] }}
                reasonMinChars={10}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', {
                name: 'Give it to another doctor: the chat of Kamal Uddin',
            }),
        );
        const dialog = within(await screen.findByRole('alertdialog'));
        const confirm = dialog.getByRole('button', {
            name: 'Give it to another doctor',
        });
        expect(confirm).toBeDisabled();
        fireEvent.change(dialog.getByRole('textbox'), {
            target: { value: 'The doctor lost the line' },
        });
        fireEvent.click(confirm);

        await waitFor(() =>
            expect(fetch).toHaveBeenCalledWith(
                '/console/chats/c3/take-back',
                expect.objectContaining({
                    body: JSON.stringify({
                        reason: 'The doctor lost the line',
                    }),
                }),
            ),
        );
    });
});
