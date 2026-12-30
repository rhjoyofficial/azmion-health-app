// The working place of a doctor (plan-WP-19) in a real browser: a phone and a desk, Bangla and English, Light and Night, and the phone
// with large text. Nothing past the edge, axe with the real colours, nothing too small to press.
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import type * as Json from '@/kit/admin/request-json';
import { besideAnswer, doctorPage } from '@/kit/call/samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import Chats from '../chats/index';
import { chat, heldByOther, inbox, numbers } from '../chats/samples';
import Chat from '../chats/show';
import Unfinished from '../office/unfinished';
import Performance from '../performance/index';
import Templates from '../templates/index';
import Workspace from './consult';
import { history, shelf, signedNotes, workPage } from '@/kit/test/work-samples';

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

const pages: [string, ReactElement][] = [
    ['the workspace', <Workspace key="work" {...workPage} />],
    [
        'the workspace after the call',
        <Workspace key="after" {...workPage} call={null} notes={signedNotes} />,
    ],
    [
        'the chats',
        <Chats
            key="chats"
            inbox={{ ...inbox, ofShift: [heldByOther] }}
            reasonMinChars={10}
        />,
    ],
    ['one chat', <Chat key="chat" chat={chat} />],
    [
        'the templates',
        <Templates
            key="templates"
            shelf={shelf}
            url="/console/templates"
            favouritesUrl="/console/favourites"
        />,
    ],
    ['the numbers', <Performance key="numbers" numbers={numbers} />],
    [
        'left open',
        <Unfinished
            key="unfinished"
            rows={[
                {
                    doctorName: 'Kamal Uddin',
                    endedAt: '2027-01-15T04:00:00Z',
                    closeUrl: '/console/office/consults/c1/close-for-doctor',
                },
            ]}
            reasonMinChars={10}
            ownStepUp={null}
        />,
    ],
];

describe.each(pages)('%s', (_name, element) => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )('fits and reads: $width $locale $theme', async (mode) => {
        const { width, locale, theme } = mode;
        await page.viewport(width, 900);
        await renderKitPage(element, { locale, theme });
        await expectNoAxeViolationsAll(document.body);
        expectFits(width);
        const small = [
            ...document.querySelectorAll<HTMLElement>(
                'main :is(a[href], textarea, select)',
            ),
        ].filter(
            (one) =>
                one.checkVisibility() &&
                one.getBoundingClientRect().height < 43.5,
        );
        expect(small.map((one) => one.textContent)).toEqual([]);
    });

    it.each(['bn', 'en'] as const)(
        '360 wide with large text, %s',
        async (locale) => {
            await renderNarrow(element, { locale });
            await expectFitsNarrow();
        },
    );
});
