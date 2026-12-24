// Verifier round 2, LOW 5: a language load that fails (a dropped connection, a deploy that
// replaced the chunk) is retried once and never cached, so the next call can still succeed.
import { describe, expect, it } from 'vite-plus/test';
import { createMessageLoader, loadMessages } from './messages';
import type { Messages } from './i18n';

type Loader = () => Promise<{ default: Messages }>;

it('ships no word of the staff notices on an accepted deletion with the pages (CR-28)', async () => {
    const keys = Object.keys(await loadMessages('bn'));

    expect(keys).toContain('common.actions.close');
    expect(keys.filter((key) => key.startsWith('accounts_deletion.'))).toEqual(
        [],
    );
});

function files(en: Loader, bn: Loader = en): Record<string, Loader> {
    return {
        '../../../../lang/json/common/en.json': en,
        '../../../../lang/json/common/bn.json': bn,
    };
}

describe('createMessageLoader', () => {
    it('merges the files of one language', async () => {
        const load = createMessageLoader({
            '../../../../lang/json/common/en.json': () =>
                Promise.resolve({ default: { 'common.a': 'A' } }),
            '../../../../lang/json/nav/en.json': () =>
                Promise.resolve({ default: { 'nav.b': 'B' } }),
            '../../../../lang/json/nav/bn.json': () =>
                Promise.resolve({ default: { 'nav.b': 'খ' } }),
        });

        await expect(load('en')).resolves.toEqual({
            'common.a': 'A',
            'nav.b': 'B',
        });
    });

    it('retries a failed load once', async () => {
        let calls = 0;
        const load = createMessageLoader(
            files(() => {
                calls += 1;

                return calls === 1
                    ? Promise.reject(new Error('offline'))
                    : Promise.resolve({ default: { 'common.a': 'A' } });
            }),
        );

        await expect(load('en')).resolves.toEqual({ 'common.a': 'A' });
        expect(calls).toBe(2);
    });

    it('rejects after the retry and does not cache the failure', async () => {
        let calls = 0;
        const load = createMessageLoader(
            files(() => {
                calls += 1;

                return Promise.reject(new Error('offline'));
            }),
        );

        await expect(load('en')).rejects.toThrow('offline');
        expect(calls).toBe(2);

        await expect(load('en')).rejects.toThrow('offline');
        expect(calls).toBe(4);
    });

    it('keeps a successful load (one fetch per language)', async () => {
        let calls = 0;
        const load = createMessageLoader(
            files(() => {
                calls += 1;

                return Promise.resolve({ default: { 'common.a': 'A' } });
            }),
        );

        await load('en');
        await load('en');
        expect(calls).toBe(1);
    });
});

// Verifier round 3, LOW 6: the retry must not be answered from a cache that holds the failure
// (a browser can keep a failed module import), so it fetches the JSON file with a fresh query.
describe('createMessageLoader retry', () => {
    it('retries through the file URL with a cache-busting query', async () => {
        const fetched: string[] = [];
        const load = createMessageLoader(
            files(() => Promise.reject(new Error('stale chunk'))),
            {
                '../../../../lang/json/common/en.json':
                    '/build/assets/en-abc123.json',
                '../../../../lang/json/common/bn.json':
                    '/build/assets/bn-def456.json',
            },
            (url) => {
                fetched.push(url);

                return Promise.resolve({ 'common.a': 'A' });
            },
        );

        await expect(load('en')).resolves.toEqual({ 'common.a': 'A' });
        expect(fetched).toHaveLength(1);
        expect(fetched[0]).toMatch(
            /^\/build\/assets\/en-abc123\.json\?retry=[0-9a-z]+$/u,
        );
    });

    it('still fails (uncached) when the fresh fetch fails too', async () => {
        let fetches = 0;
        const load = createMessageLoader(
            files(() => Promise.reject(new Error('offline'))),
            { '../../../../lang/json/common/en.json': '/a.json' },
            () => {
                fetches += 1;

                return Promise.reject(new Error('offline'));
            },
        );

        await expect(load('en')).rejects.toThrow('offline');
        await expect(load('en')).rejects.toThrow('offline');
        expect(fetches).toBe(2);
    });
});
