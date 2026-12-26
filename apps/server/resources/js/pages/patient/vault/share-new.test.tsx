// PA-58, sharing papers with a doctor (plan-WP-18 decisions 39 to 41, CR-29): papers, one doctor and an
// end, then one question that names all three. No PIN. The doctor's name never stands in an address.
import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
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
import { doctorsFound, vaultPageStates } from '@/kit/test/vault-pages';
import VaultShareNew from './share-new';

/* oxlint-disable typescript/unbound-method */
const get = vi.mocked(router.get);
const post = vi.mocked(router.post);
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
/* oxlint-enable typescript/unbound-method */
const states = vaultPageStates['patient/vault/share-new'];
const full = states.full.props;
const vault = '/app/people/p1/vault';
const fetchMock = vi.fn<typeof fetch>();

const answer = (body: object, status = 200) =>
    new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
const requestUrl = (input: RequestInfo | URL) =>
    input instanceof Request ? input.url : String(input);
const paper = (name: string) => screen.getByRole('checkbox', { name });
const next = () =>
    userEvent.click(
        screen.getByRole('button', { name: 'Look over and share' }),
    );

async function chooseDoctor() {
    await userEvent.type(screen.getByLabelText(/Name of the doctor/), 'আনোয়ার');
    await userEvent.click(
        await screen.findByRole('button', { name: /SAMPLE-1002/ }),
    );
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    fetchMock
        .mockReset()
        .mockImplementation(() => Promise.resolve(answer(doctorsFound)));
    vi.stubGlobal('fetch', fetchMock);
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-24T06:00:00Z'),
    });
    signedIn({}, `${vault}/shares/new?item=i1`);
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe.each(looks)('the share form, %s, %s', (locale, theme) => {
    it.each(['full', 'empty', 'error'] as const)(
        'has no axe violation: %s',
        async (name) => {
            const state = states[name];
            wear(theme);
            signedIn({ errors: 'errors' in state ? state.errors : {} });

            const { container } = renderKit(
                <VaultShareNew {...state.props} />,
                { locale },
            );

            await expectNoAxeViolations(container);
        },
    );
});

describe('the share form', () => {
    it('ticks the paper the person came from, and tells papers apart by kind and day', () => {
        renderKit(<VaultShareNew {...full} />);

        expect(paper('Blood test')).toBeChecked();
        expect(paper('Blood test')).toHaveAccessibleDescription(
            'Report · 01/12/2026',
        );
        expect(paper('Hospital paper')).not.toBeChecked();
        expect(
            screen.getByRole('link', { name: 'Back to my shares' }),
        ).toHaveAttribute('href', `${vault}/shares`);
    });

    it('shows that paper first when it stands on a later page', () => {
        renderKit(
            <VaultShareNew
                {...full}
                items={{ ...full.items, data: full.items.data.slice(1) }}
            />,
        );

        expect(screen.getAllByRole('checkbox')[0]).toBe(paper('Blood test'));
        expect(screen.getAllByRole('checkbox')).toHaveLength(3);
    });

    it('takes no more papers than the server does', async () => {
        renderKit(<VaultShareNew {...full} maxItems={2} />);
        await userEvent.click(paper('Hospital paper'));

        expect(paper('X-ray of the left hand')).toBeDisabled();
        expect(paper('Blood test')).toBeEnabled();
        expect(
            screen.getByText('That is the most you can share at once.'),
        ).toBeInTheDocument();
        await userEvent.click(paper('Blood test'));
        expect(paper('X-ray of the left hand')).toBeEnabled();
    });

    it('sends the name of a doctor as a header, and tells two of one name apart', async () => {
        renderKit(<VaultShareNew {...full} />);
        await userEvent.type(
            screen.getByLabelText(/Name of the doctor/),
            'আনোয়ার',
        );

        const found = await screen.findByRole('list', {
            name: 'Doctors found',
        });

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = fetchMock.mock.lastCall ?? [];
        expect(url).toBe(`${vault}/shares/doctors`);
        expect(init?.method).toBe('GET');
        expect(init?.headers).toMatchObject({
            'X-Dorodi-Search': encodeURIComponent('আনোয়ার'),
        });
        expect(
            within(found)
                .getAllByRole('button')
                .map((button) => button.textContent),
        ).toEqual([
            'Dr. Anwar HossainBMDC registration no. SAMPLE-1001',
            'Dr. Anwar HossainBMDC registration no. SAMPLE-1002',
        ]);
    });

    it('says how many doctors were found, and leaves the focus on the one that is chosen', async () => {
        renderKit(<VaultShareNew {...full} />);
        const box = () => screen.getByLabelText(/Name of the doctor/);
        await userEvent.type(box(), 'আনোয়ার');

        expect(await screen.findByText('2 doctors found.')).toHaveAttribute(
            'role',
            'status',
        );
        await userEvent.click(
            screen.getByRole('button', { name: /SAMPLE-1002/ }),
        );
        expect(document.activeElement).toHaveTextContent(
            'Dr. Anwar HossainBMDC registration no. SAMPLE-1002',
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Choose another doctor' }),
        );
        expect(box()).toHaveFocus();
    });

    it('asks nothing for one letter, and does not send the form on Enter', async () => {
        renderKit(<VaultShareNew {...full} />);
        await userEvent.type(
            screen.getByLabelText(/Name of the doctor/),
            'A{Enter}',
        );
        await new Promise((resolve) => setTimeout(resolve, 400));

        expect(fetchMock).not.toHaveBeenCalled();
        expect(screen.queryByText('Choose a doctor.')).not.toBeInTheDocument();
    });

    it('says when no doctor is found, when a word is refused, and when the search failed', async () => {
        fetchMock.mockResolvedValueOnce(answer({ data: [] }));
        renderKit(<VaultShareNew {...full} />);
        const box = screen.getByLabelText(/Name of the doctor/);
        await userEvent.type(box, 'xy');
        expect(
            await screen.findByText('No doctor with this name.'),
        ).toBeInTheDocument();

        fetchMock.mockResolvedValueOnce(
            answer({ errors: { search: ['Type 2 to 60 characters.'] } }, 422),
        );
        await userEvent.type(box, 'z');
        expect(
            await screen.findByText('Type 2 to 60 characters.'),
        ).toBeInTheDocument();

        fetchMock.mockRejectedValueOnce(new Error('offline'));
        await userEvent.type(box, 'a');
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'Could not search.',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Try again' }),
        );
        expect(
            await screen.findByRole('list', { name: 'Doctors found' }),
        ).toBeInTheDocument();
    });

    it.each(signedOutAnswers)(
        'says at the search that the person is signed out, and searches again after a new sign-in: %s',
        async (_what, over) => {
            renderKit(<VaultShareNew {...full} />);
            fetchMock.mockResolvedValueOnce(over());
            await userEvent.type(
                screen.getByLabelText(/Name of the doctor/),
                'xy',
            );

            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent('You were signed out');
            expect(
                within(alert).getByRole('link', {
                    name: /Sign in again.*opens in a new tab/,
                }),
            ).toHaveAttribute('target', '_blank');
            expect(screen.queryByText('Could not search.')).toBeNull();

            await userEvent.click(
                screen.getByRole('button', { name: 'Try again' }),
            );
            expect(
                await screen.findByRole('list', { name: 'Doctors found' }),
            ).toBeInTheDocument();
        },
    );

    it('says what is missing, and asks nothing', async () => {
        renderKit(<VaultShareNew {...full} chosen={null} />);
        await next();

        // At the field and in the box above the form.
        expect(screen.getAllByText('Choose at least one paper.')).toHaveLength(
            2,
        );
        expect(screen.getAllByText('Choose a doctor.')).toHaveLength(2);
        expect(screen.getAllByText('Choose how long.')).toHaveLength(2);
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });

    it('names the doctor, the papers and the end before it sends, and asks for no PIN', async () => {
        renderKit(<VaultShareNew {...full} />);
        await userEvent.click(paper('Hospital paper'));
        await chooseDoctor();
        await userEvent.click(screen.getByRole('radio', { name: '7 days' }));
        await next();

        const question = screen.getByRole('alertdialog', {
            name: 'Share these papers?',
        });

        expect(question).toHaveTextContent(
            'Dr. Anwar Hossain (BMDC registration no. SAMPLE-1002) can open these papers until 31/12/2026 12:00 pm',
        );
        expect(
            within(question)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual([
            'Blood test (Report · 01/12/2026)',
            'Hospital paper (Discharge paper · 09/08/2026)',
        ]);
        expect(question).not.toHaveTextContent(/PIN/);
        expect(within(question).queryByRole('textbox')).not.toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();

        // The question lay open for an hour: what was read is what is sent.
        vi.setSystemTime(Date.now() + 60 * 60 * 1000);
        await userEvent.click(
            within(question).getByRole('button', { name: 'Yes, share' }),
        );
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            `${vault}/shares`,
            {
                item_ids: ['i1', 'i3'],
                doctor_id: 'd2',
                ends_at: '2026-12-31T06:00:00.000Z',
            },
        ]);
    });

    it('sends a day of their own as its last minute in Dhaka', async () => {
        renderKit(<VaultShareNew {...full} />);
        await chooseDoctor();
        await userEvent.click(
            screen.getByRole('radio', { name: 'Choose the last day' }),
        );
        await next();
        // At the field and in the box above the form.
        expect(screen.getAllByText('Write the last day.')).toHaveLength(2);

        await userEvent.type(screen.getByLabelText(/Last day/), '26/12/2026');
        await next();
        await userEvent.click(
            screen.getByRole('button', { name: 'Yes, share' }),
        );
        expect(post.mock.lastCall?.[1]).toMatchObject({
            ends_at: '2026-12-26T17:59:00.000Z',
        });
    });

    // The clock of the phone says who reads health records for how long, unless the server's time is taken.
    describe.each([
        ['one day ahead', '2026-12-25T06:00:00Z'],
        ['one day behind', '2026-12-23T06:00:00Z'],
    ])('on a device that is %s', (_what, device) => {
        beforeEach(() => vi.setSystemTime(new Date(device)));

        it('24 hours are 24 hours', async () => {
            renderKit(<VaultShareNew {...full} />);
            await chooseDoctor();
            await userEvent.click(
                screen.getByRole('radio', { name: '24 hours' }),
            );
            expect(
                screen.getByText('Ends on 25/12/2026 12:00 pm'),
            ).toBeInTheDocument();
            await next();
            expect(screen.getByRole('alertdialog')).toHaveTextContent(
                'until 25/12/2026 12:00 pm',
            );
            await userEvent.click(
                screen.getByRole('button', { name: 'Yes, share' }),
            );
            expect(post.mock.lastCall?.[1]).toMatchObject({
                ends_at: '2026-12-25T06:00:00.000Z',
            });
        });

        // Today is the first day that fits, and 30 days from noon is noon of the 23rd: that evening is too late.
        it.each([
            ['23/12/2026', null],
            ['24/12/2026', '2026-12-24T17:59:00.000Z'],
            ['22/01/2027', '2027-01-22T17:59:00.000Z'],
            ['23/01/2027', null],
        ])('their own last day %s', async (day, sentEnd) => {
            renderKit(<VaultShareNew {...full} />);
            await chooseDoctor();
            await userEvent.click(
                screen.getByRole('radio', { name: 'Choose the last day' }),
            );
            await userEvent.type(screen.getByLabelText(/Last day/), day);
            await next();

            if (sentEnd === null) {
                expect(
                    screen.queryByRole('alertdialog'),
                ).not.toBeInTheDocument();

                return;
            }

            await userEvent.click(
                screen.getByRole('button', { name: 'Yes, share' }),
            );
            expect(post.mock.lastCall?.[1]).toMatchObject({
                ends_at: sentEnd,
            });
        });
    });

    // Third walk, W1: one end for the form, the question and the request.
    it('names in the question the end the form shows, holds it while it lies open, and counts anew after a refusal', async () => {
        const start = performance.now();
        let ahead = 0;
        const counted = vi
            .spyOn(performance, 'now')
            .mockImplementation(() => start + ahead);
        vi.useFakeTimers({
            toFake: ['Date', 'setInterval', 'clearInterval'],
            now: new Date('2026-12-24T06:00:00Z'),
            // The search for the doctor is waited for in real time.
            shouldAdvanceTime: true,
        });
        renderKit(<VaultShareNew {...full} />);
        await chooseDoctor();
        const wait = (minutes: number) =>
            act(() => {
                ahead += minutes * 60_000;
                vi.advanceTimersByTime(minutes * 60_000);
            });
        const press = (role: 'button' | 'radio', name: string) =>
            fireEvent.click(screen.getByRole(role, { name }));
        const question = () => screen.getByRole('alertdialog');

        press('radio', '24 hours');
        expect(
            screen.getByText('Ends on 25/12/2026 12:00 pm'),
        ).toBeInTheDocument();
        wait(3);
        expect(
            screen.getByText('Ends on 25/12/2026 12:03 pm'),
        ).toBeInTheDocument();
        // The minute changes between the look and the press.
        ahead += 90_000;
        press('button', 'Look over and share');
        // The server is asked first what this doctor can read already.
        await screen.findByRole('alertdialog');
        expect(question()).toHaveTextContent('until 25/12/2026 12:03 pm');
        wait(5);
        expect(question()).toHaveTextContent('until 25/12/2026 12:03 pm');

        press('button', 'Yes, share');
        expect(post.mock.lastCall?.[1]).toMatchObject({
            ends_at: '2026-12-25T06:03:00.000Z',
        });
        act(() => {
            const { onError, onFinish } = post.mock.lastCall![2] as unknown as {
                onError: (errors: object) => void;
                onFinish: () => void;
            };
            onError({ ends_at: 'This end is too soon.' });
            onFinish();
        });
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(
            screen.getByText('Ends on 25/12/2026 12:09 pm'),
        ).toBeInTheDocument();
        counted.mockRestore();
    });

    // Third walk, own find: a later end stays (decision 39), so "until 27/12" was false for that paper.
    describe('when this doctor can read some of the papers for longer already', () => {
        type Reads = { itemId: string; endsAt: string }[];
        const NOTHING = 'Nothing new is shared.';
        const look = async (reads: Reads, locale: 'en' | 'bn' = 'en') => {
            fetchMock.mockImplementation((url) =>
                Promise.resolve(
                    answer(
                        requestUrl(url).endsWith('/shares/doctors')
                            ? doctorsFound
                            : { data: reads },
                    ),
                ),
            );
            renderKit(<VaultShareNew {...full} />, { locale });
            await userEvent.click(paper('Hospital paper'));
            await userEvent.type(
                screen.getByLabelText(
                    locale === 'en' ? /Name of the doctor/ : /ডাক্তারের নাম/,
                ),
                'আনোয়ার',
            );
            await userEvent.click(
                await screen.findByRole('button', { name: /SAMPLE-1002/ }),
            );
            await userEvent.click(screen.getAllByRole('radio')[0]);
            await userEvent.click(
                screen.getByRole('button', {
                    name:
                        locale === 'en'
                            ? 'Look over and share'
                            : 'দেখে নিয়ে শেয়ার করুন',
                }),
            );

            return screen.findByRole('alertdialog');
        };
        const later = '2026-12-27T04:00:20Z';

        it('asks for the chosen doctor only, when the button is pressed', async () => {
            await look([]);

            expect(fetchMock.mock.lastCall?.[0]).toBe(
                `${vault}/shares/doctors/d2`,
            );
            expect(fetchMock.mock.lastCall?.[1]).toMatchObject({
                method: 'GET',
            });
        });

        it.each([
            ['nothing at all', []],
            ['a paper that is not chosen', [{ itemId: 'i2', endsAt: later }]],
            [
                'an earlier end',
                [{ itemId: 'i1', endsAt: '2026-12-25T05:59:59Z' }],
            ],
            [
                'an end that is later by seconds only',
                [{ itemId: 'i1', endsAt: '2026-12-25T06:00:59Z' }],
            ],
        ] satisfies [string, Reads][])(
            'names one end for all papers when there is %s',
            async (_what, reads) => {
                const question = await look(reads);

                expect(question).toHaveTextContent(
                    'can open these papers until 25/12/2026 12:00 pm',
                );
                expect(within(question).getAllByRole('listitem')).toHaveLength(
                    2,
                );
                expect(question).not.toHaveTextContent(/already/);
                expect(within(question).queryByRole('link')).toBeNull();
            },
        );

        it('names the real end of each paper, says that it stays, and leads to where it is stopped', async () => {
            const question = await look([{ itemId: 'i1', endsAt: later }]);
            const [given, stays] = within(question).getAllByRole('list');

            expect(given).toHaveTextContent(/^Hospital paper/);
            expect(within(given).getAllByRole('listitem')).toHaveLength(1);
            expect(stays).toHaveTextContent(/^Blood test/);
            expect(question).toHaveTextContent(
                'Dr. Anwar Hossain can already read 1 of these papers until 27/12/2026 10:00 am',
            );
            expect(question).toHaveTextContent(
                'That stays. To end it earlier, stop that share.',
            );
            expect(
                within(question).getByRole('link', { name: 'Open my shares' }),
            ).toHaveAttribute('href', `${vault}/shares`);
            await expectNoAxeViolations(document.body);

            await userEvent.click(
                within(question).getByRole('button', { name: 'Yes, share' }),
            );
            // The server decides for each paper: it may have changed in another window.
            expect(post.mock.lastCall?.[1]).toMatchObject({
                item_ids: ['i1', 'i3'],
                ends_at: '2026-12-25T06:00:00.000Z',
            });
        });

        it('says it in Bangla', async () => {
            const question = await look(
                [{ itemId: 'i1', endsAt: later }],
                'bn',
            );

            expect(question).toHaveTextContent(
                'এই কাগজগুলোর মধ্যে 1টি Dr. Anwar Hossain আগে থেকেই 27/12/2026 10:00 am পর্যন্ত পড়তে পারেন',
            );
            expect(
                within(question).getByRole('link', {
                    name: 'আমার শেয়ার খুলুন',
                }),
            ).toBeInTheDocument();
        });

        it('offers nothing new when it is so for every paper, under each real end', async () => {
            const question = await look([
                { itemId: 'i1', endsAt: later },
                { itemId: 'i3', endsAt: '2026-12-29T04:00:00Z' },
            ]);

            expect(question).toHaveTextContent(NOTHING);
            expect(question).toHaveTextContent('until 27/12/2026 10:00 am');
            expect(question).toHaveTextContent('until 29/12/2026 10:00 am');
            expect(question).not.toHaveTextContent('25/12/2026');
            expect(
                within(question).queryByRole('button', { name: 'Yes, share' }),
            ).toBeNull();
            await expectNoAxeViolations(document.body);

            await userEvent.click(
                within(question).getByRole('button', {
                    name: 'Open my shares',
                }),
            );
            expect(visit.mock.lastCall?.[0]).toBe(`${vault}/shares`);
            expect(post).not.toHaveBeenCalled();
        });

        it.each([500, 404, 0])(
            'asks no question it cannot answer truly: %s',
            async (status) => {
                await look([]);
                await userEvent.click(
                    screen.getByRole('button', { name: 'Go back' }),
                );
                fetchMock.mockImplementation(() =>
                    status === 0
                        ? Promise.reject(new Error('offline'))
                        : Promise.resolve(answer({}, status)),
                );
                await next();

                expect(await screen.findByRole('alert')).toHaveTextContent(
                    'We could not check what this doctor can read already. Nothing was shared. Press again.',
                );
                expect(screen.queryByRole('alertdialog')).toBeNull();
            },
        );

        it('opens no question about a doctor or papers that were changed while it asked', async () => {
            await look([]);
            await userEvent.click(
                screen.getByRole('button', { name: 'Go back' }),
            );
            let come: (response: Response) => void = () => {};
            fetchMock.mockImplementation(
                () =>
                    new Promise((resolve) => {
                        come = resolve;
                    }),
            );
            await next();
            await userEvent.click(paper('Hospital paper'));
            await act(async () => {
                come(answer({ data: [] }));
                await Promise.resolve();
            });

            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(
                screen.getByRole('button', { name: 'Look over and share' }),
            ).toBeEnabled();
        });
    });

    // The day fitted when the form was opened, and does not when it is sent.
    it('puts the refusal of an end beside its field', async () => {
        const { rerender } = renderKit(<VaultShareNew {...full} />);
        await chooseDoctor();
        await userEvent.click(
            screen.getByRole('radio', { name: 'Choose the last day' }),
        );
        await userEvent.type(screen.getByLabelText(/Last day/), '24/12/2026');
        await next();
        await userEvent.click(
            screen.getByRole('button', { name: 'Yes, share' }),
        );
        signedIn(
            { errors: { ends_at: 'This end is too soon.' } },
            `${vault}/shares/new`,
        );
        rerender(<VaultShareNew {...full} />);
        act(() => {
            const { onError, onFinish } = post.mock.lastCall![2] as unknown as {
                onError: (errors: object) => void;
                onFinish: () => void;
            };
            onError({ ends_at: 'This end is too soon.' });
            onFinish();
        });

        expect(screen.getByLabelText(/Last day/)).toHaveAccessibleDescription(
            /This end is too soon\./,
        );
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });

    describe('while the form is open', () => {
        const share24Hours = async () => {
            await userEvent.click(
                screen.getByRole('radio', { name: '24 hours' }),
            );
            await next();
            await userEvent.click(
                screen.getByRole('button', { name: 'Yes, share' }),
            );

            return (post.mock.lastCall![1] as { ends_at: string }).ends_at;
        };

        it('a clock that is moved forward gives no later end', async () => {
            renderKit(<VaultShareNew {...full} />);
            await chooseDoctor();
            vi.setSystemTime(new Date('2026-12-25T06:00:00Z'));

            expect(await share24Hours()).toBe('2026-12-25T06:00:00.000Z');
        });

        // The clocks a page can count with may stand still in sleep, so the server is asked when the page is seen again.
        it('a sleep of two hours is made good by a new time of the server', async () => {
            const { rerender } = renderKit(<VaultShareNew {...full} />);
            await chooseDoctor();
            vi.setSystemTime(new Date('2026-12-24T08:00:00Z'));
            act(() => {
                document.dispatchEvent(new Event('visibilitychange'));
            });
            expect(reload.mock.lastCall?.[0]).toMatchObject({ only: ['now'] });
            rerender(
                <VaultShareNew {...full} now="2026-12-24T08:00:00+00:00" />,
            );

            expect(await share24Hours()).toBe('2026-12-25T08:00:00.000Z');
        });

        it('a sleep whose new time has not come yet gives an earlier end, never a later one', async () => {
            renderKit(<VaultShareNew {...full} />);
            await chooseDoctor();
            vi.setSystemTime(new Date('2026-12-24T08:00:00Z'));

            expect(await share24Hours()).toBe('2026-12-25T06:00:00.000Z');
        });
    });

    it('closes the question on a refusal and keeps everything that was chosen', async () => {
        const { rerender } = renderKit(<VaultShareNew {...full} />);
        await chooseDoctor();
        await userEvent.click(screen.getByRole('radio', { name: '24 hours' }));
        await next();
        await userEvent.click(
            screen.getByRole('button', { name: 'Yes, share' }),
        );
        signedIn({ errors: states.error.errors }, `${vault}/shares/new`);
        rerender(<VaultShareNew {...full} />);
        act(() => {
            const { onError, onFinish } = post.mock.lastCall![2] as unknown as {
                onError: (errors: object) => void;
                onFinish: () => void;
            };
            onError(states.error.errors);
            onFinish();
        });

        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument(),
        );
        expect(screen.getByRole('alert')).toHaveTextContent('42 minutes');
        expect(paper('Blood test')).toBeChecked();
        expect(screen.getByText('Dr. Anwar Hossain')).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: '24 hours' })).toBeChecked();
    });

    it('keeps the ticks when more papers are loaded', async () => {
        renderKit(
            <VaultShareNew
                {...full}
                items={{
                    ...full.items,
                    meta: { limit: 20, has_more: true, next_cursor: 'c2' },
                }}
            />,
        );
        await userEvent.click(paper('Hospital paper'));
        await userEvent.click(
            screen.getByRole('button', { name: 'Load more' }),
        );

        expect(get.mock.lastCall?.[1]).toEqual({ item: 'i1', cursor: 'c2' });
        expect(paper('Hospital paper')).toBeChecked();
    });

    it('says when there is nothing to share', () => {
        renderKit(<VaultShareNew {...states.empty.props} />);

        expect(
            screen.getByText('There is no paper to share'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('form')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Look over and share' }),
        ).not.toBeInTheDocument();
    });
});
