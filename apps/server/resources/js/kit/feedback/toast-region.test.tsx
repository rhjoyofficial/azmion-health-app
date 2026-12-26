// The toast region as KitRoot has it: loaded, not carried (NFR-03). A page of the website loads it with the first
// thing the server says, and nothing the server says meanwhile is lost or said twice.
import type { ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { act, configure, screen, waitFor } from '@testing-library/react';
import { useLayoutEffect } from 'react';
import { w } from '@/kit/test/lang-words';
import {
    afterEach,
    beforeAll,
    beforeEach,
    expect,
    it,
    vi,
} from 'vite-plus/test';

// The region is read from the disk again in every test.
configure({ asyncUtilTimeout: 20_000 });
vi.setConfig({ testTimeout: 30_000 });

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

/** Says the flash of the first page as Inertia does: after the first render, before the effects of the page. */
function FirstFlash() {
    useLayoutEffect(() => {
        const detail = { flash: { toast: { type: 'error', message: 'No.' } } };
        listeners
            .get('flash')
            ?.forEach((listen) => listen(new CustomEvent('flash', { detail })));
    }, []);

    return null;
}

/** A fresh copy each time, with its own words: a region that is loaded once stays loaded. */
async function show(atOnce: boolean, beside: ReactNode = null) {
    vi.resetModules();
    const { renderKit } = await import('@/kit/test/render');
    const { ToastRegion } = await import('./toast-region');
    renderKit(
        <>
            <ToastRegion atOnce={atOnce} />
            {beside}
        </>,
    );
}

// The first read of the modules from the disk is slow on a busy PC and belongs to no case.
beforeAll(async () => {
    await import('@/kit/test/render');
    await import('./toast-region');
    await import('./toast');
}, 120_000);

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

const UNKNOWN = w('en', 'feedback.failed_answer.unknown');
const REFUSED = w('en', 'feedback.failed_answer.refused');

// Inertia would show its white box, or nothing at all, until the toast is there.
it.each<[string, () => Event, string]>([
    ['a server that failed', () => refused(500), UNKNOWN],
    ['a refusal', () => refused(403), REFUSED],
    [
        'a dead line',
        () => send('networkError', { error: new Error('offline') }),
        UNKNOWN,
    ],
])('says %s that came while it loaded, once', async (_name, fail, words) => {
    await show(false);

    expect(fail().defaultPrevented).toBe(true);
    // The second one takes the place of the first.
    fail();

    const said = await screen.findAllByText(words);
    expect(said).toHaveLength(1);
    await waitFor(() => expect(region()).toBeInTheDocument());
    expect(await screen.findAllByText(words)).toHaveLength(1);
    expect(
        screen.getByText(words).closest('[data-testid="kit-toast"]'),
    ).toHaveAttribute('data-tone', 'error');

    // The next write: it was about the one before.
    send('start', { visit: { method: 'post' } });
    await waitFor(() => expect(screen.queryByText(words)).toBeNull());
});

it('leaves the error page of an address that was opened to Inertia', async () => {
    await show(false);
    const { noteWhoAsked } = await import('@/lib/who-asked');
    noteWhoAsked();
    const visit: {
        method: string;
        id: string;
        onHttpException?: (response: object) => void;
    } = { method: 'get', id: '1' };
    send('start', { visit });
    const response = {
        status: 404,
        headers: { 'x-inertia': 'true' },
        data: {},
    };
    visit.onHttpException?.(response);

    expect(send('httpException', { response }).defaultPrevented).toBe(false);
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

it.each([true, false])(
    'hears the flash of the first page, work area: %s',
    async (atOnce) => {
        await show(atOnce, <FirstFlash />);

        expect(await screen.findAllByText('No.')).toHaveLength(1);
    },
);

it('keeps what a page itself says before the region is there', async () => {
    await show(false);
    const { toast } = await import('./toast');
    act(() => {
        toast.error('Not saved.');
        toast.dismiss(toast.show('Taken back at once.'));
    });

    expect(await screen.findAllByText('Not saved.')).toHaveLength(1);
    expect(screen.queryByText('Taken back at once.')).toBeNull();
});

it('tries again after it could not load, and shows every word meanwhile', async () => {
    let connected = false;
    vi.doMock('./toast', async (importOriginal) => {
        if (!connected) {
            throw new Error('no connection');
        }

        return importOriginal();
    });
    await show(false);

    flash('success', 'Saved.');
    refused(429);
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('Saved.');
    expect(alert).toHaveTextContent('Too many tries. Wait a minute.');

    connected = true;
    await waitFor(() => expect(region()).toBeInTheDocument());
    expect(await screen.findAllByText('Saved.')).toHaveLength(1);
    expect(screen.queryByRole('alert')).toBeNull();
});
