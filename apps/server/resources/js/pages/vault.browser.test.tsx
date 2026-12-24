// plan-WP-18, group F: the patient pages of the health records in a real browser (Chromium), as an old
// person on a small cheap phone sees them: 360 px wide, in Bangla with large text (130 %) and in
// English, with long names. Nothing may reach past the right edge, and axe runs with the contrast
// rule on real colours in Light and Night. Then the parts only a browser can prove: real pictures
// that open, stay open and get fresh links after 6 minutes.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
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
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { doctorsFound, vaultPageStates } from '@/kit/test/vault-pages';
import type { SignedPage, VaultItemPageProps } from '@/types/vault-pages';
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
    { name: 'item', render: paper(item.full.props) },
    { name: 'item-empty', render: paper(item.empty.props) },
    { name: 'item-family-adult', render: paper(item.familyAdult.props) },
    { name: 'item-hidden', render: paper(item.hidden.props) },
    { name: 'item-same', render: paper(item.looksTheSame.props) },
    { name: 'item-not-kept', render: paper(item.originalNotKept.props) },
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
        expect(question).toHaveTextContent(/পর্যন্ত খুলতে পারবেন/);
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
