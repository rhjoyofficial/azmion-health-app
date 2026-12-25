// The field for the film of a video (plan-WP-23 decisions 1 to 4). How the pieces travel is send-film.test.ts.
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { siteProps } from '@/kit/test/site-props';
import { film, limits, uploadUrls } from '@/kit/test/video-fixtures';
import type { Locale } from '@/types/ui-kit';
import { FilmUpload } from './film-upload';
import type { FilmUploadProps } from './film-upload';
import { FakeFilmServer, filmFile } from './film-server';

const MB = 1024 * 1024;
let server: FakeFilmServer;

beforeEach(() => {
    server = new FakeFilmServer();
    server.install();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

function show(props: Partial<FilmUploadProps> = {}, locale: Locale = 'en') {
    setPageProps(siteProps(locale));
    const onWhole = vi.fn();
    const shown = renderKit(
        <FilmUpload
            upload={uploadUrls()}
            limits={limits}
            film={film('none')}
            onWhole={onWhole}
            {...props}
        />,
        { locale },
    );
    const input = shown.container.querySelector(
        'input[type="file"]',
    ) as HTMLInputElement;

    return {
        ...shown,
        onWhole,
        input,
        choose: (file: File) =>
            fireEvent.change(input, { target: { files: [file] } }),
    };
}

const begun = film('uploading');
begun.uploaded = {
    bytes: 8 * MB,
    ofBytes: 20 * MB,
    until: '2027-01-17T06:00:00Z',
};

describe('FilmUpload', () => {
    it.each(['en', 'bn'] as const)(
        'says what may be chosen, in %s',
        async (locale) => {
            const { container, input } = show({}, locale);
            expect(
                screen.getByRole('button', {
                    name: new RegExp(w(locale, 'videos_common.upload.choose')),
                }),
            ).toBeEnabled();
            expect(container).toHaveTextContent(
                locale === 'en'
                    ? /2,000 MB and 15 minutes/
                    : /2,000 MB ও 15 মিনিট/,
            );
            expect(container).not.toHaveTextContent('videos_common');
            expect(input.accept).toContain('.mov');
            await expectNoAxeViolations(container);
        },
    );

    it('sends the film and calls onWhole once', async () => {
        const { choose, onWhole, container } = show();
        choose(filmFile('a', 2500));
        expect(
            await screen.findByText(w('en', 'videos_common.upload.keep_open')),
        ).toBeInTheDocument();
        await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
        expect(screen.getByText(/^Uploaded/)).toBeInTheDocument();
        expect(server.runs).toBe(1);
        await expectNoAxeViolations(container);
    });

    it('asks for the same film again after a break, with what is there', () => {
        const { container } = show({ film: begun });
        expect(
            screen.getByRole('button', {
                name: new RegExp(w('en', 'videos_common.upload.choose_same')),
            }),
        ).toBeEnabled();
        expect(container).toHaveTextContent(/8\.0 MB of 20\.0 MB/);
        // 06:00 UTC is noon in Dhaka.
        expect(container).toHaveTextContent(/17\/01\/2027.*12:00/);
    });

    it('stops by hand and says what is there now', async () => {
        server.next('PUT 2', 'silent');
        const { choose, container, onWhole } = show();
        choose(filmFile('a', 2500));
        await waitFor(() => expect(server.calls).toContain('PUT 2'));
        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'forms.file.cancel') }),
        );

        expect(container).toHaveTextContent(
            w('en', 'videos_common.upload.choose_same'),
        );
        await act(async () => undefined);
        expect(server.calls).not.toContain('PUT 3');
        expect(onWhole).not.toHaveBeenCalled();
    });

    it.each([
        ['list.m3u8', 'not_a_film'],
        ['old.3gp', 'kind_not_taken'],
    ])('refuses %s before anything is sent', async (name, code) => {
        const { choose, container } = show();
        choose(filmFile('a', 100, name));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', `videos_common.problem.${code}`),
        );
        expect(
            screen.queryByRole('button', { name: w('en', 'forms.file.retry') }),
        ).toBeNull();
        expect(server.calls).toEqual([]);
        await expectNoAxeViolations(container);

        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'forms.file.choose_another'),
            }),
        );
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('refuses a film that is too large before anything is sent', async () => {
        const { choose } = show({ limits: { ...limits, maxMb: 1 } });
        const file = filmFile('a', 100);
        Object.defineProperty(file, 'size', { value: MB + 1 });
        choose(file);
        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'videos_common.problem.video_too_large'),
        );
        expect(server.calls).toEqual([]);
    });

    it('says it when the line is gone', async () => {
        server.next('PUT 1', ...Array<string>(20).fill('dead'));
        const { choose } = show();
        choose(filmFile('a', 100));
        expect(
            await screen.findByText(w('en', 'videos_common.upload.no_line')),
        ).toBeInTheDocument();
    });

    it('shows the words of the server and lets the same film try again', async () => {
        server.next('PUT 1', 'sign-in');
        const { choose, onWhole } = show();
        choose(filmFile('a', 100));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'videos_common.upload.signed_out'),
        );
        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'forms.file.retry') }),
        );
        await waitFor(() => expect(onWhole).toHaveBeenCalledTimes(1));
    });

    it('takes no company film before the three promises, except to go on', () => {
        const given = { rights: true, people: false, general: true };
        const promises = { wordingVersion: '2026-12-2', given };
        const { container, unmount } = show({ promises });
        expect(screen.getByRole('button')).toBeDisabled();
        expect(container).toHaveTextContent(
            w('en', 'videos_common.problem.promises_missing'),
        );
        unmount();

        show({ promises, film: begun });
        expect(screen.getByRole('button')).toBeEnabled();
    });

    it('asks before the page is closed only while a film is on its way', async () => {
        const isAsked = () => {
            const event = new Event('beforeunload', { cancelable: true });
            window.dispatchEvent(event);

            return event.defaultPrevented;
        };
        server.next('PUT 1', 'silent');
        const { choose, unmount } = show();
        expect(isAsked()).toBe(false);
        choose(filmFile('a', 100));
        await waitFor(() => expect(server.calls).toContain('PUT 1'));
        expect(isAsked()).toBe(true);
        unmount();
        expect(isAsked()).toBe(false);
    });

    it('keeps the phone awake while a film is on its way', async () => {
        const release = vi.fn(async () => undefined);
        const request = vi.fn(async () => ({ release }));
        Object.defineProperty(navigator, 'wakeLock', {
            value: { request },
            configurable: true,
        });
        const { choose, onWhole } = show();
        choose(filmFile('a', 2500));
        await waitFor(() => expect(onWhole).toHaveBeenCalled());
        await waitFor(() => expect(release).toHaveBeenCalledTimes(1));
        expect(request).toHaveBeenCalledWith('screen');
        Reflect.deleteProperty(navigator, 'wakeLock');
    });
});
