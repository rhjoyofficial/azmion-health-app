// One chat (plan-WP-19 decision 24): an answer goes with one key until the server has it, and what is typed is never lost.
import { fireEvent, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { chat } from './samples';
import Chat from './show';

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
        '/console/chats/c1',
    );
});

const keys = () =>
    vi
        .mocked(fetch)
        .mock.calls.map(([, init]) =>
            new Headers(init?.headers).get('Idempotency-Key'),
        );

describe('one chat of a doctor', () => {
    it('shows who writes, their allergies and that a file came', async () => {
        const { container } = renderKit(<Chat chat={chat} />);

        expect(screen.getByText('Penicillin')).toBeInTheDocument();
        expect(screen.getByText('Is my sugar too high?')).toBeInTheDocument();
        expect(screen.getByText(/sent a file/)).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('says that it came from the helper, and how urgent it was', () => {
        renderKit(<Chat chat={{ ...chat, helperLevel: 'danger' }} />);

        expect(
            screen.getByText(/Sent from the AI helper: there was a danger/),
        ).toBeInTheDocument();
    });

    it('sends no empty answer', () => {
        vi.stubGlobal('fetch', vi.fn());
        renderKit(<Chat chat={chat} />);
        fireEvent.click(
            screen.getByRole('button', { name: 'Send the answer' }),
        );

        expect(
            screen.getByText('Please write your answer first.'),
        ).toBeInTheDocument();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('keeps the words after a broken line and sends them with the same key', async () => {
        vi.stubGlobal(
            'fetch',
            vi
                .fn()
                .mockRejectedValueOnce(new TypeError('no line'))
                .mockResolvedValueOnce(
                    new Response('{"ok":true}', {
                        status: 201,
                        headers: { 'Content-Type': 'application/json' },
                    }),
                ),
        );
        renderKit(<Chat chat={chat} />);
        const field = screen.getByRole('textbox');
        fireEvent.change(field, { target: { value: 'All is well.' } });
        fireEvent.click(
            screen.getByRole('button', { name: 'Send the answer' }),
        );
        await screen.findByText(/did not reach us/);
        expect(field).toHaveValue('All is well.');

        fireEvent.click(
            screen.getByRole('button', { name: 'Send the answer' }),
        );
        await waitFor(() => expect(field).toHaveValue(''));
        expect(keys()).toHaveLength(2);
        expect(keys()[0]).toBe(keys()[1]);
    });
});
