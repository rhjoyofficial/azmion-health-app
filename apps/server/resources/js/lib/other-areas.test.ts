// The list of the other areas is asked for when a visitor leaves the website, and by nothing a visitor does on it.
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { loadOtherAreasOnTheWay } from './other-areas';

type Start = (event: {
    detail: { visit: { url: URL; method: string } };
}) => void;

const seen = vi.hoisted(() => ({
    asked: 0,
    start: undefined as unknown,
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (_name: string, listener: unknown) => {
            seen.start = listener;
        },
    },
}));
vi.mock('@/work-areas', () => {
    seen.asked += 1;

    return {};
});

const visit = async (method: string, path: string) => {
    (seen.start as Start)({
        detail: { visit: { method, url: new URL(path, 'http://localhost') } },
    });
    await new Promise((next) => setTimeout(next, 20));
};

beforeEach(() => {
    seen.asked = 0;
    loadOtherAreasOnTheWay();
});

it('stays away while a visitor is on the website: its pages, the bare address, and a switch that only saves', async () => {
    await visit('get', '/bn');
    await visit('get', '/en/doctors?q=a');
    await visit('get', '/');
    await visit('post', '/locale');

    expect(seen.asked).toBe(0);
});

it('comes with the first page of another area', async () => {
    await visit('get', '/app/sign-in');

    expect(seen.asked).toBe(1);
});
