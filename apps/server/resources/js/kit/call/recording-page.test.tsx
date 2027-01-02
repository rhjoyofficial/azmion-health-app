// The recording of a call for the patient's side and the doctor (plan-WP-16 decisions 30 to 36): the copy is made when somebody asks, two
// films run by one button, there is no download, and after the time the office is asked.
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, pageOf } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import DoctorQuality from '@/pages/console/quality';
import RecordingList from '@/pages/patient/recordings/index';
import type {
    Film,
    OwnQualityPage,
    RecordingListPage,
    RecordingPage as Page,
} from '@/types/recording-pages';
import { RecordingPage } from './recording-page';
import { RecordedCall } from './two-films';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const NOW = '2027-01-15T07:00:00Z';
const page: Page = {
    consultId: 'c1',
    startedAt: NOW,
    isWhole: true,
    gapSeconds: 0,
    hasPicture: true,
    watchUntil: '2027-01-22T07:00:00Z',
    copy: 'none',
    request: null,
    stepUp: { url: '/auth/step-up', method: 'pin', minutes: 10 },
    urls: { play: '/rec', close: '/rec/close', request: null },
};
const films: Film[] = [
    { url: '/f/patient', role: 'patient', offsetMs: 1000, durationMs: 60_000 },
    { url: '/f/doctor', role: 'doctor', offsetMs: 0, durationMs: 60_000 },
];
const ok = (data: unknown) => ({ ok: true, status: 200, data });
const watch = () =>
    screen.getByRole('button', { name: w('en', 'recording.watch') });

beforeEach(() => {
    requestJson.mockReset();
    setPageProps({ auth: { user: { name: 'Rahima Begum' } } });
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue();
    vi.spyOn(HTMLMediaElement.prototype, 'pause').mockReturnValue();
});
afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

const list: RecordingListPage = {
    recordings: pageOf([
        {
            consultId: 'c1',
            doctor: 'Farhana Haque',
            startedAt: NOW,
            watchUntil: page.watchUntil,
            url: '/app/people/p1/consults/c1/recording',
        },
    ]) as RecordingListPage['recordings'],
};
const points: OwnQualityPage = {
    reviews: pageOf([
        {
            reviewId: 'v1',
            startedAt: NOW,
            points: 75,
            answers: { 'Did the doctor listen?': 'yes' },
            remark: 'Kind and clear.',
        },
    ]) as OwnQualityPage['reviews'],
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the pages of a recording, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['to watch', <RecordingPage key="a" page={page} />],
            [
                'after its time',
                <RecordingPage
                    key="b"
                    page={{
                        ...page,
                        isWhole: false,
                        gapSeconds: 90,
                        hasPicture: false,
                        urls: { ...page.urls, play: null, request: '/ask' },
                    }}
                />,
            ],
            ['the list', <RecordingList key="c" {...list} />],
            ['the points of the doctor', <DoctorQuality key="d" {...points} />],
        ])('%s: axe clean', async (_page, element) => {
            applyTheme(theme);
            const { container } = renderKit(element, { locale });
            await expectNoAxeViolations(container);
        });
    },
);

describe('watching', () => {
    it('asks again until the copy is there, then shows the doctor first and no way to download', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        requestJson
            .mockResolvedValueOnce(ok({ copy: 'making', films: [] }))
            .mockResolvedValueOnce(ok({ copy: 'ready', films }));
        const { container } = renderKit(<RecordingPage page={page} />, {
            locale: 'en',
        });
        await userEvent
            .setup({ advanceTimers: vi.advanceTimersByTime })
            .click(watch());
        expect(
            await screen.findByText(w('en', 'recording.making')),
        ).toBeVisible();
        await act(() => vi.advanceTimersByTimeAsync(5_100));

        const shown = [...container.querySelectorAll('video')];
        expect(shown.map((one) => one.getAttribute('src'))).toEqual([
            '/f/doctor',
            '/f/patient',
        ]);
        expect(shown.every((one) => !one.controls)).toBe(true);
        expect(container.querySelector('a[download]')).toBeNull();
    });

    it('says when it is lost, and ends the viewing when the page goes', async () => {
        requestJson.mockResolvedValue(ok({ copy: 'ready', films }));
        const { container, unmount } = renderKit(
            <RecordingPage page={page} />,
            { locale: 'en' },
        );
        await userEvent.click(watch());
        await waitFor(() =>
            expect(container.querySelectorAll('video')).toHaveLength(2),
        );
        unmount();
        expect(requestJson).toHaveBeenLastCalledWith('/rec/close', {
            body: {},
        });
    });

    it('writes the viewer across the picture of staff, and across nobody else', async () => {
        requestJson.mockResolvedValue(ok({ copy: 'ready', films }));
        renderKit(
            <RecordedCall
                play="/rec"
                close="/rec/close"
                copy="none"
                stepUp={page.stepUp}
                viewer="Ada Admin, 13:00"
            />,
            { locale: 'en' },
        );
        await userEvent.click(watch());
        expect(await screen.findAllByText('Ada Admin, 13:00')).toHaveLength(2);
    });

    it('shows the words of the server when it says no', async () => {
        requestJson.mockResolvedValue({
            ok: false,
            status: 404,
            code: null,
            message: 'It is not there any more.',
            errors: {},
        });
        renderKit(<RecordingPage page={page} />, { locale: 'en' });
        await userEvent.click(watch());
        expect(
            await screen.findByText('It is not there any more.'),
        ).toBeVisible();
        expect(watch()).toBeEnabled();
    });
});

describe('asking the office', () => {
    const over: Page = {
        ...page,
        urls: { ...page.urls, play: null, request: '/ask' },
    };

    it('needs a reason, sends it once, and shows that it waits', async () => {
        requestJson.mockResolvedValue(
            ok({ status: 'requested', askedAt: NOW }),
        );
        renderKit(<RecordingPage page={over} />, { locale: 'en' });
        const send = () =>
            screen.getByRole('button', { name: w('en', 'recording.ask.send') });
        await userEvent.click(send());
        expect(requestJson).not.toHaveBeenCalled();

        await userEvent.type(
            screen.getByRole('textbox'),
            'I want to hear the advice again',
        );
        await userEvent.click(send());
        expect(requestJson).toHaveBeenCalledWith('/ask', {
            body: { reason: 'I want to hear the advice again' },
        });
        expect(
            await screen.findByText(w('en', 'recording.ask.is.requested'), {
                exact: false,
            }),
        ).toBeVisible();
        expect(screen.queryByRole('textbox')).toBeNull();
    });
});
