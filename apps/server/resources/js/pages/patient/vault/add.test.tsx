// PA-55 and PA-56, adding a paper (plan-WP-18 decisions 7 to 11): nothing leaves the phone before
// "Confirm and upload", every page is seen first, and a broken line loses nothing.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { uploadOpened, vaultPageStates } from '@/kit/test/vault-pages';
import { PdfPagesRefused } from '@/lib/pdf-pages';
import VaultAdd from './add';
import { PhotoRefused, preparePdf, preparePhoto } from './parts/prepare';

vi.mock('./parts/prepare', async (importOriginal) => ({
    ...(await importOriginal<typeof import('./parts/prepare')>()),
    preparePhoto: vi.fn(),
    preparePdf: vi.fn(),
}));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const readPhoto = vi.mocked(preparePhoto);
const readPdf = vi.mocked(preparePdf);
const props = vaultPageStates['patient/vault/add'].full.props;
const vault = '/app/people/p1/vault';
const fetchMock = vi.fn<typeof fetch>();

const json = (body: object, status = 200) =>
    Promise.resolve(
        new Response(JSON.stringify(body), {
            status,
            headers: { 'Content-Type': 'application/json' },
        }),
    );
const photo = (name: string, size = 3 * 1024 * 1024) =>
    new File([new Uint8Array(size)], name, { type: 'image/jpeg' });
const pdf = (size = 5) =>
    new File([new Uint8Array(size)], 'report.pdf', { type: 'application/pdf' });
const ready = (name: string) => new Blob([name], { type: 'image/jpeg' });

/** Picks files with the button of this name, as the file window of the phone gives them. */
async function pick(button: string, ...files: File[]) {
    const input = screen
        .getByRole('button', { name: button })
        .parentElement!.querySelectorAll<HTMLInputElement>('input[type=file]');
    const own = [...input].find(
        (one) =>
            one.previousElementSibling ===
            screen.getByRole('button', { name: button }),
    )!;
    await userEvent.upload(own, files, { applyAccept: false });
}
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));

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
const sent = () =>
    fetchMock.mock.calls.map(
        ([url, init]) =>
            `${init?.method} ${(url as string).slice(vault.length)}`,
    );

/** The addresses of pictures whose memory is free again. */
let givenBack: string[] = [];

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    readPhoto.mockReset().mockImplementation(async ({ name }) => ready(name));
    readPdf.mockReset();
    fetchMock.mockReset().mockImplementation((url, init) =>
        json(
            url === props.openUrl
                ? uploadOpened
                : {
                      page: Number((init?.body as FormData)?.get?.('page_no')),
                      kept: true,
                  },
        ),
    );
    vi.stubGlobal('fetch', fetchMock);
    let made = 0;
    vi.spyOn(URL, 'createObjectURL').mockImplementation(() => `blob:${++made}`);
    givenBack = [];
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation((address) => {
        givenBack.push(address);
    });
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-24T06:00:00Z'),
    });
    signedIn({}, `${vault}/add`);
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe.each(looks)('adding a paper, %s, %s', (locale, theme) => {
    it('has no axe violation: before and after the pick', async () => {
        wear(theme);
        const { container } = renderKit(<VaultAdd {...props} />, { locale });
        await expectNoAxeViolations(container);

        await userEvent.upload(
            container.querySelector<HTMLInputElement>('input[type=file]')!,
            [photo('a.jpg'), photo('b.jpg')],
        );
        await screen.findByRole('img');
        await expectNoAxeViolations(container);
    });
});

describe('before anything is sent', () => {
    it('says whose records it goes into, and the limits', () => {
        renderKit(<VaultAdd {...props} />);

        expect(
            screen.getByText(
                'This goes into the health records of Rahima Begum.',
            ),
        ).toBeInTheDocument();
        expect(screen.getByText(/each up to 20 MB/)).toHaveTextContent(
            'up to 20 pages. Nothing is sent before you confirm.',
        );
    });

    it('shows every photo as it will be sent, with the size before and after', async () => {
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', photo('a.jpg'), photo('b.jpg'));

        expect(
            await screen.findByRole('img', {
                name: 'Page 1 as it will be sent',
            }),
        ).toHaveAttribute('src', 'blob:1');
        expect(
            screen.getByRole('heading', {
                name: 'Look at it before you send it',
            }),
        ).toHaveFocus();
        expect(
            screen.getByText('Size before: 6.0 MB. Size after: 1 KB.'),
        ).toBeInTheDocument();
        await press('Next page');
        expect(
            screen.getByRole('img', { name: 'Page 2 as it will be sent' }),
        ).toHaveAttribute('src', 'blob:2');
        // A phone holds one picture, not twenty.
        expect(screen.getAllByRole('img')).toHaveLength(1);
        expect(givenBack).toEqual(['blob:1']);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('adds, takes again and removes a page', async () => {
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', photo('a.jpg'));
        await screen.findByRole('img');
        expect(
            screen.queryByRole('button', { name: 'Remove this page' }),
        ).not.toBeInTheDocument();
        await pick('Add another photo', photo('b.jpg'));
        expect(await screen.findByText('Page 2 of 2')).toBeInTheDocument();
        await pick('Take this page again', photo('better.jpg'));
        await waitFor(() => expect(readPhoto).toHaveBeenCalledTimes(3));
        expect(await screen.findByText('Page 2 of 2')).toBeInTheDocument();
        await press('Previous page');
        await press('Remove this page');
        expect(screen.getByText('Page 1 of 1')).toBeInTheDocument();

        await fill();
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalled());
        const body = fetchMock.mock.calls[1][1]?.body as FormData;
        expect(await (body.get('file') as File).text()).toBe('better.jpg');
    });

    it('adds nothing of a pick with a photo that cannot be opened, and names it', async () => {
        readPhoto.mockImplementation(async ({ name }) => {
            if (name === 'b.heic') {
                throw new PhotoRefused('unreadable');
            }

            return ready(name);
        });
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', photo('a.jpg'), photo('b.heic'));

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('b.heic was not added');
        expect(alert).toHaveTextContent('take a screenshot of it');
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Choose photos or a PDF' }),
        ).toBeInTheDocument();
    });

    it('takes no more pages than one paper can have, and a PDF only by itself', async () => {
        renderKit(
            <VaultAdd {...props} rules={{ ...props.rules, maxPages: 1 }} />,
        );
        await pick('Choose photos or a PDF', photo('a.jpg'), photo('b.jpg'));
        expect(screen.getByRole('alert')).toHaveTextContent(
            'One paper can have at most 1 pages.',
        );
        await pick('Choose photos or a PDF', photo('a.jpg'), pdf());
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Choose one PDF by itself, or photos only.',
        );
        expect(readPhoto).not.toHaveBeenCalled();
    });

    it('counts the pages of a PDF while it reads, and can be stopped', async () => {
        let heard: (page: number, pages: number) => void = () => undefined;
        let stopped: AbortSignal | undefined;
        readPdf.mockImplementation((_file, _rules, signal, onPage) => {
            heard = onPage;
            stopped = signal;

            return new Promise((_resolve, reject) =>
                signal.addEventListener('abort', () =>
                    reject(signal.reason as Error),
                ),
            );
        });
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', pdf());
        expect(screen.getByText('Opening the PDF')).toHaveRole('status');
        act(() => heard(1, 3));
        expect(screen.getByText('Getting page 2 of 3 ready')).toHaveRole(
            'status',
        );
        await press('Stop');

        expect(stopped?.aborted).toBe(true);
        expect(
            screen.getByRole('button', { name: 'Choose photos or a PDF' }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('refuses a PDF whole, in the words of its reason', async () => {
        readPdf.mockRejectedValue(
            new PdfPagesRefused('too_many_pages', { max: 20 }),
        );
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', pdf());

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('This PDF was not added');
        expect(alert).toHaveTextContent('One paper can have at most 20.');
    });

    it('stops reading when the person leaves the page', async () => {
        let signal: AbortSignal | undefined;
        readPdf.mockImplementation((_file, _rules, given) => {
            signal = given;

            return new Promise(() => undefined);
        });
        const { unmount } = renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', pdf());
        unmount();

        expect(signal?.aborted).toBe(true);
    });

    it('sends nothing on Cancel, and nothing while a field is missing', async () => {
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', photo('a.jpg'));
        await screen.findByRole('img');
        await press('Confirm and upload');
        expect(
            screen.getByText('Write a name for the paper.'),
        ).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Cancel' })).toHaveAttribute(
            'href',
            vault,
        );
        // Not followed here: the visit itself is Inertia's.
        document.addEventListener('click', (event) => event.preventDefault(), {
            capture: true,
            once: true,
        });
        await userEvent.click(screen.getByRole('link', { name: 'Cancel' }));

        expect(fetchMock).not.toHaveBeenCalled();
        expect(post).not.toHaveBeenCalled();
    });
});

describe('after Confirm', () => {
    async function readyToSend(...files: File[]) {
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', ...files);
        await screen.findByRole('img');
        await fill();
    }

    it('sends the pages, then makes the paper', async () => {
        await readyToSend(photo('a.jpg'), photo('b.jpg'));
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalled());

        expect(sent()).toEqual([
            'POST /uploads',
            'POST /uploads/up1/pages',
            'POST /uploads/up1/pages',
        ]);
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            `${vault}/items`,
            {
                upload_id: 'up1',
                title: 'Blood test',
                kind: 'report',
                occurred_on: '2026-12-01',
            },
        ]);
        expect(
            screen.queryByRole('button', { name: 'Confirm and upload' }),
        ).not.toBeInTheDocument();
    });

    it('sends the PDF itself too, but not one that is too large to be kept, and says so before', async () => {
        readPdf.mockResolvedValue([ready('1')]);
        await readyToSend(pdf());
        expect(
            screen.queryByText('The PDF itself will not be kept'),
        ).not.toBeInTheDocument();
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(sent().at(-1)).toBe('POST /uploads/up1/original');
    });

    it('says before Confirm that a large PDF is not kept, and does not send it', async () => {
        readPdf.mockResolvedValue([ready('1')]);
        await readyToSend(pdf(11 * 1024 * 1024));
        expect(
            screen.getByText('The PDF itself will not be kept'),
        ).toBeInTheDocument();
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(sent()).not.toContain('POST /uploads/up1/original');
    });

    it('shows the page that was refused, and sends only its new picture', async () => {
        const refusal = {
            code: 'image_too_small',
            detail: 'This picture is too small to read.',
        };
        await readyToSend(photo('a.jpg'), photo('b.jpg'));
        fetchMock
            .mockImplementationOnce(() => json(uploadOpened))
            .mockImplementationOnce(() => json({ page: 1 }))
            .mockImplementationOnce(() => json(refusal, 422));
        await press('Confirm and upload');

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Page 2 was not taken');
        expect(alert).toHaveTextContent('This picture is too small to read.');
        expect(screen.getByText('Page 2 of 2')).toBeInTheDocument();

        fetchMock.mockClear();
        await pick('Take this page again', photo('better.jpg'));
        await waitFor(() =>
            expect(screen.queryByRole('alert')).not.toBeInTheDocument(),
        );
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(sent()).toEqual(['POST /uploads/up1/pages']);
    });

    it('says when it could not start, keeps everything, and gives an open upload up on Stop', async () => {
        await readyToSend(photo('a.jpg'));
        fetchMock.mockRejectedValueOnce(new TypeError('offline'));
        await press('Confirm and upload');

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('The paper is not added yet');
        expect(alert).toHaveTextContent('The connection broke off.');
        expect(screen.getByLabelText(/Name of the paper/)).toHaveValue(
            'Blood test',
        );

        fetchMock.mockClear();
        fetchMock
            .mockImplementationOnce(() => json(uploadOpened))
            .mockImplementationOnce(() => new Promise(() => undefined));
        await press('Confirm and upload');
        expect(await screen.findByText('Sending page 1 of 1')).toBeVisible();
        await press('Stop');
        expect(sent().at(-1)).toBe('DELETE /uploads/up1');
        expect(screen.getByRole('img')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('shows a refused field at the field, and sends no page a second time', async () => {
        await readyToSend(photo('a.jpg'));
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalled());
        const answer = () =>
            post.mock.lastCall![2] as unknown as {
                onError: (errors: Record<string, string>) => void;
                onFinish: () => void;
            };
        act(() => {
            answer().onError({ occurred_on: 'This day is after today.' });
            answer().onFinish();
        });
        expect(
            screen.getByText('This day is after today.'),
        ).toBeInTheDocument();

        fetchMock.mockClear();
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        expect(fetchMock).not.toHaveBeenCalled();

        // The upload is over: the next try starts a new one.
        act(() => {
            answer().onError({ upload_id: 'This upload has ended.' });
            answer().onFinish();
        });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'This upload has ended.',
        );
        await press('Confirm and upload');
        await waitFor(() => expect(post).toHaveBeenCalledTimes(3));
        expect(sent()[0]).toBe('POST /uploads');
    });

    it('keeps the way back to the list', async () => {
        await readyToSend(photo('a.jpg'));

        expect(
            within(screen.getByRole('main')).getAllByRole('link')[0],
        ).toHaveAttribute('href', vault);
    });
});
