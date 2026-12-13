// Verifier round 2, LOW 5: a language load that fails (a dropped connection, a deploy that
// replaced the chunk) is retried once and never cached, so the next call can still succeed.
import { describe, expect, it } from 'vite-plus/test';
import { createMessageLoader } from './messages';
import type { Messages } from './i18n';

type Loader = () => Promise<{ default: Messages }>;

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
