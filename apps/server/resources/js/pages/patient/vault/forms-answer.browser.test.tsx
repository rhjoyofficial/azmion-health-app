// A form with wrong fields always answers (walk of 26 Dec, M4): on a small phone the first wrong field can stand a screen above
// the button, and a screen reader heard nothing. Real scrolling and real links, so in a real browser.
import { screen, within } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { w } from '@/kit/test/lang-words';
import { vaultPageStates } from '@/kit/test/vault-pages';
import VaultAdd from './add';
import VaultShareNew from './share-new';

const share = vaultPageStates['patient/vault/share-new'].full.props;
const sevenPapers = {
    ...share,
    chosen: null,
    items: {
        ...share.items,
        data: Array.from({ length: 7 }, (_, index) => ({
            ...share.items.data[0],
            id: `i${index}`,
            title: `Paper ${index}`,
        })),
    },
};

/** The box with every problem: it has the focus, and all of it is in sight under the bar of the page. */
async function expectAnswer(problems: string[]) {
    const box = await screen.findByRole('alert');
    expect(box).toHaveFocus();
    expect(
        within(box)
            .getAllByRole('link')
            .map((link) => link.textContent),
    ).toEqual(problems);

    const { top, bottom } = box.getBoundingClientRect();
    const bar = document.querySelector('header')!.getBoundingClientRect();
    expect(top).toBeGreaterThanOrEqual(bar.bottom);
    expect(bottom).toBeLessThanOrEqual(window.innerHeight);

    return box;
}
/** Where a line leads: the field and its label stand under the fixed head of the page, not behind it (second walk, N3). */
async function follow(box: HTMLElement, words: string) {
    await userEvent.click(within(box).getByRole('link', { name: words }));
    const field = document.activeElement as HTMLInputElement;
    const bar = document.querySelector('header')!.getBoundingClientRect();

    for (const part of [field, ...(field.labels ?? [])]) {
        expect(part.getBoundingClientRect().top).toBeGreaterThanOrEqual(
            bar.bottom,
        );
    }
}

afterEach(() => {
    vi.restoreAllMocks();
    window.history.replaceState(null, '', window.location.pathname);
});

describe.each([360, 1280])('a form with wrong fields, %i px', (width) => {
    beforeEach(() => page.viewport(width, 640));

    const papers = w('en', 'vault_pages.share.papers_missing');
    const doctor = w('en', 'vault_pages.share.doctor_missing');
    const end = w('en', 'vault_pages.end.missing');

    it('sharing: every line leads to its field, "at least one paper" too', async () => {
        await renderKitPage(<VaultShareNew {...sevenPapers} />);
        const button = screen.getByRole('button', {
            name: w('en', 'vault_pages.share.next'),
        });
        await userEvent.click(button);
        const box = await expectAnswer([papers, doctor, end]);

        await follow(box, papers);
        expect(screen.getAllByRole('checkbox')[0]).toHaveFocus();
        await follow(box, doctor);
        expect(screen.getByRole('searchbox')).toHaveFocus();
        await follow(box, end);
        await userEvent.tab();
        expect(screen.getAllByRole('radio')[0]).toHaveFocus();

        // Pressed again with the same problems: the same answer again.
        await userEvent.click(button);
        await expectAnswer([papers, doctor, end]);

        await userEvent.click(
            screen.getByRole('radio', {
                name: w('en', 'vault_pages.end.own_day'),
            }),
        );
        await userEvent.click(button);
        const day = w('en', 'vault_pages.end.day_missing');
        await follow(await expectAnswer([papers, doctor, day]), day);
        expect(
            screen.getByLabelText(new RegExp(w('en', 'vault_pages.end.day'))),
        ).toHaveFocus();
    });

    it('adding a paper: every line leads to its field', async () => {
        await renderKitPage(
            <VaultAdd {...vaultPageStates['patient/vault/add'].full.props} />,
        );
        const canvas = document.createElement('canvas');
        canvas.width = 1000;
        canvas.height = 1400;
        canvas.getContext('2d')!.fillRect(100, 100, 400, 200);
        const blob = await new Promise<Blob | null>((done) => {
            canvas.toBlob(done, 'image/jpeg');
        });
        const files = new DataTransfer();
        files.items.add(new File([blob!], 'a.jpg', { type: 'image/jpeg' }));
        const input =
            document.querySelector<HTMLInputElement>('input[type="file"]')!;
        input.files = files.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));

        const button = await screen.findByRole(
            'button',
            { name: w('en', 'vault_pages.add.confirm') },
            { timeout: 20_000 },
        );
        await userEvent.click(button);
        const title = w('en', 'vault_pages.field.title_missing');
        const kind = w('en', 'vault_pages.field.kind_missing');
        const date = w('en', 'vault_pages.field.date_missing');
        const box = await expectAnswer([title, kind, date]);

        await follow(box, title);
        expect(screen.getByLabelText(/Name of the paper/)).toHaveFocus();
        await follow(box, kind);
        expect(screen.getByLabelText(/Kind of paper/)).toHaveFocus();
        await follow(box, date);
        expect(screen.getByLabelText(/Date on the paper/)).toHaveFocus();
    });
});
