// The writing page (plan-WP-17, group B): what a doctor sees and presses from the search of a medicine to the signature.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    RxDraft,
    RxFinding,
    RxPreview,
    RxWritingPage,
} from '@/types/prescriptions-pages';
import WritePrescription from './prescription';
import { clean, emptyPage, paracetamol, written, writtenPage } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
type Answer = { status?: number; body?: unknown } | 'dead';
type Call = {
    method: string;
    path: string;
    body: Record<string, unknown>;
    key: string | null;
};

const calls: Call[] = [];
const answers = new Map<string, (call: Call) => Answer>();
const say = (what: string, answer: Answer | ((call: Call) => Answer)) =>
    answers.set(what, typeof answer === 'function' ? answer : () => answer);
const sentTo = (path: string) => calls.filter((call) => call.path === path);
const en = (key: string, values = {}) => w('en', `rx_page.${key}`, values);
const button = (name: string | RegExp) => screen.getByRole('button', { name });

const preview: RxPreview = {
    wordsHash: 'a'.repeat(64),
    missingFacts: [],
    check: clean,
    words: {
        number: written.number,
        version: 1,
        date: '2027-01-15',
        label: 'first',
        patient: {
            name: 'Rahima Begum',
            age: '34 years',
            sex: 'female',
            weightKg: null,
        },
        doctor: {
            nameBn: null,
            nameEn: 'Dr. Karim Uddin',
            degrees: 'MBBS',
            bmdcNumber: 'A-12345',
        },
        diagnosis: 'Fever',
        lines: [
            {
                name: 'PARATEST',
                contents: [
                    { name: 'paracetamol', strength: '500 mg' },
                    { name: 'caffeine', strength: null },
                ],
                strength: '500 mg',
                route: 'oral',
                typed: false,
                continues: false,
                pictures: [],
                sentenceBn: 'সকালে 1টি ট্যাবলেট',
                sentenceEn: '1 tablet in the morning',
                ownWords: null,
            },
        ],
        tests: [],
        adviceBn: null,
        adviceEn: null,
        followUpOn: null,
    },
};

const finding = (more: Partial<RxFinding>): RxFinding => ({
    key: 'pair:1|line-1',
    level: 'serious',
    kind: 'interaction',
    lineKey: 'line-1',
    text: 'These two do not go together.',
    asks: null,
    sayDoNotStop: false,
    answered: false,
    answer: null,
    ...more,
});

function open(page: Partial<RxWritingPage> = {}, locale: 'bn' | 'en' = 'en') {
    return renderKit(<WritePrescription {...writtenPage} {...page} />, {
        locale,
    });
}

const withFindings = (...findings: RxFinding[]): Partial<RxWritingPage> => ({
    draft: { ...written, check: { ...clean, findings } },
});

async function lookAtIt() {
    say('POST /console/consults/c1/prescription/preview', { body: preview });
    await userEvent.click(button(en('sign.look')));
    await screen.findByText(en('words.count', { n: 1 }));
}

beforeEach(() => {
    vi.clearAllMocks();
    calls.length = 0;
    answers.clear();
    setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } });
    say('PUT /console/consults/c1/prescription', ({ body }) => ({
        body: {
            ...written,
            ...body,
            version: 'v2',
            lines: (body.lines as RxDraft['lines']).map((line, index) => ({
                ...paracetamol,
                ...line,
                contents: paracetamol.contents,
                key: `saved-${index}`,
                sentence: { bn: 'বাক্য', en: 'The sentence of the server' },
            })),
        },
    }));
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, options: RequestInit = {}) => {
            const { pathname } = new URL(url, 'https://dorodi.test');
            const headers = new Headers(options.headers);
            const call: Call = {
                method: options.method ?? 'GET',
                path: pathname,
                body: options.body
                    ? (JSON.parse(options.body as string) as Call['body'])
                    : {},
                key: headers.get('Idempotency-Key'),
            };
            calls.push(call);
            const answer = answers.get(`${call.method} ${pathname}`)?.(call);

            if (answer === undefined || answer === 'dead') {
                throw new TypeError('no line');
            }

            return new Response(JSON.stringify(answer.body ?? {}), {
                status: answer.status ?? 200,
                headers: { 'Content-Type': 'application/json' },
            });
        }),
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the writing page, %s',
    (_name, { locale, theme }) => {
        it('is axe clean, empty and written', async () => {
            applyTheme(theme);
            const { container, unmount } = open(emptyPage, locale);
            await expectNoAxeViolations(container);
            unmount();
            const full = open(
                withFindings(
                    finding({}),
                    finding({ key: 'b', level: 'stop' }),
                    finding({ key: 'c', level: 'tick', asks: 'in_person' }),
                    finding({ key: 'd', level: 'quiet' }),
                ),
                locale,
            );
            await expectNoAxeViolations(full.container);
        });
    },
);

describe('writing', () => {
    it('keeps patient, illness and medicine out of the title', () => {
        open();
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            /^Prescription$/,
        );
    });

    it('takes a medicine from the list, asks how it is taken, and saves it only when it is whole', async () => {
        say('GET /console/medicines', {
            body: {
                medicines: [
                    {
                        id: 'm1',
                        name: 'PARATEST',
                        contents: paracetamol.contents,
                        strength: '500 mg',
                        form: 'tablet',
                        maker: 'Practice Ltd',
                        never: false,
                        looksLike: ['PARATOST'],
                    },
                    {
                        id: 'm2',
                        name: 'NEVERTEST',
                        contents: [{ id: 'i9', name: 'nevertestine' }],
                        strength: null,
                        form: 'tablet',
                        maker: null,
                        never: true,
                        looksLike: [],
                    },
                ],
                contents: [],
            },
        });
        const user = userEvent.setup();
        open(emptyPage);
        await user.type(
            screen.getByRole('searchbox', { name: en('search.label') }),
            'test{Enter}',
        );
        const hits = await screen.findByRole('list', {
            name: en('search.hits'),
        });
        // Enter took nothing.
        expect(within(hits).getAllByRole('button')).toHaveLength(2);
        expect(hits).toHaveTextContent('Not the same medicine as PARATOST');
        expect(
            within(hits).getByRole('button', { name: /NEVERTEST/ }),
        ).toBeDisabled();

        await user.click(
            within(hits).getByRole('button', { name: /PARATEST/ }),
        );
        await user.click(button(en('line.done')));
        expect(screen.getByText(en('need.amount_missing'))).toBeVisible();
        expect(screen.getByText(en('need.days_missing'))).toBeVisible();
        await new Promise((resolve) => setTimeout(resolve, 2_300));
        expect(sentTo('/console/consults/c1/prescription')).toHaveLength(0);

        await user.type(screen.getByLabelText(en('line.morning')), '১');
        await user.type(screen.getByLabelText(en('line.night')), '1,5');
        await user.type(screen.getByLabelText(en('line.how_long')), '5');
        await user.click(button(en('line.done')));
        await screen.findByText('The sentence of the server', undefined, {
            timeout: 4_000,
        });
        expect(
            sentTo('/console/consults/c1/prescription')[0]!.body.lines,
        ).toMatchObject([
            {
                medicineId: 'm1',
                morning: '1',
                noon: null,
                night: '1.5',
                days: 5,
                unit: 'tablet',
                contentIds: ['i1'],
            },
        ]);
    }, 15_000);

    it('says at once in the field which numbers are taken, in the unit that is counted', async () => {
        const user = userEvent.setup();
        open();
        await user.click(button(en('lines.edit', { name: 'PARATEST' })));
        const long = screen.getByLabelText(en('line.how_long'));
        await user.clear(long);
        await user.type(long, '400');
        expect(screen.getByText('Write a number from 1 to 365.')).toBeVisible();
        expect(long).toHaveAccessibleDescription(
            /Write a number from 1 to 365/,
        );
        await user.click(button(en('line.done')));
        expect(sentTo('/console/consults/c1/prescription')).toHaveLength(0);

        await user.selectOptions(
            screen.getByLabelText(en('line.span')),
            'weeks',
        );
        expect(screen.getByText('Write a number from 1 to 52.')).toBeVisible();
        await user.clear(long);
        await user.type(long, '5');
        expect(screen.queryByText(/Write a number from/)).toBeNull();
    });

    it('empties the length when "until the next visit" is ticked, and takes the same number again', async () => {
        const user = userEvent.setup();
        open();
        await user.click(button(en('lines.edit', { name: 'PARATEST' })));
        const long = () => screen.getByLabelText(en('line.how_long'));
        await user.clear(long());
        await user.type(long(), '5');
        const until = screen.getByRole('checkbox', {
            name: new RegExp(`^${en('line.until_visit')}`),
        });
        await user.click(until);
        await user.click(until);
        expect(long()).toHaveValue('');
        await user.type(long(), '5');
        await user.click(button(en('line.done')));
        await waitFor(
            () =>
                expect(
                    sentTo('/console/consults/c1/prescription')[0]?.body.lines,
                ).toMatchObject([{ days: 5, untilNextVisit: false }]),
            { timeout: 4_000 },
        );
    });

    it('never forgets silently what it could not read when the kind changes', async () => {
        const user = userEvent.setup();
        open();
        await user.click(button(en('lines.edit', { name: 'PARATEST' })));
        const noon = () => screen.getByLabelText(en('line.noon'));
        await user.clear(noon());
        await user.type(noon(), 'half');
        await user.selectOptions(
            screen.getByLabelText(new RegExp(`^${en('line.kind')}`)),
            'weekly',
        );
        expect(noon()).toHaveValue('');
    });

    it('counts a weekly medicine in weeks', async () => {
        const user = userEvent.setup();
        open();
        await user.click(button(en('lines.edit', { name: 'PARATEST' })));
        await user.selectOptions(
            screen.getByLabelText(new RegExp(`^${en('line.kind')}`)),
            'weekly',
        );
        await user.click(screen.getByRole('checkbox', { name: 'Monday' }));
        await user.type(screen.getByLabelText(en('line.how_long')), '4');
        await user.click(button(en('line.done')));
        await waitFor(
            () =>
                expect(
                    sentTo('/console/consults/c1/prescription')[0]?.body.lines,
                ).toMatchObject([{ kind: 'weekly', weekDays: [1], days: 28 }]),
            { timeout: 4_000 },
        );
    });

    it('writes a medicine that is not on the list by its contents, and gives our number', async () => {
        say('GET /console/medicines', {
            body: {
                medicines: [],
                contents: [
                    { id: 'i1', name: 'paracetamol', never: false },
                    { id: 'i9', name: 'nevertestine', never: true },
                ],
            },
        });
        const user = userEvent.setup();
        open(emptyPage);
        await user.click(button(en('search.type')));
        await user.type(
            screen.getByLabelText(new RegExp(`^${en('typed.name')}`)),
            'New brand',
        );
        expect(button(en('typed.go'))).toBeDisabled();
        await user.type(
            screen.getByRole('searchbox', {
                name: new RegExp(en('typed.contents')),
            }),
            'para',
        );
        expect(
            await screen.findByRole('button', { name: /nevertestine/ }),
        ).toBeDisabled();
        await user.click(button('paracetamol'));
        await user.click(button(en('typed.go')));
        // Nothing is guessed for it.
        await user.click(button(en('line.done')));
        expect(screen.getByText(en('need.unit_missing'))).toBeVisible();
        expect(screen.getByText(en('need.route_missing'))).toBeVisible();
    });

    it('shows a serious warning until a reason of ten letters stands there', async () => {
        const user = userEvent.setup();
        open(withFindings(finding({})));
        const reason = screen.getByLabelText(
            new RegExp(`^${en('check.reason').replace('?', '\\?')}`),
        );
        await user.type(reason, 'Short');
        expect(screen.getByText(en('check.reason_short'))).toBeVisible();
        await user.type(reason, ' but good');
        await waitFor(
            () =>
                expect(
                    sentTo('/console/consults/c1/prescription').at(-1)?.body
                        .answers,
                ).toEqual([{ key: 'pair:1|line-1', text: 'Short but good' }]),
            { timeout: 4_000 },
        );
    });

    it('says how many rules were asked, because an empty list is no promise', () => {
        open();
        expect(screen.getByText(en('check.nothing'))).toBeVisible();
        expect(
            screen.getByText(
                en('check.asked', { pairs: 3, contents: 12, pregnancy: 2 }),
            ),
        ).toBeVisible();
    });

    it('asks for age, pregnancy and weight only when the server says so', () => {
        open({
            patient: {
                ...emptyPage.patient,
                asked: { age: true, pregnancy: true, weight: true },
            },
        });
        expect(
            screen.getByRole('radiogroup', {
                name: new RegExp(en('facts.pregnancy')),
            }),
        ).toBeVisible();
        expect(
            screen.getByLabelText(new RegExp(`^${en('facts.age')}`)),
        ).toBeVisible();
    });

    it('does not say anything about something that is hidden, and has no list then', () => {
        const { container } = open();
        expect(container).not.toHaveTextContent(/hidden|private/i);
        expect(screen.queryByText(en('facts.running'))).toBeNull();
    });
});

describe('signing', () => {
    it('shows the words of the server, then signs exactly these once', async () => {
        say('POST /console/prescriptions/p1/sign', {
            body: { signedAt: '2027-01-15T06:12:00Z', wasSignedBefore: false },
        });
        open();
        expect(
            screen.queryByRole('button', { name: en('sign.sign') }),
        ).toBeNull();
        await lookAtIt();
        // Every content by its name, with its own strength where we have one.
        expect(
            screen.getByText(/^paracetamol 500 mg \+ caffeine, /),
        ).toBeVisible();
        await userEvent.dblClick(button(en('sign.sign')));
        const signed = sentTo('/console/prescriptions/p1/sign');
        expect(signed).toHaveLength(1);
        expect(signed[0]!.body).toEqual({
            wordsHash: preview.wordsHash,
            closeReason: null,
        });
        expect(signed[0]!.key).toMatch(/^[0-9a-f-]{36}$/);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('takes the words away when something is typed after the look', async () => {
        open();
        await lookAtIt();
        await userEvent.type(
            screen.getByLabelText(new RegExp(`^${en('diagnosis')}`)),
            ' and cough',
        );
        expect(
            screen.queryByRole('button', { name: en('sign.sign') }),
        ).toBeNull();
        expect(screen.getByText(en('sign.changed'))).toBeVisible();
    });

    it('does not sign with a stop, an open warning or a missing answer', async () => {
        for (const part of [
            { missingFacts: ['allergies'] },
            {
                check: { ...clean, findings: [finding({ level: 'stop' })] },
            },
            { check: { ...clean, findings: [finding({})] } },
            {
                check: {
                    ...clean,
                    findings: [finding({ level: 'tick', asks: 'in_person' })],
                },
            },
        ] as Partial<RxPreview>[]) {
            const { unmount } = open();
            say('POST /console/consults/c1/prescription/preview', {
                body: { ...preview, ...part },
            });
            await userEvent.click(button(en('sign.look')));
            await screen.findByText(en('sign.open'));
            expect(button(en('sign.sign'))).toBeDisabled();
            unmount();
        }
    });

    it('does not sign while the call runs, and says why signing is locked', async () => {
        const { unmount } = open({
            consult: { ...emptyPage.consult, status: 'in_progress' },
        });
        await lookAtIt();
        expect(button(en('sign.sign'))).toBeDisabled();
        expect(screen.getByText(en('sign.after_call'))).toBeVisible();
        unmount();
        open({ missingForSigning: ['no_seal_key'] });
        await lookAtIt();
        expect(button(en('sign.sign'))).toBeDisabled();
        expect(screen.getByText(en('lock.no_seal_key'))).toBeVisible();
    });

    it('asks why when a point of the consult is open', async () => {
        say('POST /console/prescriptions/p1/sign', { body: {} });
        open({
            consult: {
                ...emptyPage.consult,
                openPoints: ['confirmed_age_identity'],
            },
        });
        await lookAtIt();
        expect(
            screen.getByText(
                'You have not ticked that you checked who the patient is and their age.',
            ),
        ).toBeVisible();
        expect(button(en('sign.sign'))).toBeDisabled();
        await userEvent.type(
            screen.getByLabelText(/Some points of the consult are open/),
            'She had to leave',
        );
        await userEvent.click(button(en('sign.sign')));
        expect(sentTo('/console/prescriptions/p1/sign')[0]!.body).toMatchObject(
            { closeReason: 'She had to leave' },
        );
    });

    it('says neither signed nor not signed while nobody knows, asks, and sends the same key again', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({
            advanceTimers: vi.advanceTimersByTime,
        });
        try {
            say('POST /console/prescriptions/p1/sign', 'dead');
            open();
            say('POST /console/consults/c1/prescription/preview', {
                body: preview,
            });
            await user.click(button(en('sign.look')));
            await user.click(
                await screen.findByRole('button', { name: en('sign.sign') }),
            );
            await screen.findByText(en('sign.doubt_unknown'));
            expect(button(en('sign.sign'))).toBeDisabled();
            expect(reload).not.toHaveBeenCalled();

            // The line comes back, and the draft is still a draft.
            say('GET /console/consults/c1/prescription', { body: writtenPage });
            await act(() => vi.advanceTimersByTimeAsync(5_100));
            await screen.findByText(en('sign.doubt_there'));
            await user.click(button(en('sign.sign')));
            const [first, second] = sentTo('/console/prescriptions/p1/sign');
            expect(second!.key).toBe(first!.key);

            // Now it is signed, although this answer got lost too.
            say('GET /console/consults/c1/prescription', {
                body: {
                    ...emptyPage,
                    signed: { prescriptionId: 'p1', version: 1 },
                },
            });
            await act(() => vi.advanceTimersByTimeAsync(5_100));
            await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
        } finally {
            vi.useRealTimers();
        }
    });

    it('asks for the second step when the login is old, and shows a refusal in words', async () => {
        say('POST /console/prescriptions/p1/sign', {
            status: 403,
            body: { code: 'second_step_needed', detail: 'Confirm first' },
        });
        const { unmount } = open();
        await lookAtIt();
        await userEvent.click(button(en('sign.sign')));
        expect(await screen.findByRole('alertdialog')).toHaveTextContent(
            w('en', 'auth.confirm_it_is_you'),
        );
        unmount();

        say('POST /console/prescriptions/p1/sign', {
            status: 409,
            body: {
                code: 'changed_since_preview',
                detail: 'Something changed',
            },
        });
        open();
        await lookAtIt();
        await userEvent.click(button(en('sign.sign')));
        expect(await screen.findByText('Something changed')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: en('sign.sign') }),
        ).toBeNull();
    });
});

describe('after the signature, and without one', () => {
    const signed: RxWritingPage['signed'] = {
        prescriptionId: 'p1',
        number: 'RX-2027-000001',
        version: 1,
        status: 'signed',
        signedAt: '2027-01-15T06:12:00Z',
        cancelledAt: null,
        actions: written.actions,
    };

    it('offers a change and a stop, and no field to write in', async () => {
        say('POST /console/prescriptions/p1/cancel', { body: {} });
        open({ draft: null, refusal: 'signed', signed });
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(button(en('signed.change'))).toBeVisible();
        await userEvent.click(button(en('signed.stop')));
        const dialog = await screen.findByRole('alertdialog');
        expect(dialog).toHaveTextContent(en('signed.stop_hint'));
        await userEvent.type(
            within(dialog).getByRole('textbox'),
            'She has an allergy',
        );
        await userEvent.click(
            within(dialog).getByRole('button', { name: en('signed.stop') }),
        );
        await waitFor(() => expect(reload).toHaveBeenCalled());
        expect(sentTo('/console/prescriptions/p1/cancel')[0]!.body).toEqual({
            reason: 'She has an allergy',
        });
    });

    it('says while a change is written that the old one still counts', () => {
        open({
            signed: { ...signed, status: 'signed' },
            draft: { ...written, versionNo: 2, changeReason: 'Too much' },
        });
        expect(screen.getByText(en('signed.still_valid'))).toBeVisible();
        expect(button(en('signed.stop'))).toBeVisible();
        expect(
            screen.queryByRole('button', { name: en('signed.change') }),
        ).toBeNull();
    });

    it('offers "the call could not give care" only when our office has found it so', () => {
        const { unmount } = open(emptyPage);
        expect(
            screen.queryByRole('button', { name: en('end.unable') }),
        ).toBeNull();
        expect(
            screen.getByText(en('end.office', { phone: '09612345678' })),
        ).toBeVisible();
        unmount();
        open({
            ...emptyPage,
            consult: { ...emptyPage.consult, outcome: 'not_enough' },
        });
        expect(button(en('end.unable'))).toBeVisible();
    });

    it.each(['too_late', 'money_goes_back', 'closed_without_care'])(
        'says why nothing can be written: %s',
        (refusal) => {
            open({ draft: null, refusal });
            expect(screen.getByText(en(`refusal.${refusal}`))).toBeVisible();
            expect(screen.queryByRole('textbox')).toBeNull();
        },
    );
});
