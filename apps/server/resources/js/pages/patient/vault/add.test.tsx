// PA-55 and PA-56, adding a paper (plan-WP-18 decisions 7 to 11): nothing leaves the phone before
// "Confirm and upload", every page is seen first, and a broken line loses nothing.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, cleanup, screen, waitFor, within } from '@testing-library/react';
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
import { signedOutAnswers } from '@/kit/test/signed-out';
import { uploadOpened, vaultPageStates } from '@/kit/test/vault-pages';
import { PdfPagesRefused } from '@/lib/pdf-pages';
import VaultAdd from './add';
import { PhotoRefused, preparePdf, preparePhoto } from './parts/prepare';
import { takeAddedWord } from './parts/shared-word';

// No visit runs here that could mark its answers.
vi.mock('@/lib/who-asked', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/who-asked')>()),
    isBehindWrite: ({ headers }: { headers?: Record<string, unknown> }) =>
        headers?.['x-dorodi-failed'] === 'GET',
}));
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
/** A new person signs in for every test: the page remembers a save without an answer. */
let people = 0;
const signInAs = (id: string) =>
    signedIn(
        { auth: { user: { id, name: 'Rahima Begum' }, permissions: [] } },
        `${vault}/add`,
    );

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
    signInAs(`user-${++people}`);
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

    it('offers the kind and the day as the name until the person writes one', async () => {
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', photo('a.jpg'));
        const name = () => screen.getByLabelText(/Name of the paper/);
        const kind = () => screen.getByLabelText(/Kind of paper/);
        const day = () => screen.getByLabelText(/Date on the paper/);

        await userEvent.selectOptions(kind(), 'Report');
        expect(name()).toHaveValue('');
        await userEvent.type(day(), '01/12/2026');
        expect(name()).toHaveValue('Report 01/12/2026');
        await userEvent.selectOptions(kind(), 'Paper prescription');
        expect(name()).toHaveValue('Paper prescription 01/12/2026');

        await userEvent.clear(name());
        await userEvent.type(name(), 'Sugar test');
        await userEvent.selectOptions(kind(), 'Report');
        expect(name()).toHaveValue('Sugar test');
    });

    it('sends nothing on Cancel, and nothing while a field is missing', async () => {
        renderKit(<VaultAdd {...props} />);
        await pick('Choose photos or a PDF', photo('a.jpg'));
        await screen.findByRole('img');
        await press('Confirm and upload');
        // At the field and in the box above the form.
        expect(screen.getAllByText('Write a name for the paper.')).toHaveLength(
            2,
        );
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

    describe('when the original PDF did not arrive', () => {
        // Not one of the codes that are tried again by themselves: the test need not wait.
        const limit = () => json({ message: 'Too many.' }, 429);

        async function lose() {
            readPdf.mockResolvedValue([ready('1')]);
            await readyToSend(pdf());
            fetchMock
                .mockImplementationOnce(() => json(uploadOpened))
                .mockImplementationOnce(() => json({ page: 1 }))
                .mockImplementationOnce(limit);
            await press('Confirm and upload');
            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent('All pages have arrived.');
            expect(alert).toHaveTextContent(
                'The original PDF has not arrived yet',
            );
            expect(post).not.toHaveBeenCalled();
            fetchMock.mockClear();
        }

        it('says so before the paper is made, and sends only the original again', async () => {
            await lose();
            expect(
                screen.queryByRole('button', { name: 'Confirm and upload' }),
            ).not.toBeInTheDocument();
            await press('Try again');
            await waitFor(() => expect(post).toHaveBeenCalled());

            expect(sent()).toEqual(['POST /uploads/up1/original']);
            expect(post.mock.lastCall?.[1]).toMatchObject({ upload_id: 'up1' });
        });

        it('makes the paper without it when the person says so', async () => {
            await lose();
            await press('Save without the original');
            await waitFor(() => expect(post).toHaveBeenCalled());

            expect(fetchMock).not.toHaveBeenCalled();
            expect(post.mock.lastCall?.[1]).toMatchObject({ upload_id: 'up1' });
        });

        it('says it again when it is lost again, and gives the upload up for another paper', async () => {
            await lose();
            fetchMock.mockImplementationOnce(limit);
            await press('Try again');
            await waitFor(() =>
                expect(sent()).toEqual(['POST /uploads/up1/original']),
            );
            expect(
                await screen.findByRole('button', {
                    name: 'Save without the original',
                }),
            ).toBeInTheDocument();
            await press('Choose another paper');

            expect(sent().at(-1)).toBe('DELETE /uploads/up1');
            expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        });

        it('says that the original is on its way', async () => {
            readPdf.mockResolvedValue([ready('1')]);
            await readyToSend(pdf());
            fetchMock
                .mockImplementationOnce(() => json(uploadOpened))
                .mockImplementationOnce(() => json({ page: 1 }))
                .mockImplementationOnce(() => new Promise(() => undefined));
            await press('Confirm and upload');

            expect(
                await screen.findByText('Sending the original PDF'),
            ).toHaveRole('status');
        });
    });

    it.each([
        [
            'more pages than the setting allows now',
            { errors: { page_count: ['1 to 2 pages.'] } },
            422,
            '1 to 2 pages.',
        ],
        [
            'a used-up limit',
            {
                code: 'too_many_attempts',
                title: 'Too many tries. Try again in 57 minutes.',
            },
            429,
            'Too many tries. Try again in 57 minutes.',
        ],
    ])(
        'does not ask for one more press when pressing cannot help: %s',
        async (_what, body, status, words) => {
            renderKit(<VaultAdd {...props} />);
            await pick('Choose photos or a PDF', photo('a.jpg'));
            await fill();
            fetchMock.mockImplementation(() => json(body, status));
            await press('Confirm and upload');

            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent(words);
            expect(alert).not.toHaveTextContent('again. Pages that');
        },
    );

    // Second walk, N4: the right was taken back, or somebody else has signed in beside this page. The server gives the same 404.
    describe('when this person cannot add here any more', () => {
        const expectClosed = async () => {
            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent(
                'This paper cannot be added here now',
            );
            expect(alert).toHaveTextContent(
                'You can no longer add papers for Rahima Begum, or somebody else is signed in now in this browser.',
            );
            expect(alert).not.toHaveTextContent('again');
            expect(alert).not.toHaveTextContent('our side');
            expect(
                within(alert).getByRole('link', {
                    name: 'Go to the home page',
                }),
            ).toHaveAttribute('href', '/app');
            expect(screen.getByLabelText(/Name of the paper/)).toHaveValue(
                'Blood test',
            );
            expect(screen.getByRole('img')).toBeInTheDocument();
        };

        it.each([404, 403])(
            'says so at the opening of the upload: %i',
            async (status) => {
                await readyToSend(photo('a.jpg'));
                fetchMock.mockImplementation(() =>
                    json({ message: 'Not Found' }, status),
                );
                await press('Confirm and upload');

                await expectClosed();
            },
        );

        it('says so at the save', async () => {
            await readyToSend(photo('a.jpg'));
            await press('Confirm and upload');
            await waitFor(() => expect(post).toHaveBeenCalled());
            const options = post.mock.lastCall![2]!;
            act(() => {
                expect(
                    options.onHttpException?.({ status: 404 } as never),
                ).toBe(false);
                options.onFinish?.({} as never);
            });

            await expectClosed();
        });

        // In the middle of the sending the same 404 can also mean that only the upload is over: opening anew tells which it is.
        it('says so when a page gets no and no new upload can be opened', async () => {
            await readyToSend(photo('a.jpg'));
            fetchMock
                .mockImplementation(() => json({ message: 'Not Found' }, 404))
                .mockImplementationOnce(() => json(uploadOpened));
            await press('Confirm and upload');

            await expectClosed();
            expect(sent()).toHaveLength(3);
        });

        it('begins anew by itself when only the upload is over', async () => {
            await readyToSend(photo('a.jpg'));
            fetchMock
                .mockImplementationOnce(() => json(uploadOpened))
                .mockImplementationOnce(() =>
                    json({ message: 'Not Found' }, 404),
                );
            await press('Confirm and upload');

            await waitFor(() => expect(post).toHaveBeenCalled());
            expect(sent()).toHaveLength(4);
            expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        });

        it('keeps a save whose answer never came, and asks for no more presses', async () => {
            await readyToSend(photo('a.jpg'));
            await press('Confirm and upload');
            await waitFor(() => expect(post).toHaveBeenCalled());
            const end = (how: 'offline' | 404) => {
                const options = post.mock.lastCall![2]!;
                act(() => {
                    if (how === 404) {
                        options.onHttpException?.({ status: 404 } as never);
                    } else {
                        options.onNetworkError?.(new Error('offline') as never);
                    }

                    options.onFinish?.({} as never);
                });
            };
            end('offline');
            await press('Try again');
            end(404);

            const words = screen
                .getAllByRole('alert')
                .map(({ textContent }) => textContent)
                .join(' ');
            expect(words).toContain('This paper cannot be added here now');
            expect(words).toContain(
                'We do not know yet whether the paper was saved',
            );
            expect(words).not.toContain('Press once more');
        });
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

    it.each(signedOutAnswers)(
        'says that the person is signed out, with the way to sign in beside this page: %s',
        async (_what, over) => {
            await readyToSend(photo('a.jpg'), photo('b.jpg'));
            fetchMock
                .mockImplementationOnce(() => json(uploadOpened))
                .mockImplementationOnce(() => json({ page: 1 }))
                .mockImplementationOnce(() => Promise.resolve(over()));
            await press('Confirm and upload');

            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent('You were signed out');
            expect(alert).toHaveTextContent('press the button again');
            expect(alert).not.toHaveTextContent('on our side');
            // A new tab: this page holds the pictures.
            const link = within(alert).getByRole('link', {
                name: /Sign in again.*opens in a new tab/,
            });
            expect(link).toHaveAttribute('href', '/app/sign-in');
            expect(link).toHaveAttribute('target', '_blank');
            expect(screen.getByRole('img')).toBeInTheDocument();
            expect(screen.getByLabelText(/Name of the paper/)).toHaveValue(
                'Blood test',
            );

            fetchMock.mockClear();
            await press('Confirm and upload');
            await waitFor(() => expect(post).toHaveBeenCalled());
            expect(sent()).toEqual(['POST /uploads/up1/pages']);
            expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        },
    );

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
        // At the field and in the box above the form.
        expect(screen.getAllByText('This day is after today.')).toHaveLength(2);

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

    describe('when the save gets no answer, the paper may be there already', () => {
        const unsure = 'We do not know yet whether the paper was saved';
        type Options = NonNullable<Parameters<typeof router.post>[2]>;
        /** Ends the last save as Inertia does; the callback says whether Inertia goes on by itself. */
        const end = (how: (options: Options) => unknown) => {
            let goesOn: unknown;
            act(() => {
                const options = post.mock.lastCall![2]!;
                goesOn = how(options);
                options.onFinish?.({} as never);
            });

            return goesOn;
        };
        const offline = (options: Options) =>
            options.onNetworkError?.(new Error('offline'));
        const status = (code: number) => (options: Options) =>
            options.onHttpException?.({ status: code } as never);
        const behind = (code: number) => (options: Options) =>
            options.onHttpException?.({
                status: code,
                headers: { 'x-dorodi-failed': 'GET' },
            } as never);
        const landsOn = (component: string) => (options: Options) =>
            options.onSuccess?.({ component } as never);

        async function save(times = 1) {
            await readyToSend(photo('a.jpg'), photo('b.jpg'));
            await press('Confirm and upload');
            await waitFor(() => expect(post).toHaveBeenCalledTimes(times));
        }
        function expectLocked() {
            expect(screen.getByRole('alert')).toHaveTextContent(unsure);
            expect(screen.getByLabelText(/Name of the paper/)).toBeDisabled();
            expect(screen.getByLabelText(/Name of the paper/)).toHaveValue(
                'Blood test',
            );
            expect(screen.getByLabelText(/Kind of paper/)).toBeDisabled();
            expect(screen.getByLabelText(/Date on the paper/)).toBeDisabled();
            expect(document.querySelector('input[type=file]')).toBeNull();

            for (const name of [
                'Remove this page',
                'Choose another paper',
                'Confirm and upload',
            ]) {
                expect(
                    screen.queryByRole('button', { name }),
                ).not.toBeInTheDocument();
            }

            expect(
                screen.queryByRole('link', { name: 'Cancel' }),
            ).not.toBeInTheDocument();
        }
        const expectOpen = () => {
            expect(screen.queryByText(unsure)).not.toBeInTheDocument();
            expect(screen.getByLabelText(/Name of the paper/)).toBeEnabled();
        };

        it.each([
            ['a dead line', offline],
            ['a fault of the server', status(500)],
            ['a refusal of the page behind the save', behind(404)],
            ['a limit on the page behind the save', behind(429)],
        ])(
            'locks the form, and sends the very same again: %s',
            async (_name, how) => {
                await save();
                const first = post.mock.lastCall!.slice(0, 2);

                // The page says it itself: Inertia fires no event for all.
                expect(end(how)).toBe(false);
                expectLocked();
                expect(screen.getByRole('alert')).toHaveTextContent(
                    'Press once more; nothing is saved twice.',
                );
                // Looking is allowed.
                await press('Next page');
                expect(screen.getByText('Page 2 of 2')).toBeInTheDocument();

                fetchMock.mockClear();
                await press('Try again');
                expect(post).toHaveBeenCalledTimes(2);
                expect(post.mock.lastCall!.slice(0, 2)).toEqual(first);
                expect(screen.queryByRole('alert')).not.toBeInTheDocument();
                end(offline);
                expectLocked();
                expect(fetchMock).not.toHaveBeenCalled();
            },
        );

        it('gives nothing up when the person leaves to look, and is still locked when they come back', async () => {
            await save();
            end(offline);
            fetchMock.mockClear();
            const look = screen.getByRole('link', {
                name: 'Look in the papers',
            });
            expect(look).toHaveAttribute('href', vault);
            document.addEventListener(
                'click',
                (event) => event.preventDefault(),
                { capture: true, once: true },
            );
            await userEvent.click(look);
            cleanup();

            renderKit(<VaultAdd {...props} />);
            expectLocked();
            expect(screen.getByRole('img')).toBeInTheDocument();
            await press('Try again');
            expect(post.mock.lastCall?.[1]).toMatchObject({ upload_id: 'up1' });
            expect(fetchMock).not.toHaveBeenCalled();
        });

        it('is locked too when the person left before the answer came', async () => {
            await save();
            cleanup();
            renderKit(<VaultAdd {...props} />);

            expectLocked();
        });

        it.each([
            ['the paper', 'patient/vault/item', false],
            ['the sign-in page', 'patient/auth/sign-in', true],
        ])(
            'after an answer that leads to %s',
            async (_name, component, locked) => {
                await save();
                end(offline);
                await press('Try again');
                end(landsOn(component));
                cleanup();
                renderKit(<VaultAdd {...props} />);

                if (locked) {
                    expectLocked();
                } else {
                    expect(
                        screen.getByRole('button', {
                            name: 'Choose photos or a PDF',
                        }),
                    ).toBeInTheDocument();
                }
            },
        );

        it.each([
            ['the new paper', 'patient/vault/item', 1],
            ['another page', 'patient/auth/sign-in', 0],
        ])(
            'the word "added" goes to the page of the paper only: %s',
            async (_name, component, times) => {
                await save();
                // Only an answer on this page keeps the place: the new paper opens at its top (lib/next-page.ts).
                const place = post.mock.lastCall![2]!.preserveScroll as (
                    page: Page,
                ) => boolean;
                expect(place({ component, props: {} } as Page)).toBe(false);
                expect(place({ component: 'test', props: {} } as Page)).toBe(
                    true,
                );
                end(landsOn(component));
                const say = vi.fn();
                takeAddedWord(say)();

                expect(say).toHaveBeenCalledTimes(times);
            },
        );

        it('opens the form again when the server says no to the paper', async () => {
            await save();
            end(offline);
            await press('Try again');
            end((options) =>
                options.onError?.({ title: 'This name is too long.' }),
            );

            expectOpen();
            // At the field and in the box above the form.
            expect(screen.getAllByText('This name is too long.')).toHaveLength(
                2,
            );
        });

        it('stays open after a limit, but a limit does not open a locked form', async () => {
            await save();
            end(status(429));
            expectOpen();
            await press('Confirm and upload');
            await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
            end(offline);
            await press('Try again');
            end(status(429));

            expectLocked();
        });

        it('stays open after a page that was open too long, but that does not open a locked form', async () => {
            const tooLong = (options: Options) =>
                options.onError?.({ expired: '' });
            await save();
            end(tooLong);
            expectOpen();
            fetchMock.mockClear();
            await press('Confirm and upload');
            await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
            end(offline);
            await press('Try again');
            end(tooLong);

            expectLocked();
            await press('Try again');
            // The same upload each time: the paper can never be there twice.
            expect(post.mock.lastCall?.[1]).toMatchObject({ upload_id: 'up1' });
            expect(fetchMock).not.toHaveBeenCalled();
        });

        it('shows it to nobody else, and not for another person', async () => {
            await save();
            end(offline);
            cleanup();
            const empty = () =>
                expect(
                    screen.getByRole('button', {
                        name: 'Choose photos or a PDF',
                    }),
                ).toBeInTheDocument();
            renderKit(
                <VaultAdd {...props} saveUrl="/app/people/p2/vault/items" />,
            );
            empty();
            cleanup();
            signInAs('somebody-else');
            renderKit(<VaultAdd {...props} />);
            empty();
            cleanup();
            // Their sign-in has wiped it: it does not come back for the first one either.
            signInAs(`user-${people}`);
            renderKit(<VaultAdd {...props} />);
            empty();
        });
    });

    it('keeps the way back to the list', async () => {
        await readyToSend(photo('a.jpg'));

        expect(
            within(screen.getByRole('main')).getAllByRole('link')[0],
        ).toHaveAttribute('href', vault);
    });
});
