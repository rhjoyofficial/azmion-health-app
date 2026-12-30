// The papers beside a call (plan-WP-16 decision 19): what was sent is listed, a picture is fetched only when somebody opens it, and what
// did not go can be sent again without the pages that went.
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { PdfPagesRefused } from '@/lib/pdf-pages';
import { PhotoRefused } from '@/pages/patient/vault/parts/prepare';
import type { CallPaper, CallPapers as Papers } from '@/types/calls-pages';
import { CallPapers } from './papers';

const requestJson = vi.hoisted(() => vi.fn());
const preparePhoto = vi.hoisted(() => vi.fn());
const preparePdf = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
vi.mock('@/pages/patient/vault/parts/prepare', async (importOriginal) => ({
    ...(await importOriginal<
        typeof import('@/pages/patient/vault/parts/prepare')
    >()),
    preparePhoto,
    preparePdf,
}));

const URL = '/app/people/p1/consults/c1/call/papers';

const paper = (id: string, over: Partial<CallPaper> = {}): CallPaper => ({
    id,
    title: `Paper ${id} of the video consult`,
    name: 'Rahima Begum',
    sentAt: '2027-01-15T07:05:00Z',
    kind: 'image',
    url: `/app/calls/papers/f${id}?signature=s`,
    ...over,
});

const no = (over: Record<string, unknown> = {}) => ({
    ok: false,
    status: 0,
    errors: {},
    code: null,
    message: null,
    ...over,
});

let papers: CallPaper[];
let isOpen: boolean;
let answerToSend: (number: number) => unknown;
let sent: Blob[];

const page = (words: string) => new Blob([words], { type: 'image/jpeg' });
const file = (type = 'image/jpeg', name = 'report.jpg') =>
    new File(['bytes'], name, { type });
const field = () => screen.findByLabelText<HTMLInputElement>('Send a paper');
const pick = async (chosen: File) =>
    fireEvent.change(await field(), { target: { files: [chosen] } });

beforeEach(() => {
    vi.clearAllMocks();
    papers = [paper('1'), paper('2', { name: null })];
    isOpen = true;
    sent = [];
    answerToSend = (number) => {
        const mine = paper(`n${number}`);
        papers = [...papers, mine];

        return { ok: true, status: 201, data: mine };
    };
    preparePhoto.mockResolvedValue(page('small'));
    requestJson.mockImplementation(
        async (_url: string, options?: { method?: string; body?: unknown }) => {
            if (options?.method === 'GET') {
                return {
                    ok: true,
                    status: 200,
                    data: { papers, isOpen } satisfies Papers,
                };
            }
            const { body } = options as { body: FormData };
            const picture = body.get('file') as Blob;
            sent.push(picture);

            return answerToSend(sent.length);
        },
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the papers, %s',
    (_name, { locale, theme }) => {
        it('axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<CallPapers url={URL} news={0} />, {
                locale,
            });
            await waitFor(() =>
                expect(screen.getAllByRole('listitem')).toHaveLength(2),
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('reading', () => {
    it('lists the papers and fetches no picture before somebody opens one', async () => {
        const user = userEvent.setup();
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        const rows = await screen.findAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('Paper 1 of the video consult');
        expect(rows[0]).toHaveTextContent('Rahima Begum');
        expect(document.querySelector('img')).toBeNull();

        await user.click(within(rows[0]).getByRole('button'));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('img')).toHaveAttribute(
            'src',
            '/app/calls/papers/f1?signature=s',
        );
    });

    it('keeps the line of a paper that was removed, with nothing to open', async () => {
        papers = [
            paper('1', { title: 'This paper is no longer shown', url: null }),
        ];
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        const row = await screen.findByRole('listitem');

        expect(row).toHaveTextContent('This paper is no longer shown');
        expect(row).toHaveTextContent('Rahima Begum');
        expect(within(row).queryByRole('button')).toBeNull();
    });

    it('says so when the picture does not come', async () => {
        const user = userEvent.setup();
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        await user.click(
            within((await screen.findAllByRole('listitem'))[0]).getByRole(
                'button',
            ),
        );
        fireEvent.error(
            within(await screen.findByRole('dialog')).getByRole('img'),
        );

        expect(
            await screen.findByText(
                'This paper cannot be opened just now. Close it and try again.',
            ),
        ).toBeVisible();
    });

    it('asks again when the live line says so', async () => {
        const { rerender } = renderKit(<CallPapers url={URL} news={0} />, {
            locale: 'en',
        });
        await waitFor(() =>
            expect(screen.getAllByRole('listitem')).toHaveLength(2),
        );
        papers = [...papers, paper('3')];
        rerender(<CallPapers url={URL} news={1} />);

        await waitFor(() =>
            expect(screen.getAllByRole('listitem')).toHaveLength(3),
        );
    });

    it('says when there are none, and has no field when nothing may be sent', async () => {
        papers = [];
        isOpen = false;
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });

        expect(await screen.findByText('No papers yet.')).toBeVisible();
        expect(screen.queryByLabelText('Send a paper')).toBeNull();
    });
});

describe('sending', () => {
    it('makes a photo small, sends it without its name, and shows it', async () => {
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        await pick(file('image/jpeg', 'hiv-report.jpg'));
        await waitFor(() =>
            expect(screen.getAllByRole('listitem')).toHaveLength(3),
        );

        expect(sent).toHaveLength(1);
        expect((sent[0] as File).name).not.toContain('hiv');
    });

    it('sends each page of a PDF as a picture, and only the rest after a break', async () => {
        const user = userEvent.setup();
        preparePdf.mockResolvedValue([page('a'), page('bb'), page('ccc')]);
        const works = answerToSend;
        answerToSend = (number) => (number === 2 ? no() : works(number));
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        await pick(file('application/pdf', 'lab.pdf'));
        expect(
            await screen.findByText('Not everything was sent.', {
                exact: false,
            }),
        ).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Try again' }));
        await waitFor(() => expect(sent).toHaveLength(4));

        expect(sent.map(({ size }) => size)).toEqual([1, 2, 2, 3]);
        await waitFor(() =>
            expect(
                screen.queryByRole('button', { name: 'Try again' }),
            ).toBeNull(),
        );
    });

    it('says why a file is not taken, and sends nothing', async () => {
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        preparePhoto.mockRejectedValue(new PhotoRefused('too_small'));
        await pick(file());
        expect(
            await screen.findByText('This picture is too small to read.', {
                exact: false,
            }),
        ).toBeVisible();
        preparePdf.mockRejectedValue(
            new PdfPagesRefused('too_many_pages', { max: 10 }),
        );
        await pick(file('application/pdf', 'lab.pdf'));
        expect(
            await screen.findByText('One paper can have at most 10.', {
                exact: false,
            }),
        ).toBeVisible();

        expect(sent).toHaveLength(0);
    });

    it('gives the words of the server, and no second try for a picture it does not take', async () => {
        answerToSend = () =>
            no({
                status: 422,
                code: 'image_unreadable',
                errors: { file: 'This picture cannot be read.' },
            });
        renderKit(<CallPapers url={URL} news={0} />, { locale: 'en' });
        await pick(file());

        expect(
            await screen.findByText('This picture cannot be read.', {
                exact: false,
            }),
        ).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull();
    });
});
