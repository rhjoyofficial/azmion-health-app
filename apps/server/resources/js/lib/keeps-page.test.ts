import type { VisitOptions } from '@inertiajs/core';
import { describe, expect, it, vi } from 'vite-plus/test';
import { keepPage } from './keeps-page';
import { isBehindWrite } from './who-asked';

vi.mock('./who-asked', () => ({ isBehindWrite: vi.fn(() => false) }));

const answered = (status: number, own?: VisitOptions['onHttpException']) => {
    const failed = vi.fn();
    const result = keepPage({ onHttpException: own }, failed).onHttpException?.(
        { status, data: '', headers: {} },
    );

    return { isTaken: result === false, failed: failed.mock.calls.length };
};

describe('a page that says itself that the server failed', () => {
    it.each([500, 502, 503])('takes %i', (status) => {
        expect(answered(status)).toEqual({ isTaken: true, failed: 1 });
    });

    it.each([403, 404, 419, 429])(
        'takes %i only when it came from the page behind the write: a payment with it is in doubt',
        (status) => {
            const own = vi.fn();

            expect(answered(status, own)).toEqual({
                isTaken: false,
                failed: 0,
            });
            expect(own).toHaveBeenCalledTimes(1);

            vi.mocked(isBehindWrite).mockReturnValueOnce(true);
            expect(answered(status, own)).toEqual({ isTaken: true, failed: 1 });
            expect(own).toHaveBeenCalledTimes(1);
        },
    );
});
