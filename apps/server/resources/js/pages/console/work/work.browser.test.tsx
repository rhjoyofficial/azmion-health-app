// The workspace of a consult (plan-WP-19) in a real browser, during and after the call.
import { beforeEach, vi } from 'vite-plus/test';
import type * as Json from '@/kit/admin/request-json';
import { besideAnswer, doctorPage } from '@/kit/call/samples';
import { everyLookOf } from '@/kit/test/every-look';
import {
    history,
    referral,
    signedNotes,
    workPage,
} from '@/kit/test/work-samples';
import Workspace from './consult';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));
vi.mock('@/kit/call/live', () => ({ default: () => null }));
vi.mock('@/lib/echo', () => ({ useEcho: () => undefined }));

const answer = (data: unknown) => ({ ok: true, status: 200, data });

beforeEach(() => {
    requestJson.mockImplementation(async (url: string) =>
        url === workPage.consult.urls.history
            ? answer(history)
            : url.endsWith('/state')
              ? answer(doctorPage.state)
              : (besideAnswer(url) ??
                answer({ ...workPage.notes, state: doctorPage.state })),
    );
});

everyLookOf([
    ['the workspace', <Workspace key="work" {...workPage} />],
    [
        'the workspace after the call',
        <Workspace
            key="after"
            {...workPage}
            consult={{ ...workPage.consult, status: 'ended', referral }}
            call={null}
            notes={signedNotes}
        />,
    ],
]);
