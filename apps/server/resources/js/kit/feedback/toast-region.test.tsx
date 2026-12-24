// The toast region as KitRoot has it: loaded, not carried (NFR-03). A page of the website loads it with the first
// thing the server says, and nothing the server says meanwhile is lost or said twice.
import { router } from '@inertiajs/react';
import { act, configure, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';

// The region is read from the disk again in every test.
configure({ asyncUtilTimeout: 20_000 });

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);
const listeners = new Map<string, Set<(event: Event) => void>>();

function send(name: string, detail: object): Event {
    const event = new CustomEvent(name, { detail, cancelable: true });
    act(() => {
        [...(listeners.get(name) ?? [])].forEach((listen) => listen(event));
    });

    return event;
}

const flash = (type: string, message: string) =>
    send('flash', { flash: { toast: { type, message } } });
const refused = (status: number) =>
    send('httpException', {
        response: {
            status,
            headers: { 'Content-Type': 'application/problem+json' },
            data: { title: 'Too many tries. Wait a minute.' },
        },
    });
const region = () => screen.queryByRole('region', { name: /Notifications/ });

/** A fresh copy each time, with its own words: a region that is loaded once stays loaded. */
async function show(atOnce: boolean) {
    vi.resetModules();
    const { renderKit } = await import('@/kit/test/render');
    const { ToastRegion } = await import('./toast-region');
    renderKit(<ToastRegion atOnce={atOnce} />);
}

beforeEach(() => {
    listeners.clear();
    on.mockImplementation(((name: string, listen: (event: Event) => void) => {
        const all = listeners.get(name) ?? new Set();
        listeners.set(name, all.add(listen));

        return () => all.delete(listen);
    }) as never);
});

afterEach(() => {
    vi.doUnmock('./toast');
    on.mockReset();
    on.mockImplementation(() => () => undefined);
});

it('is there from the start in a work area', async () => {
    await show(true);

    await waitFor(() => expect(region()).toBeInTheDocument());
});

it('is not loaded on the website while the server says nothing', async () => {
    const loaded = vi.fn();
    vi.doMock('./toast', async (importOriginal) => {
        loaded();

        return importOriginal();
    });
    await show(false);
    await new Promise((done) => setTimeout(done, 50));

    expect(loaded).not.toHaveBeenCalled();
    expect(region()).toBeNull();
});

it('says everything that came while it loaded, once, and then listens itself', async () => {
    await show(false);

    flash('success', 'Saved.');
    const event = refused(429);
    // Inertia's own dialog with the raw JSON stays closed.
    expect(event.defaultPrevented).toBe(true);

    expect(await screen.findAllByText('Saved.')).toHaveLength(1);
    const limit = await screen.findAllByText('Too many tries. Wait a minute.');
    expect(limit).toHaveLength(1);
    expect(limit[0]!.closest('[data-testid="kit-toast"]')).toHaveAttribute(
        'data-tone',
        'error',
    );

    flash('info', 'One more.');
    expect(await screen.findAllByText('One more.')).toHaveLength(1);
});

it('leaves an answer alone that is not a used-up limit', async () => {
    await show(false);

    expect(refused(500).defaultPrevented).toBe(false);
    expect(region()).toBeNull();
});

it('says the words plainly when the region cannot load', async () => {
    vi.doMock('./toast', () => {
        throw new Error('no connection');
    });
    await show(false);

    refused(429);

    expect(await screen.findByRole('alert')).toHaveTextContent(
        'Too many tries. Wait a minute.',
    );
});
