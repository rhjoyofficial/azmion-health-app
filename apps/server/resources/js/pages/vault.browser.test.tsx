// plan-WP-18, group F: the patient pages of the health records in a real browser (Chromium), as an old
// person on a small cheap phone sees them: 360 px wide, in Bangla with large text (130 %) and in
// English, with long names. Nothing may reach past the right edge, and axe runs with the contrast
// rule on real colours in Light and Night. Then the parts only a browser can prove: real pictures
// that open, stay open and get fresh links after 6 minutes.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import { useState } from 'react';
import type { ReactElement } from 'react';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    setPageProps,
} from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import bangla from '@/kit/test/fixtures/pdf/bangla.pdf?url';
import locked from '@/kit/test/fixtures/pdf/locked.pdf?url';
import scan from '@/kit/test/fixtures/pdf/scan-jbig2.pdf?url';
import { BLACK_BOX, buildPdf } from '@/kit/test/pdf-bytes';
import {
    doctorsFound,
    uploadOpened,
    vaultPageStates,
} from '@/kit/test/vault-pages';
import type { SignedPage, VaultItemPageProps } from '@/types/vault-pages';
import VaultAdd from './patient/vault/add';
import VaultIndex from './patient/vault/index';
import VaultItem from './patient/vault/item';
import VaultShareNew from './patient/vault/share-new';
import VaultShares from './patient/vault/shares';
import VaultTimeline from './patient/vault/timeline';

// The router methods are mocks (kit/test/browser-setup.ts): no `this` to lose.
/* oxlint-disable typescript/unbound-method */
const reload = vi.mocked(router.reload);
const post = vi.mocked(router.post);
const visit = vi.mocked(router.visit);
/* oxlint-enable typescript/unbound-method */

// Long on purpose: the longest words a card must hold at 360 px with large text.
const personName = 'মোছাম্মৎ রহিমা খাতুন চৌধুরী';
const longTitle =
    'ঢাকামেডিকেলকলেজহাসপাতালেরছাড়পত্রওসবপরীক্ষারফলাফল ২০২৬ সালের ডিসেম্বর মাসের রক্ত পরীক্ষার পূর্ণ রিপোর্ট';
const doctorName = 'অধ্যাপক ডা. মোহাম্মদ আনোয়ার হোসেন চৌধুরী';

/** A page of paper of the real size, drawn here: its colour says which page and which link it is. */
function drawn(colour: string): string {
    const canvas = document.createElement('canvas');
    canvas.width = 1414;
    canvas.height = 2000;
    const paper = canvas.getContext('2d')!;
    paper.fillStyle = 'white';
    paper.fillRect(0, 0, 1414, 2000);
    paper.fillStyle = colour;
    paper.fillRect(100, 100, 1214, 200);

    return canvas.toDataURL('image/png');
}

let first: SignedPage[] = [];
let second: SignedPage[] = [];

beforeAll(() => {
    const pages = (colours: string[]) =>
        colours.map((colour, index) => ({
            page: index + 1,
            width: 1414,
            height: 2000,
            url: drawn(colour),
        }));

    first = pages(['navy', 'teal', 'olive']);
    second = pages(['blue', 'green', 'purple']);
});

const index = vaultPageStates['patient/vault/index'];
const add = vaultPageStates['patient/vault/add'].full;
const item = vaultPageStates['patient/vault/item'];
const timeline = vaultPageStates['patient/vault/timeline'];
const shares = vaultPageStates['patient/vault/shares'];
const shareNew = vaultPageStates['patient/vault/share-new'];

const longIndex = {
    ...index.full.props,
    personName,
    items: {
        ...index.full.props.items,
        data: index.full.props.items.data.map((row) => ({
            ...row,
            title: longTitle,
        })),
    },
};
const longItem = (props: VaultItemPageProps): VaultItemPageProps => ({
    ...props,
    personName,
    title: longTitle,
    pages: props.pages.length > 0 ? first : [],
});
const paper = (props: VaultItemPageProps) => () => (
    <VaultItem {...longItem(props)} />
);

type Shot = {
    name: string;
    render: () => ReactElement;
    errors?: Record<string, string>;
};

const shots: Shot[] = [
    { name: 'list', render: () => <VaultIndex {...longIndex} /> },
    {
        name: 'list-empty',
        render: () => (
            <VaultIndex {...index.empty.props} personName={personName} />
        ),
    },
    {
        name: 'list-bad-search',
        render: () => <VaultIndex {...longIndex} />,
        errors: index.badSearch.errors,
    },
    {
        name: 'list-family-adult',
        render: () => (
            <VaultIndex {...index.familyAdult.props} personName={personName} />
        ),
    },
    {
        name: 'add',
        render: () => <VaultAdd {...add.props} personName={personName} />,
    },
    { name: 'item', render: paper(item.full.props) },
    { name: 'item-empty', render: paper(item.empty.props) },
    { name: 'item-family-adult', render: paper(item.familyAdult.props) },
    { name: 'item-hidden', render: paper(item.hidden.props) },
    { name: 'item-same', render: paper(item.looksTheSame.props) },
    { name: 'item-not-kept', render: paper(item.originalNotKept.props) },
    { name: 'item-original-waits', render: paper(item.originalWaits.props) },
    {
        name: 'item-original-refused',
        render: paper(item.originalRefused.props),
    },
    {
        name: 'timeline',
        render: () => (
            <VaultTimeline
                {...timeline.full.props}
                personName={personName}
                entries={{
                    ...timeline.full.props.entries,
                    data: timeline.full.props.entries.data.map((row) => ({
                        ...row,
                        title: longTitle,
                    })),
                }}
            />
        ),
    },
    {
        name: 'timeline-empty',
        render: () => <VaultTimeline {...timeline.empty.props} />,
    },
    {
        name: 'shares',
        render: () => (
            <VaultShares
                {...shares.full.props}
                personName={personName}
                live={shares.full.props.live.map((row) => ({
                    ...row,
                    doctorName,
                    papers: row.papers.map((one) => ({
                        ...one,
                        title: longTitle,
                        sharedByName: personName,
                    })),
                }))}
                ended={shares.full.props.ended.map((row) => ({
                    ...row,
                    doctorName,
                    titles: [longTitle, null],
                    sharedByName: personName,
                }))}
            />
        ),
    },
    {
        name: 'shares-empty',
        render: () => <VaultShares {...shares.empty.props} />,
    },
    {
        name: 'share-new',
        render: () => (
            <VaultShareNew
                {...shareNew.full.props}
                personName={personName}
                chosen={{ ...shareNew.full.props.chosen!, title: longTitle }}
                items={{
                    ...shareNew.full.props.items,
                    data: shareNew.full.props.items.data.map((row) => ({
                        ...row,
                        title: longTitle,
                    })),
                }}
            />
        ),
        errors: shareNew.error.errors,
    },
    {
        name: 'share-new-empty',
        render: () => <VaultShareNew {...shareNew.empty.props} />,
    },
];

const shared = (errors: Record<string, string> = {}) => ({
    auth: { user: { id: 'u1', name: personName }, permissions: [] },
    errors,
});

describe('the health records on a small phone', () => {
    it.each(shots)(
        '$name fits 360 px in Bangla with large text, and in English',
        async ({ name, render, errors }) => {
            await page.viewport(360, 800);
            const bangla = await renderKitPage(render(), {
                locale: 'bn',
                largeText: true,
                props: shared(errors),
            });

            expectFits(360);
            await shoot(`${name}-360-bn.png`, 360, 'wp-18');
            bangla.unmount();

            await page.viewport(360, 800);
            await renderKitPage(render(), {
                locale: 'en',
                props: shared(errors),
            });
            expectFits(360);
        },
    );

    it.each(shots)(
        '$name passes axe with real colours: Bangla in Night, English in Light',
        async ({ render, errors }) => {
            await page.viewport(360, 800);
            const night = await renderKitPage(render(), {
                locale: 'bn',
                theme: 'dark',
                props: shared(errors),
            });

            await expectNoAxeViolationsAll();
            night.unmount();

            await renderKitPage(render(), {
                locale: 'en',
                props: shared(errors),
            });
            await expectNoAxeViolationsAll();
        },
    );

    it('the list, a paper and the shares stand well on a wide screen too', async () => {
        for (const name of ['list', 'item', 'shares', 'share-new']) {
            const shot = shots.find((one) => one.name === name)!;
            await page.viewport(1440, 900);
            const view = await renderKitPage(shot.render(), {
                locale: 'bn',
                props: shared(),
            });

            expectFits(1440);
            await shoot(`${name}-1440-bn.png`, 1440, 'wp-18');
            view.unmount();
        }
    });
});

describe('the dialogs on a small phone', () => {
    beforeEach(() => page.viewport(360, 640));

    it.each([
        ['change', () => <VaultItem {...item.full.props} />, /বদলান$/],
        ['hide', () => <VaultItem {...item.full.props} />, /^লুকান$/],
        ['delete', () => <VaultItem {...item.full.props} />, /আপলোড মুছুন/],
        ['extend', () => <VaultShares {...shares.full.props} />, /সময় বাড়ান/],
    ] as const)(
        '%s fits and passes axe, in Bangla with large text',
        async (name, render, button) => {
            await renderKitPage(render(), {
                locale: 'bn',
                largeText: true,
                props: shared(),
            });
            await userEvent.click(
                screen.getAllByRole('button', { name: button })[0],
            );
            const dialog = await screen.findByRole(
                name === 'change' || name === 'extend'
                    ? 'dialog'
                    : 'alertdialog',
            );

            expect(dialog.scrollWidth).toBeLessThanOrEqual(dialog.clientWidth);
            expect(dialog.getBoundingClientRect().bottom).toBeLessThanOrEqual(
                640.5,
            );
            await expectNoAxeViolationsAll(dialog);
        },
    );
});

describe('sharing on a small phone', () => {
    beforeEach(() => page.viewport(360, 640));
    afterEach(() => vi.unstubAllGlobals());

    it('the question names the doctor, the paper and the end, and asks for no PIN', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(() =>
                Promise.resolve(
                    new Response(
                        JSON.stringify({
                            data: [
                                { ...doctorsFound.data[0], name: doctorName },
                            ],
                        }),
                        { headers: { 'Content-Type': 'application/json' } },
                    ),
                ),
            ),
        );
        await renderKitPage(<VaultShareNew {...shareNew.full.props} />, {
            locale: 'bn',
            largeText: true,
            props: shared(),
        });
        await userEvent.type(screen.getByRole('searchbox'), 'আনোয়ার');
        await userEvent.click(
            await screen.findByRole('button', { name: /SAMPLE-1001/ }),
        );
        await userEvent.click(screen.getByRole('radio', { name: '৭ দিন' }));
        await userEvent.click(
            screen.getByRole('button', { name: 'দেখে নিয়ে শেয়ার করুন' }),
        );
        const question = await screen.findByRole('alertdialog');

        expect(question).toHaveTextContent(doctorName);
        expect(question).toHaveTextContent('Blood test');
        expect(question).toHaveTextContent('পর্যন্ত খুলতে পারবেন');
        expect(question.querySelector('input')).toBeNull();
        expect(question.scrollWidth).toBeLessThanOrEqual(question.clientWidth);
        await expectNoAxeViolationsAll(question);
        expect(post).not.toHaveBeenCalled();
    });

    it('the line on the list leads to the shares, where one tap stops one', async () => {
        const list = await renderKitPage(<VaultIndex {...index.full.props} />, {
            props: shared(),
        });
        expect(
            screen.getByRole('link', { name: 'See or stop it' }),
        ).toHaveAttribute('href', index.full.props.own?.sharesUrl);
        list.unmount();

        await renderKitPage(<VaultShares {...shares.full.props} />, {
            props: shared(),
        });
        await userEvent.click(
            screen.getAllByRole('button', { name: 'Stop sharing' })[0],
        );
        expect(visit).toHaveBeenCalledWith(
            shares.full.props.live[0].papers[0].stopUrl,
            expect.objectContaining({ method: 'delete' }),
        );
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

describe('the pictures of a paper', () => {
    const picture = () => screen.getByRole<HTMLImageElement>('img');
    const isOpen = () => {
        const { complete, naturalWidth } = picture();

        return complete && naturalWidth === 1414;
    };

    afterEach(() => vi.useRealTimers());

    it('page 3 still opens after 6 minutes, with the links of that moment', async () => {
        await page.viewport(360, 800);
        vi.useFakeTimers({ toFake: ['Date'], now: Date.now() });

        // The server's part: a reload of `pages` brings the same paper with new links.
        let renew = () => {};
        const Opened = () => {
            const [pages, setPages] = useState(first);
            renew = () => setPages(second);

            return <VaultItem {...item.full.props} pages={pages} />;
        };
        reload.mockReset().mockImplementation((options) => {
            renew();
            options?.onSuccess?.({ props: {} } as never);
            options?.onFinish?.({} as never);
        });

        await renderKitPage(<Opened />, { props: shared() });
        await expect.poll(isOpen).toBe(true);
        await userEvent.click(
            screen.getByRole('button', { name: 'Next page' }),
        );
        await expect.poll(isOpen).toBe(true);
        expect(reload).not.toHaveBeenCalled();

        vi.setSystemTime(Date.now() + 6 * 60 * 1000);
        await userEvent.click(
            screen.getByRole('button', { name: 'Next page' }),
        );
        await expect.poll(isOpen).toBe(true);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(reload.mock.lastCall?.[0]?.only).toEqual(['pages']);
        expect(picture().src).toBe(second[2].url);

        // A page that was open stays as it was loaded.
        await userEvent.click(
            screen.getByRole('button', { name: 'Previous page' }),
        );
        expect(picture().src).toBe(first[1].url);
        expect(isOpen()).toBe(true);
    });

    it('keeps the four buttons of the viewer on one line, with large text too', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<VaultItem {...item.full.props} pages={first} />, {
            locale: 'bn',
            largeText: true,
            props: shared(),
        });
        const tops = ['ছোট করুন', 'বড় করুন', 'আগের পাতা', 'পরের পাতা'].map(
            (name) =>
                screen.getByRole('button', { name }).getBoundingClientRect()
                    .top,
        );

        expect(new Set(tops).size).toBe(1);
    });

    it('grows inside its frame and never pushes the page wide', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<VaultItem {...item.full.props} pages={first} />, {
            props: shared(),
        });
        await expect.poll(isOpen).toBe(true);
        const before = picture().getBoundingClientRect().width;
        await userEvent.click(screen.getByRole('button', { name: 'Bigger' }));
        await userEvent.click(screen.getByRole('button', { name: 'Bigger' }));

        expect(picture().getBoundingClientRect().width).toBeCloseTo(
            before * 2,
            0,
        );
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(360);
    });
});

// The server goes back to the page with its words, and that one answer holds the rows as they are now
// (VaultProblem::render): nothing is asked for a second time.
describe('a later end chosen on an old page', () => {
    const { live, ended } = shares.full.props;
    const [row] = live;
    const [one] = row.papers;
    const doctors = [1, 2, 3, 4, 5].map((number) => ({
        ...row,
        doctorName: `Dr. Number ${number}`,
        stopAllUrl: `/stop-all/${number}`,
        papers: [
            {
                ...one,
                title: `Paper ${number}`,
                stopUrl: `/stop/${number}`,
                extendUrl: `/extend/${number}`,
            },
        ],
    }));
    const changed =
        'The end of this share has changed: it now ends on 30/12/2026, 10:00 AM. Look at My shares again, then choose.';
    const over = 'This share has already ended.';
    const newEnd = '2026-12-30T04:00:00Z';

    it.each([
        [
            'the end has changed since',
            changed,
            {
                live: [
                    ...doctors.slice(0, 4),
                    {
                        ...doctors[4],
                        endsAt: newEnd,
                        papers: [
                            {
                                ...doctors[4].papers[0],
                                stopUrl: '/stop/new',
                                extendUrl: '/extend/new',
                            },
                        ],
                    },
                ],
                ended,
            },
        ],
        [
            'the share has ended since',
            over,
            {
                live: doctors.slice(0, 4),
                ended: [
                    {
                        ...ended[0],
                        doctorName: 'Dr. Number 5',
                        titles: ['Paper 5'],
                    },
                ],
            },
        ],
    ])(
        '%s: the words stay in view, over the rows as they are now',
        async (_name, words, now) => {
            await page.viewport(360, 800);
            post.mockReset();
            let answered: (rows: typeof now) => void = () => undefined;
            const Opened = () => {
                const [rows, setRows] = useState<typeof now>({
                    live: doctors,
                    ended: [],
                });
                answered = setRows;

                return <VaultShares {...shares.full.props} {...rows} />;
            };
            await renderKitPage(<Opened />, { props: shared() });
            const extend = () =>
                screen.getAllByRole('button', { name: 'Extend' });
            await userEvent.click(extend().at(-1)!);
            const sheet = within(await screen.findByRole('dialog'));
            await userEvent.click(sheet.getByRole('radio', { name: '7 days' }));
            await userEvent.click(
                sheet.getByRole('button', { name: 'Extend' }),
            );
            expect(post.mock.lastCall?.[0]).toBe('/extend/5');

            act(() => {
                setPageProps(shared({ form: words }));
                answered(now);
                post.mock.lastCall![2]?.onError?.({ form: words });
                post.mock.lastCall![2]?.onFinish?.({} as never);
            });
            await expect.poll(() => screen.queryByRole('dialog')).toBeNull();
            const alert = screen.getByText(words);
            // Longer than the sheet needs to close and to give the focus back.
            await new Promise((resolve) => setTimeout(resolve, 600));
            const { top, bottom } = alert.getBoundingClientRect();
            expect(top).toBeGreaterThanOrEqual(0);
            expect(bottom).toBeLessThanOrEqual(window.innerHeight);
            expectFits(360);

            if (words === over) {
                expect(extend()).toHaveLength(4);
                expect(
                    screen.getByText('Paper 5').closest('section'),
                ).toHaveTextContent('Dr. Number 5');

                return;
            }

            // Choosing anew: from the new end, to the share as it is now.
            await userEvent.click(extend().at(-1)!);
            const again = within(await screen.findByRole('dialog'));
            expect(again.getByText(/30\/12\/2026/)).toBeInTheDocument();
            await userEvent.click(
                again.getByRole('radio', { name: '30 days' }),
            );
            await userEvent.click(
                again.getByRole('button', { name: 'Extend' }),
            );
            expect(post.mock.lastCall?.[0]).toBe('/extend/new');
        },
    );
});

// The buttons stand far below the top of a phone, and a send keeps the scroll place.
describe('the answer on My shares, 360 px wide', () => {
    const [row] = shares.full.props.live;
    const live = [1, 2, 3, 4, 5].map((number) => ({
        ...row,
        doctorName: `Dr. Number ${number}`,
        stopAllUrl: `/stop-all/${number}`,
        papers: [
            {
                ...row.papers[0],
                stopUrl: `/stop/${number}`,
                extendUrl: `/extend/${number}`,
            },
        ],
    }));
    const answered = {
        component: 'patient/vault/shares',
        props: { errors: {} },
    } as never;
    const inView = async (words: string) => {
        // Longer than a sheet needs to close and to give the focus back.
        await new Promise((resolve) => setTimeout(resolve, 600));
        const { top, bottom } = screen.getByText(words).getBoundingClientRect();
        expect(top).toBeGreaterThanOrEqual(0);
        expect(bottom).toBeLessThanOrEqual(window.innerHeight);
    };

    beforeEach(async () => {
        await page.viewport(360, 800);
        post.mockReset();
        visit.mockReset();
    });
    afterEach(() => vi.unstubAllGlobals());

    it('to a stop and to a later end is on the screen', async () => {
        await renderKitPage(
            <VaultShares {...shares.full.props} live={live} />,
            {
                props: shared(),
            },
        );
        await userEvent.click(
            screen.getAllByRole('button', { name: 'Stop sharing' }).at(-1)!,
        );
        expect(window.scrollY).toBeGreaterThan(600);
        act(() => {
            visit.mock.lastCall![1]?.onSuccess?.(answered);
            visit.mock.lastCall![1]?.onFinish?.({} as never);
        });
        await inView('The sharing has stopped.');

        await userEvent.click(
            screen.getAllByRole('button', { name: 'Extend' }).at(-1)!,
        );
        const sheet = within(await screen.findByRole('dialog'));
        await userEvent.click(sheet.getByRole('radio', { name: '7 days' }));
        await userEvent.click(sheet.getByRole('button', { name: 'Extend' }));
        act(() => {
            post.mock.lastCall![2]?.onSuccess?.(answered);
            post.mock.lastCall![2]?.onFinish?.({} as never);
        });
        await inView('The share has a new end.');
    });

    it('to sharing is on the screen, with the heading of the page', async () => {
        let open: () => void = () => undefined;
        const Opened = () => {
            const [isShared, setShared] = useState(false);
            open = () => setShared(true);

            return isShared ? (
                <VaultShares {...shares.full.props} live={live} />
            ) : (
                <VaultShareNew {...shareNew.full.props} />
            );
        };
        vi.stubGlobal('fetch', () =>
            Promise.resolve(
                new Response(JSON.stringify(doctorsFound), {
                    headers: { 'Content-Type': 'application/json' },
                }),
            ),
        );
        await renderKitPage(<Opened />, { props: shared() });
        await userEvent.fill(
            screen.getByLabelText(/Name of the doctor/),
            'Anwar',
        );
        await userEvent.click(
            await screen.findByRole('button', { name: /SAMPLE-1001/ }),
        );
        await userEvent.click(screen.getByRole('radio', { name: '7 days' }));
        await userEvent.click(
            screen.getByRole('button', { name: 'Look over and share' }),
        );
        await userEvent.click(
            await screen.findByRole('button', { name: 'Yes, share' }),
        );
        act(() => {
            open();
        });
        window.scrollTo(0, 637);
        act(() => {
            post.mock.lastCall![2]?.onSuccess?.(answered);
            post.mock.lastCall![2]?.onFinish?.({} as never);
        });
        await inView('The papers are shared.');
        expect(window.scrollY).toBeLessThan(200);
    });
});

describe('adding a paper', () => {
    const { rules } = add.props;
    const fetched = vi.fn<typeof fetch>();
    const realFetch = window.fetch.bind(window);

    beforeEach(async () => {
        await page.viewport(360, 800);
        post.mockReset();
        fetched.mockReset();
        // Only the upload is played; the files of the PDF engine come from the dev server.
        vi.stubGlobal('fetch', ((url, init) =>
            typeof url === 'string' && url.startsWith('/app/')
                ? fetched(url, init)
                : realFetch(url, init)) as typeof fetch);
    });
    afterEach(() => vi.unstubAllGlobals());

    const answer = (body: object, status = 200) =>
        Promise.resolve(
            new Response(JSON.stringify(body), {
                status,
                headers: { 'Content-Type': 'application/json' },
            }),
        );

    /** A photo as a phone takes it: 12 megapixels of noise, which no JPEG can press well. */
    async function largePhoto(): Promise<File> {
        const canvas = new OffscreenCanvas(3000, 4000);
        const context = canvas.getContext('2d')!;
        const noise = context.createImageData(3000, 4000);
        const words = new Uint32Array(noise.data.buffer);
        let seed = 7;

        for (let index = 0; index < words.length; index++) {
            seed = (seed * 1_103_515_245 + 12_345) & 0x7fffffff;
            words[index] = 0xff000000 | (seed >> 4);
        }

        context.putImageData(noise, 0, 0);

        for (const quality of [1, 0.99, 0.98, 0.97, 0.96, 0.95]) {
            const blob = await canvas.convertToBlob({
                type: 'image/jpeg',
                quality,
            });

            if (blob.size <= 19 * 1024 * 1024) {
                return new File([blob], 'IMG_2031.jpg', { type: blob.type });
            }
        }

        throw new Error('the test photo is larger than the page takes');
    }

    const pdf = (pages: number) =>
        new File([buildPdf({ pages: Array(pages).fill(BLACK_BOX) })], 'r.pdf', {
            type: 'application/pdf',
        });
    const fixture = async (url: string) =>
        new File([await (await realFetch(url)).blob()], 'r.pdf', {
            type: 'application/pdf',
        });

    /** Somebody new for every test: the page remembers a save without an answer. */
    let person = 0;
    beforeEach(() => {
        person++;
    });

    async function open(locale: 'bn' | 'en' = 'en', largeText = false) {
        return await renderKitPage(
            <VaultAdd {...add.props} personName={personName} />,
            {
                locale,
                largeText,
                props: {
                    ...shared(),
                    auth: {
                        user: { id: `adds-${person}`, name: personName },
                        permissions: [],
                    },
                },
            },
        );
    }
    function pick(...files: File[]) {
        const input =
            document.querySelector<HTMLInputElement>('input[type=file]')!;
        const list = new DataTransfer();
        files.forEach((file) => list.items.add(file));
        input.files = list.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }
    const slow = { timeout: 40_000 };
    const picture = () => screen.findByRole<HTMLImageElement>('img', {}, slow);
    async function fill() {
        await userEvent.type(
            screen.getByLabelText(/Name of the paper/),
            'Blood test',
        );
        await userEvent.selectOptions(
            screen.getByLabelText(/Kind of paper/),
            'Report',
        );
        await userEvent.type(
            screen.getByLabelText(/Date on the paper/),
            '01/12/2026',
        );
    }

    async function fillBangla() {
        await userEvent.type(screen.getByLabelText(/কাগজের নাম/), 'রক্ত পরীক্ষা');
        await userEvent.selectOptions(
            screen.getByLabelText(/কাগজের ধরন/),
            'report',
        );
        await userEvent.type(screen.getByLabelText(/কাগজের তারিখ/), '01/12/2026');
    }

    it('a large photo ends under the target, keeps its shape and fits the phone', async () => {
        const photo = await largePhoto();
        expect(photo.size).toBeGreaterThan(10 * 1024 * 1024);
        await open('bn', true);
        pick(photo);
        const shown = await picture();
        await expect.poll(() => shown.naturalWidth).toBeGreaterThan(0);

        const kept = await (await realFetch(shown.src)).blob();
        expect(kept.type).toBe('image/jpeg');
        expect(kept.size).toBeLessThanOrEqual(rules.targetBytes);
        expect(
            Math.max(shown.naturalWidth, shown.naturalHeight),
        ).toBeGreaterThanOrEqual(rules.minEdgePx);
        expect(shown.naturalWidth / shown.naturalHeight).toBeCloseTo(0.75, 2);
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot('add-look-360-bn.png', 360, 'wp-18');
        expect(fetched).not.toHaveBeenCalled();
    });

    it('a PDF of three pages gives three pictures', async () => {
        await open();
        pick(pdf(3));
        const seen: string[] = [];

        for (const number of [1, 2, 3]) {
            const shown = await picture();
            await expect.poll(() => shown.naturalWidth).toBe(1500);
            expect(screen.getByText(`Page ${number} of 3`)).toBeInTheDocument();
            seen.push(shown.src);

            if (number < 3) {
                await userEvent.click(
                    screen.getByRole('button', { name: 'Next page' }),
                );
            }
        }

        expect(new Set(seen).size).toBe(3);
        expect(fetched).not.toHaveBeenCalled();
    });

    it.each([
        ['a scan', scan],
        ['a Bangla PDF', bangla],
    ])('shows %s', async (_name, url) => {
        await open();
        pick(await fixture(url));
        const shown = await picture();

        await expect.poll(() => shown.naturalWidth).toBeGreaterThan(0);
    });

    it.each([
        ['locked', () => fixture(locked), 'locked with a password'],
        [
            'of 25 pages',
            () => Promise.resolve(pdf(25)),
            'One paper can have at most 20',
        ],
        [
            'that is damaged',
            () =>
                Promise.resolve(
                    new File(['%PDF-1.7 no'], 'r.pdf', {
                        type: 'application/pdf',
                    }),
                ),
            'cannot be opened',
        ],
    ])('refuses a PDF %s with words', async (_name, file, words) => {
        await open();
        pick(await file());
        const alert = await screen.findByRole('alert', {}, slow);

        expect(alert).toHaveTextContent('This PDF was not added');
        expect(alert).toHaveTextContent(words);
        expect(screen.queryByRole('img')).toBeNull();
    });

    it('says when this phone cannot open a photo', async () => {
        await open();
        pick(new File(['not a photo'], 'IMG_1.heic', { type: 'image/heic' }));
        const alert = await screen.findByRole('alert', {}, slow);

        expect(alert).toHaveTextContent('IMG_1.heic was not added');
        expect(alert).toHaveTextContent('This phone cannot open this photo.');
    });

    it('sends a page that broke off again, and only that one', async () => {
        let tries = 0;
        fetched.mockImplementation((url, init) => {
            if (url === add.props.openUrl) {
                return answer(uploadOpened);
            }

            const body = init?.body as FormData;
            const number = Number(body.get('page_no'));

            return number === 2 && ++tries === 1
                ? Promise.reject(new TypeError('Failed to fetch'))
                : answer({ page: number, kept: true });
        });
        await open();
        pick(pdf(3));
        await picture();
        await fill();
        await userEvent.click(
            screen.getByRole('button', { name: 'Confirm and upload' }),
        );
        await expect.poll(() => post.mock.calls.length, slow).toBe(1);

        const numbers = fetched.mock.calls
            .map(([, init]) => init?.body)
            .filter((body): body is FormData => body instanceof FormData)
            .map((body) => body.get('page_no'));
        // The last one is the PDF itself.
        expect(numbers).toEqual(['1', '2', '2', '3', null]);
        expect(post.mock.lastCall?.[1]).toMatchObject({ upload_id: 'up1' });
    });

    it('an original PDF that did not arrive: said before the paper is made, in view, with two ways on', async () => {
        fetched.mockImplementation((url) =>
            url === uploadOpened.originalUrl
                ? answer({ message: 'Too many.' }, 429)
                : answer(
                      url === add.props.openUrl
                          ? uploadOpened
                          : { page: 1, kept: true },
                  ),
        );
        await open('bn', true);
        pick(pdf(1));
        await picture();
        await fillBangla();
        await userEvent.click(
            screen.getByRole('button', { name: 'নিশ্চিত করে আপলোড করুন' }),
        );
        const alert = await screen.findByRole('alert', {}, slow);

        expect(alert).toHaveTextContent('সব পাতা পৌঁছেছে।');
        await expect
            .poll(() => {
                const { top, bottom } = alert.getBoundingClientRect();

                return top >= 0 && bottom <= window.innerHeight;
            })
            .toBe(true);
        expect(post).not.toHaveBeenCalled();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot('add-original-360-bn.png', 360, 'wp-18');
        await userEvent.click(
            screen.getByRole('button', { name: 'মূল PDF ছাড়াই সেভ করুন' }),
        );
        await expect.poll(() => post.mock.calls.length).toBe(1);
    });

    it('a save without an answer: locked, in view, the same after a way back, and nothing is given up', async () => {
        fetched.mockImplementation((url) =>
            answer(
                url === add.props.openUrl
                    ? uploadOpened
                    : { page: 1, kept: true },
            ),
        );
        const view = await open('bn', true);
        pick(pdf(1));
        await picture();
        await fillBangla();
        await userEvent.click(
            screen.getByRole('button', { name: 'নিশ্চিত করে আপলোড করুন' }),
        );
        await expect.poll(() => post.mock.calls.length, slow).toBe(1);
        const first = post.mock.lastCall!;
        act(() => {
            void first[2]?.onNetworkError?.(new Error('offline'));
            first[2]?.onFinish?.({} as never);
        });

        const inView = (element: HTMLElement) => {
            const { top, bottom } = element.getBoundingClientRect();

            return top >= 0 && bottom <= window.innerHeight;
        };
        const expectLocked = async () => {
            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent(
                'কাগজটি সেভ হয়েছে কি না, এখনো জানা যায়নি',
            );
            await expect.poll(() => inView(alert)).toBe(true);
            expect(screen.getByLabelText(/কাগজের নাম/)).toBeDisabled();
            expect(document.querySelector('input[type=file]')).toBeNull();
        };
        await expectLocked();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot('add-locked-360-bn.png', 360, 'wp-18');

        fetched.mockClear();
        view.unmount();
        await open('bn', true);
        await expectLocked();
        const shown = await picture();
        await expect.poll(() => shown.naturalWidth).toBe(1500);
        await userEvent.click(
            screen.getByRole('button', { name: 'আবার চেষ্টা করুন' }),
        );
        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.lastCall?.slice(0, 2)).toEqual(first.slice(0, 2));
        expect(fetched).not.toHaveBeenCalled();
    });
});
