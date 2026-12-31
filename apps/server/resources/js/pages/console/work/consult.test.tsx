// The workspace of a consult (plan-WP-19 decisions 4 to 9): four parts that stand in the page all the while, the notes that are saved
// before the consult is closed, and the record of the patient beside the call.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type * as Json from '@/kit/admin/request-json';
import { besideAnswer, doctorPage } from '@/kit/call/samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { WorkPage } from '@/types/work-pages';
import Workspace from './consult';
import {
    history,
    referral,
    shelf,
    signedNotes,
    workPage,
} from '@/kit/test/work-samples';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));
vi.mock('@/kit/call/live', () => ({ default: () => null }));
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

const en = (key: string, values = {}) => w('en', `work_page.${key}`, values);
const answer = (data: unknown) => ({ ok: true, status: 200, data });
const sent = (url: string) =>
    requestJson.mock.calls.filter(([address]) => address === url);

function show(page: Partial<WorkPage> = {}, locale: 'bn' | 'en' = 'en') {
    return renderKit(<Workspace {...workPage} {...page} />, { locale });
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Farhana Haque' } } });
    requestJson.mockImplementation(async (url: string) =>
        url === workPage.consult.urls.history
            ? answer(history)
            : url.endsWith('/state')
              ? answer(doctorPage.state)
              : (besideAnswer(url) ??
                answer({ ...workPage.notes, state: doctorPage.state })),
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the workspace, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['while they talk', {}],
            ['with signed notes', { call: null, notes: signedNotes }],
        ] as const)('%s: axe clean', async (_when, page) => {
            applyTheme(theme);
            const { container } = show(page as Partial<WorkPage>, locale);
            await screen.findByText(/Penicillin/);
            await expectNoAxeViolations(container);
        });
    },
);

it('keeps all four parts in the page, whichever is chosen on a phone', async () => {
    show();
    await screen.findByText(/Penicillin/);
    const tab = (part: string) =>
        screen.getByRole('button', { name: en(`part.${part}`) });
    expect(tab('call')).toHaveAttribute('aria-pressed', 'true');
    await userEvent.click(tab('notes'));

    expect(tab('notes')).toHaveAttribute('aria-pressed', 'true');
    for (const part of ['call', 'patient', 'notes', 'prescription']) {
        expect(document.getElementById(`work-${part}`)).not.toBeNull();
    }
    expect(document.getElementById('work-notes')).not.toHaveClass(
        'max-lg:hidden',
    );
    expect(document.getElementById('work-call')).toHaveClass('max-lg:hidden');
});

it('has nothing to write before the two have talked', async () => {
    show({ writing: null, notes: null });
    await screen.findByText(/Penicillin/);

    expect(screen.getAllByText(en('not_yet')).length).toBeGreaterThan(0);
    expect(screen.queryByLabelText(new RegExp(en('notes.plan')))).toBeNull();
});

it('offers to send the patient on only when the server says so', () => {
    const { unmount } = show();
    const name = en('refer.open');
    expect(screen.queryByRole('button', { name })).toBeNull();
    unmount();
    show({ consult: { ...workPage.consult, referral } });

    expect(screen.getByRole('button', { name })).toBeInTheDocument();
});

it('asks for no record that is not open to this doctor', () => {
    show({
        consult: {
            ...workPage.consult,
            urls: { ...workPage.consult.urls, history: null },
        },
    });

    expect(screen.getByText(en('patient.no_consent'))).toBeInTheDocument();
    expect(sent('/console/consults/c1/history')).toHaveLength(0);
});

describe('the notes', () => {
    it('go to the server when the doctor leaves the field', async () => {
        show();
        await userEvent.type(
            screen.getByLabelText(new RegExp(en('notes.plan'))),
            'Rest',
        );
        await userEvent.tab();

        await waitFor(() =>
            expect(sent('/console/consults/c1/notes')).toHaveLength(1),
        );
        expect(sent('/console/consults/c1/notes')[0]![1]).toMatchObject({
            method: 'PUT',
            body: { version: null, plan: 'Rest' },
        });
    });

    it('show who signed what, and a correction needs a reason', async () => {
        show({ call: null, notes: signedNotes });
        expect(screen.getByText('Fever for three days')).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', { name: en('notes.correct') }),
        );
        const sign = screen.getByRole('button', {
            name: en('notes.sign_correction'),
        });
        expect(sign).toBeDisabled();
        await userEvent.type(
            screen.getByLabelText(new RegExp(en('notes.reason'))),
            'The plan was missing',
        );
        await userEvent.click(sign);

        await waitFor(() =>
            expect(sent('/console/consults/c1/notes/correct')).toHaveLength(1),
        );
        const [, call] = sent('/console/consults/c1/notes/correct')[0]!;
        expect(call.body).toMatchObject({
            version: 'n2',
            subjective: 'Fever for three days',
            reason: 'The plan was missing',
        });
        expect(call.headers['Idempotency-Key']).toBeTruthy();
        await waitFor(() =>
            expect(reload).toHaveBeenCalledWith(
                expect.objectContaining({ only: ['notes'] }),
            ),
        );
    });
});

describe('the record of the patient', () => {
    it('opens an old prescription in a sheet beside the call', async () => {
        show();
        const url = '/console/consults/c1/history/prescriptions/p1';
        const open = await screen.findByRole('button', {
            name: en('patient.open_one', { name: 'RX-26-000001' }),
        });
        requestJson.mockResolvedValueOnce({ ok: false, status: 404 });
        await userEvent.click(open);

        const sheet = await screen.findByRole('dialog');
        expect(
            await within(sheet).findByText(en('patient.paper_failed')),
        ).toBeInTheDocument();
        expect(sent(url)).toHaveLength(1);
    });

    it('brings the next ones when asked', async () => {
        show();
        const more = await screen.findByRole('button', {
            name: en('patient.more'),
        });
        requestJson.mockResolvedValueOnce(
            answer({
                data: [
                    {
                        ...history.prescriptions.data[0],
                        id: 'p2',
                        number: 'RX-26-000002',
                        diagnosis: 'Cough',
                    },
                ],
                nextCursor: null,
            }),
        );
        await userEvent.click(more);

        expect(await screen.findByText('Cough')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: en('patient.more') }),
        ).toBeNull();
    });
});

describe('the templates', () => {
    const shelfWord = (key: string, values = {}) =>
        w('en', `work_shelf.${key}`, values);
    const openShelf = async (at: number) => {
        await userEvent.click(
            screen.getAllByRole('button', { name: shelfWord('open') })[at]!,
        );

        return screen.findByRole('dialog');
    };

    it('bring their lines into the draft, and name what is gone', async () => {
        show();
        requestJson.mockResolvedValueOnce(answer(shelf));
        const sheet = await openShelf(1);
        expect(within(sheet).queryByText('Check-up')).toBeNull();
        requestJson.mockResolvedValueOnce(
            answer({
                kind: 'prescription',
                lines: [],
                gone: ['OLDTEST'],
                adviceBn: null,
                adviceEn: 'Drink water',
                followUpAfterDays: 7,
                tests: [{ name: 'CBC', note: null }],
                note: null,
            }),
        );
        await userEvent.click(
            await within(sheet).findByRole('button', {
                name: shelfWord('take_one', { name: 'Fever' }),
            }),
        );

        expect(await screen.findByText('CBC')).toBeInTheDocument();
        expect(
            screen.getByText(shelfWord('gone', { names: 'OLDTEST' })),
        ).toBeInTheDocument();
        expect(screen.getByDisplayValue(/Drink water/)).toBeInTheDocument();
        expect(sent('/console/templates/t1/take')).toHaveLength(1);
    });

    it('open a favourite in the editor, where the doctor reads it first', async () => {
        show();
        requestJson.mockResolvedValueOnce(answer(shelf));
        const sheet = await openShelf(1);
        await userEvent.click(
            await within(sheet).findByRole('button', {
                name: shelfWord('take_one', { name: 'PARATEST' }),
            }),
        );

        expect(
            await screen.findByText(w('en', 'rx_page.sign.line_open')),
        ).toBeInTheDocument();
    });

    it('keep a prescription under a name, without the diagnosis', async () => {
        show();
        await userEvent.click(
            screen.getAllByRole('button', { name: shelfWord('save') })[1]!,
        );
        const sheet = await screen.findByRole('dialog');
        await userEvent.type(
            within(sheet).getByLabelText(new RegExp(shelfWord('name'))),
            'Fever',
        );
        requestJson.mockResolvedValueOnce({
            ok: false,
            status: 422,
            code: 'name_taken',
            errors: { name: 'You have it already.' },
            message: null,
        });
        await userEvent.click(
            within(sheet).getByRole('button', { name: shelfWord('keep') }),
        );
        requestJson.mockResolvedValueOnce(answer({ id: 't1' }));
        await userEvent.click(
            await within(sheet).findByRole('button', {
                name: shelfWord('replace'),
            }),
        );

        expect(
            await screen.findByText(shelfWord('kept', { name: 'Fever' })),
        ).toBeInTheDocument();
        const { body } = sent('/console/templates')[1]![1];
        expect(body).toMatchObject({
            kind: 'prescription',
            name: 'Fever',
            replaces: true,
        });
        expect(body).not.toHaveProperty('diagnosis');
        expect(body).not.toHaveProperty('facts');
        expect(body.lines[0]).not.toHaveProperty('priorPaperId');
    });
});
