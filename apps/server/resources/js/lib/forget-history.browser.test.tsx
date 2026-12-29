// A plain request that meets the end of the login, with a real 302 of a real server (kit/test/browser-server.ts).
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { requestJson } from '@/kit/admin/request-json';
import { PdfViewer } from '@/kit/content/pdf-viewer';
import { renderKitPage } from '@/kit/test/browser-pages';
import { LOGIN_IS_OVER, SIGN_IN } from '@/kit/test/browser-server';
import { w } from '@/kit/test/lang-words';

// oxlint-disable-next-line typescript/unbound-method
const forget = vi.mocked(router.clearHistory);
const asked = () =>
    performance
        .getEntriesByType('resource')
        .map(({ name }) => new URL(name).pathname);

beforeEach(() => {
    forget.mockClear();
    performance.clearResourceTimings();
});

it('the server of this test does send on', async () => {
    const answer = await fetch(LOGIN_IS_OVER);

    expect([answer.status, answer.redirected]).toEqual([200, true]);
    expect(new URL(answer.url).pathname).toBe(SIGN_IN);
});

it('requestJson: the sign-in page is a refusal, not a success without data', async () => {
    const answer = await requestJson(LOGIN_IS_OVER, { method: 'GET' });

    expect(answer).toEqual({
        ok: false,
        status: 401,
        errors: {},
        code: null,
        message: null,
    });
    expect(forget).toHaveBeenCalledTimes(1);
});

it('the PDF viewer: the time is over, the history is forgotten, and the sign-in page is never asked for', async () => {
    const renew = vi.fn();
    await renderKitPage(
        <PdfViewer
            url={`${LOGIN_IS_OVER}?signature=s`}
            label="Medical degree"
            maxPages={5}
            onRenew={renew}
        />,
    );

    expect(await screen.findByRole('alert')).toHaveTextContent(
        w('en', 'content.pdf.problem.ended.title'),
    );
    expect(forget).toHaveBeenCalledTimes(1);
    expect(asked()).not.toContain(SIGN_IN);
    expect(renew).not.toHaveBeenCalled();
});
