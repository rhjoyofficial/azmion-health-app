// Step-up (plan-WP-07 decision 25, R6): an action the server answers with `step_up_required`
// opens the dialog; the PIN (or the authenticator code for a TOTP user) goes to the step-up URL,
// and on success the ORIGINAL action is sent again with the same data. No URL carries the intent.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecondStepMethod } from '@/types/auth-pages';
import { sendAction, useStepUp } from './step-up-dialog';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
    onNetworkError?: (error: Error) => unknown;
    onHttpException?: (response: { status: number }) => unknown;
};

function pageWith(problem: { code: string; minutes?: number } | null): Page {
    return { props: { errors: {}, problem } } as unknown as Page;
}

/** Calls a callback of the router.post call number `index`. */
function answer(index: number, run: (callbacks: Callbacks) => void) {
    const callbacks = (post.mock.calls[index]?.[2] ?? {}) as Callbacks;
    act(() => run(callbacks));
}

const onDone = vi.fn();

function Harness({ method = 'pin' }: { method?: SecondStepMethod }) {
    const stepUp = useStepUp({
        stepUpUrl: '/console/step-up',
        method,
        stepUpMinutes: 10,
    });

    return (
        <main>
            <button
                type="button"
                onClick={() =>
                    stepUp.run(
                        {
                            method: 'post',
                            url: '/console/settings/two-step/disable',
                            data: { pin: '482913' },
                        },
                        { onSuccess: onDone },
                    )
                }
            >
                Turn off
            </button>
            {stepUp.dialog}
        </main>
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe('useStepUp', () => {
    it('a normal answer runs the caller success and opens no dialog', async () => {
        const user = userEvent.setup();
        renderKit(<Harness />);

        await user.click(screen.getByRole('button', { name: 'Turn off' }));
        answer(0, (callbacks) => callbacks.onSuccess?.(pageWith(null)));

        expect(onDone).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it.each(['en', 'bn'] as const)(
        'step_up_required opens the dialog, then re-sends the original action (%s)',
        async (locale) => {
            const user = userEvent.setup();
            renderKit(<Harness />, { locale });

            await user.click(screen.getByRole('button', { name: 'Turn off' }));
            answer(0, (callbacks) =>
                callbacks.onSuccess?.(pageWith({ code: 'step_up_required' })),
            );

            const dialog = await screen.findByRole('alertdialog');
            expect(onDone).not.toHaveBeenCalled();
            await expectNoAxeViolations(document.body);
            expect(dialog).toHaveTextContent(
                locale === 'en'
                    ? 'You will not be asked again for 10 minutes.'
                    : '10 মিনিটের মধ্যে আবার চাওয়া হবে না।',
            );

            const field = dialog.querySelector('input');
            expect(field).toHaveAttribute('type', 'password');
            await user.type(field as HTMLInputElement, '482913');

            // The PIN goes to the step-up URL from the props.
            expect(post.mock.calls[1]?.[0]).toBe('/console/step-up');
            expect(post.mock.calls[1]?.[1]).toEqual({ pin: '482913' });
            answer(1, (callbacks) => callbacks.onSuccess?.(pageWith(null)));

            // ...and the original action is sent again, same URL, same data.
            expect(post.mock.calls[2]?.[0]).toBe(
                '/console/settings/two-step/disable',
            );
            expect(post.mock.calls[2]?.[1]).toEqual({ pin: '482913' });
            answer(2, (callbacks) => callbacks.onSuccess?.(pageWith(null)));
            expect(onDone).toHaveBeenCalledTimes(1);
            expect(screen.queryByRole('alertdialog')).toBeNull();
        },
    );

    it('asks first for a call that is no visit: it goes on after the PIN, never after a No', async () => {
        const again = vi.fn();

        function Caller() {
            const { confirmFirst, dialog } = useStepUp({
                stepUpUrl: '/admin/step-up',
                method: 'pin',
                stepUpMinutes: 10,
            });

            return (
                <main>
                    <button type="button" onClick={() => confirmFirst(again)}>
                        Show it
                    </button>
                    {dialog}
                </main>
            );
        }

        const user = userEvent.setup();
        renderKit(<Caller />);
        const button = screen.getByRole('button', { name: 'Show it' });
        await user.click(button);
        await user.click(await screen.findByRole('button', { name: 'Cancel' }));
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(again).not.toHaveBeenCalled();

        await user.click(button);
        const dialog = await screen.findByRole('alertdialog');
        await user.type(
            dialog.querySelector('input') as HTMLInputElement,
            '482913',
        );
        answer(0, (callbacks) => callbacks.onSuccess?.(pageWith(null)));
        expect(again).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('a wrong PIN keeps the dialog open with the server words', async () => {
        const user = userEvent.setup();
        renderKit(<Harness />);

        await user.click(screen.getByRole('button', { name: 'Turn off' }));
        answer(0, (callbacks) =>
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' })),
        );
        const dialog = await screen.findByRole('alertdialog');
        await user.type(
            dialog.querySelector('input') as HTMLInputElement,
            '111111',
        );
        answer(1, (callbacks) =>
            callbacks.onError?.({ pin: 'This PIN is wrong.' }),
        );

        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'This PIN is wrong.',
        );
        expect(post).toHaveBeenCalledTimes(2);
    });

    it.each(['no connection', 'a fault of the server'])(
        'a PIN without an answer keeps the dialog open and says so: %s',
        async (how) => {
            const user = userEvent.setup();
            renderKit(<Harness />);

            await user.click(screen.getByRole('button', { name: 'Turn off' }));
            answer(0, (callbacks) =>
                callbacks.onSuccess?.(pageWith({ code: 'step_up_required' })),
            );
            const dialog = await screen.findByRole('alertdialog');
            await user.type(
                dialog.querySelector('input') as HTMLInputElement,
                '482913',
            );
            let handled: unknown;
            answer(1, (callbacks) => {
                handled =
                    how === 'no connection'
                        ? callbacks.onNetworkError?.(new Error('offline'))
                        : callbacks.onHttpException?.({ status: 500 });
            });

            expect(handled).toBe(false);
            expect(dialog).toHaveTextContent(
                'Something went wrong. Please try again.',
            );
            expect(dialog.querySelector('input')).toHaveValue('');

            // A used-up limit goes on to the toast of the app.
            answer(1, (callbacks) => {
                handled = callbacks.onHttpException?.({ status: 429 });
            });
            expect(handled).not.toBe(false);
        },
    );

    it('a short PIN is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<Harness />);

        await user.click(screen.getByRole('button', { name: 'Turn off' }));
        answer(0, (callbacks) =>
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' })),
        );
        const dialog = await screen.findByRole('alertdialog');
        await user.type(
            dialog.querySelector('input') as HTMLInputElement,
            '12',
        );
        await user.click(screen.getByRole('button', { name: 'Confirm' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(dialog).toHaveTextContent('The PIN is exactly 6 digits.');
    });

    it('R6: a TOTP user is asked the authenticator code, never the PIN', async () => {
        const user = userEvent.setup();
        renderKit(<Harness method="totp" />);

        await user.click(screen.getByRole('button', { name: 'Turn off' }));
        answer(0, (callbacks) =>
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' })),
        );
        const dialog = await screen.findByRole('alertdialog');

        expect(dialog.querySelector('input[type="password"]')).toBeNull();
        expect(
            screen.getByRole('textbox', { name: /Authenticator app code/ }),
        ).toBeInTheDocument();
        await user.type(
            screen.getByRole('textbox', { name: /Authenticator app code/ }),
            '654321',
        );
        expect(post.mock.calls[1]?.[1]).toEqual({ code: '654321' });
    });

    it('Cancel closes the dialog and forgets the action', async () => {
        const user = userEvent.setup();
        renderKit(<Harness />);

        await user.click(screen.getByRole('button', { name: 'Turn off' }));
        answer(0, (callbacks) =>
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' })),
        );
        await screen.findByRole('alertdialog');
        await user.click(screen.getByRole('button', { name: 'Cancel' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).toHaveBeenCalledTimes(1);
    });
});

describe('sendAction', () => {
    it('POST goes through router.post, PUT and DELETE through router.visit with the method', () => {
        sendAction({ method: 'post', url: '/a', data: { x: 1 } });
        sendAction({ method: 'delete', url: '/devices/1' });
        sendAction({ method: 'put', url: '/pin', data: { pin: '482913' } });

        expect(post).toHaveBeenCalledWith(
            '/a',
            { x: 1 },
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(visit).toHaveBeenCalledWith(
            '/devices/1',
            expect.objectContaining({ method: 'delete' }),
        );
        expect(visit).toHaveBeenCalledWith(
            '/pin',
            expect.objectContaining({ method: 'put', data: { pin: '482913' } }),
        );
    });

    it('does not tell a page that was open too long as a refusal, and no other error as one', () => {
        const onError = vi.fn();
        const onSuccess = vi.fn();
        sendAction({ method: 'post', url: '/a' }, { onError, onSuccess });
        const sent = post.mock.lastCall![2]!;

        sent.onError?.({ expired: '' });
        expect(onError).not.toHaveBeenCalled();
        expect(onSuccess).not.toHaveBeenCalled();

        sent.onError?.({ form: 'No.' });
        expect(onError).toHaveBeenCalledWith({ form: 'No.' });
    });
});
