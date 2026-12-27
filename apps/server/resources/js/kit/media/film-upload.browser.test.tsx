// The upload field in a real browser (plan-WP-23 decision 1): the card and its words fit a small phone in both languages and
// both themes, at rest, on the way without a line, and refused. The server is a stand-in.
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { film, limits, uploadUrls } from '@/kit/test/video-fixtures';
import type { Trouble } from '@/kit/test/film-server';
import { FilmUpload } from './film-upload';
import { FakeFilmServer, filmFile } from '@/kit/test/film-server';

const LONG = 'my-chamber-recording-with-a-very-long-name-20270115-0830.mp4';
const begun = film('uploading');
begun.uploaded = {
    bytes: 8 * 1024 * 1024,
    ofBytes: 1900 * 1024 * 1024,
    until: '2027-01-17T06:00:00Z',
    isOwn: true,
};

let server: FakeFilmServer;

beforeEach(() => {
    server = new FakeFilmServer();
    server.install();
});

afterEach(() => vi.unstubAllGlobals());

describe.each(combinations)(
    'the upload field, $theme $locale',
    ({ theme, locale }) => {
        const show = async () => {
            await page.viewport(320, 700);
            await renderKitPage(
                <main className="bg-surface-page p-4">
                    <h1 className="text-h1 text-text-primary">Video</h1>
                    <FilmUpload
                        upload={uploadUrls()}
                        limits={limits}
                        film={begun}
                        onWhole={() => undefined}
                    />
                </main>,
                { theme, locale },
            );
        };
        const choose = (piece: number, ...troubles: Trouble[]) => {
            server.next(`PUT ${piece}`, ...troubles);
            fireEvent.change(
                document.querySelector('input[type="file"]') as Element,
                { target: { files: [filmFile('a', 2500, LONG)] } },
            );
        };

        it('fits at rest, waiting for the line, and refused', async () => {
            await show();
            await screen.findByText(
                w(locale, 'videos_common.upload.choose_same'),
            );
            expectFits(320);
            await expectNoAxeViolationsAll();

            choose(2, ...Array<Trouble>(20).fill('dead'));
            await screen.findByText(w(locale, 'videos_common.upload.no_line'));
            expectFits(320);
            await expectNoAxeViolationsAll();

            // Part of the film is there: a question comes before it is thrown away.
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'forms.file.cancel'),
                }),
            );
            const question = await screen.findByRole('alertdialog');
            expectFits(320);
            await expectNoAxeViolationsAll();
            await userEvent.click(
                within(question).getByRole('button', {
                    name: w(locale, 'videos_common.upload.stop_confirm'),
                }),
            );
            await waitFor(() =>
                expect(
                    screen.getByRole('button', {
                        name: new RegExp(
                            w(locale, 'videos_common.upload.choose'),
                        ),
                    }),
                ).toHaveFocus(),
            );
            choose(1, 'sign-in');
            await screen.findByText(
                w(locale, 'videos_common.upload.signed_out'),
            );
            expectFits(320);
            await expectNoAxeViolationsAll();
        });
    },
);
