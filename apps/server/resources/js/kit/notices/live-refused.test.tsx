// The server may refuse the live line: a patient with an open text gets 403 "consent_required" for it (plan-WP-15, "The live line").
// Shown with the real Echo and Pusher, because what they do then is the question; only the wire is ours.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import type Pusher from 'pusher-js';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { NoticeCentre } from './notice-centre';
import { centre, rowsOf } from './samples';

vi.mock('@laravel/echo-react', async (original) => {
    const real = await original<typeof import('@laravel/echo-react')>();
    // The one that a browser gets; Node would take another.
    const web = await vi.importActual<{ default: typeof Pusher }>(
        'pusher-js/dist/web/pusher.js',
    );

    return {
        ...real,
        configureEcho: (config: Parameters<typeof real.configureEcho>[0]) =>
            real.configureEcho({
                ...config,
                Pusher: web.default,
                key: 'test',
                wsHost: 'line.test',
                wsPort: 80,
                forceTLS: false,
            } as Parameters<typeof real.configureEcho>[0]),
    };
});

type Told = { event: string; channel?: string; data?: unknown };

/** The end of the line that the browser holds. It opens at once and answers a ping. */
const line = {
    sockets: 0,
    sent: [] as Told[],
    say: (() => {}) as (told: Told) => void,
};

class Socket {
    onopen?: () => void;
    onmessage?: (message: { data: string }) => void;
    onclose?: () => void;

    constructor() {
        line.sockets += 1;
        line.say = (told) =>
            this.onmessage?.({
                data: JSON.stringify({
                    ...told,
                    data: JSON.stringify(told.data ?? {}),
                }),
            });
        setTimeout(() => {
            this.onopen?.();
            line.say({
                event: 'pusher:connection_established',
                data: { socket_id: '1.1', activity_timeout: 30 },
            });
        });
    }

    send(text: string) {
        const told = JSON.parse(text) as Told;
        line.sent.push(told);

        if (told.event === 'pusher:ping') {
            setTimeout(() => line.say({ event: 'pusher:pong' }));
        }
    }

    close() {
        this.onclose?.();
    }
}

/** Who asks for the line, and what the server says. */
const door = { asked: [] as string[], status: 403, body: '' };

class Request {
    readyState = 0;
    status = 0;
    responseText = '';
    onreadystatechange?: () => void;

    open(method: string, url: string) {
        door.asked.push(`${method} ${url}`);
    }

    setRequestHeader() {}

    send() {
        setTimeout(() => {
            Object.assign(this, {
                readyState: 4,
                status: door.status,
                responseText: door.body,
            });
            this.onreadystatechange?.();
        });
    }
}

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const later = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

/** The line is loaded and hangs in the page only at the end of the first step; then it opens and asks at the door. */
const lineIsUp = async () => {
    await later(0);
    await later(1_000);
};

/** The server answers the last question with the same rows. */
const answered = () =>
    act(() => {
        const options = reload.mock.calls.at(-1)![0] as unknown as {
            onFinish: () => void;
        };
        options.onFinish();
    });

beforeEach(async () => {
    // The page loads this file by itself; here it is there already, so that no real time passes.
    await import('./live');
    vi.useFakeTimers();
    vi.stubGlobal('WebSocket', Socket);
    vi.stubGlobal('XMLHttpRequest', Request);
    reload.mockReset();
    // oxlint-disable-next-line typescript/unbound-method
    vi.mocked(router.on).mockReturnValue(() => undefined);
    setPageProps({ auth: { user: { id: 'u1' }, permissions: [] } });
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

it('says nothing when the line is refused, reads on every minute, and has the line again after the text was accepted', async () => {
    const complaints = (['error', 'warn', 'log'] as const).map((kind) =>
        vi.spyOn(console, kind).mockImplementation(() => undefined),
    );
    door.body = JSON.stringify({ code: 'consent_required' });
    const page = renderKit(<NoticeCentre {...centre(rowsOf(9, 8))} />);
    const before = document.body.textContent;

    await lineIsUp();
    expect(door.asked).toEqual(['POST /broadcasting/auth']);

    // Ten minutes: the reading goes on, and nobody asks for the line again and again.
    for (let minute = 1; minute <= 10; minute += 1) {
        await later(65_000);
        expect(reload).toHaveBeenCalledTimes(minute);
        answered();
    }

    expect(door.asked).toHaveLength(1);
    expect(line.sockets).toBe(1);
    expect(line.sent.map(({ event }) => event)).not.toContain(
        'pusher:subscribe',
    );
    expect(document.body.textContent).toBe(before);
    expect(screen.queryByRole('alert')).toBeNull();
    complaints.forEach((complaint) => expect(complaint).not.toHaveBeenCalled());

    // The text is accepted, and the page is opened again.
    page.unmount();
    Object.assign(door, {
        asked: [],
        status: 200,
        body: JSON.stringify({ auth: 'test:signed' }),
    });
    reload.mockReset();
    renderKit(<NoticeCentre {...centre(rowsOf(9, 8))} />);
    await lineIsUp();
    expect(door.asked).toEqual(['POST /broadcasting/auth']);
    expect(line.sent.at(-1)).toMatchObject({
        event: 'pusher:subscribe',
        data: { channel: 'private-users.u1', auth: 'test:signed' },
    });

    act(() => {
        line.say({
            event: 'pusher_internal:subscription_succeeded',
            channel: 'private-users.u1',
        });
        line.say({
            event: 'notification.created',
            channel: 'private-users.u1',
        });
    });
    await later(1_000);
    expect(reload).toHaveBeenCalledTimes(1);
});
