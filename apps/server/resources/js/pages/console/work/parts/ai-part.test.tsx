// The proposals of the AI in the workspace (plan-WP-20 decisions 17 to 20): closed until the doctor opens them, each line with what was
// said, taken one by one and only by the doctor, and a page that is whole without them.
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
import type * as Json from '@/kit/admin/request-json';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { workAi } from '@/kit/test/work-samples';
import type { WorkAi, WorkNoteWords } from '@/types/work-pages';
import { NoteProposals, RxProposals } from './ai-part';
import { LOOK_AGAIN_MS, useAi } from './use-ai';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));

const URL_OF = '/console/consults/c1/work/ai';
const en = (key: string, values = {}) => w('en', `ai.work.${key}`, values);
const answer = (data: unknown, status = 200) => ({ ok: true, status, data });
const no = (status: number, message: string | null = null) => ({
    ok: false,
    status,
    errors: {},
    code: null,
    message,
});
const onChange = vi.fn();
const change = vi.fn();
const onLine = vi.fn();
const NOTE: WorkNoteWords = {
    subjective: 'Pain',
    objective: '',
    assessment: '',
    plan: '',
};

function Page({ url }: { url: string | null }) {
    const hook = useAi(url, 'ended');

    return (
        <main>
            <NoteProposals hook={hook} input={NOTE} onChange={onChange} />
            <RxProposals
                hook={hook}
                input={{ tests: [] } as never}
                change={change}
                onLine={onLine}
            />
        </main>
    );
}

const show = (locale: 'bn' | 'en' = 'en', url: string | null = URL_OF) =>
    renderKit(<Page url={url} />, { locale });
const part = (kind: string) =>
    screen.findByRole('region', { name: en(`title.${kind}`) });
async function opened(kind: string) {
    const region = await part(kind);
    await userEvent.click(
        within(region).getByRole('button', { name: en('open') }),
    );

    return region;
}
const line = (region: HTMLElement, words: string) =>
    within(region)
        .getAllByRole('listitem')
        .find((one) => one.textContent?.includes(words)) as HTMLElement;
const posts = () =>
    requestJson.mock.calls.filter(([, call]) => call?.method === 'POST');

let now: WorkAi = workAi;

beforeEach(() => {
    vi.clearAllMocks();
    now = workAi;
    requestJson.mockImplementation(async (url: string, call) =>
        call?.method === 'POST'
            ? url.endsWith('/again')
                ? answer({ asked: true }, 202)
                : answer({
                      id: url.split('/').at(-2),
                      version: 'v2',
                      decision: call.body.decision,
                  })
            : answer(now),
    );
});

afterEach(() => vi.useRealTimers());

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the proposals, %s',
    (_name, { locale, theme }) => {
        it('axe clean, all of them open', async () => {
            applyTheme(theme);
            const { baseElement } = show(locale);
            for (const button of await screen.findAllByRole('button', {
                name: w(locale, 'ai.work.open'),
            })) {
                await userEvent.click(button);
            }
            await expectNoAxeViolations(baseElement as HTMLElement);
        });
    },
);

it('says how many there are, and opens nothing by itself', async () => {
    show();
    const region = await part('soap');
    expect(within(region).getByRole('status').textContent).toBe(
        en('ready', { n: 1 }),
    );
    expect(screen.queryByText('Pain under the ribs')).toBeNull();
    expect(onChange).not.toHaveBeenCalled();
});

it('puts a line into its field under what stands there, once the server has the decision', async () => {
    show();
    const region = await opened('soap');
    await userEvent.click(
        within(region).getByRole('button', { name: en('take') }),
    );
    expect(onChange).toHaveBeenCalledExactlyOnceWith(
        'subjective',
        'Pain\nPain under the ribs',
        'd-soap',
    );
    expect(posts()[0][0]).toBe(`${URL_OF}/items/i1/decision`);
    expect(posts()[0][1].body).toEqual({ decision: 'kept', version: 'v1' });
    expect(within(region).getByText(en('decision.kept'))).toBeVisible();
});

it('puts nothing anywhere when the server refuses, and says why', async () => {
    show();
    const region = await opened('soap');
    requestJson.mockImplementation(async (_url: string, call) =>
        call?.method === 'POST' ? no(409, 'Closed.') : answer(now),
    );
    await userEvent.click(
        within(region).getByRole('button', { name: en('take') }),
    );
    expect((await screen.findAllByText('Closed.')).length).toBeGreaterThan(0);
    expect(onChange).not.toHaveBeenCalled();
});

it('opens a medicine of our list in the editor with the days alone, and offers no other', async () => {
    show();
    const region = await opened('prescription');
    const names = within(region)
        .getAllByRole('button')
        .filter((one) => one.textContent === en('take_medicine'));
    expect(names).toHaveLength(1);
    await userEvent.click(names[0]);
    expect(onLine).toHaveBeenCalledTimes(1);
    expect(onLine.mock.calls[0][0]).toMatchObject({
        name: 'SAMPLE PARAX',
        days: 5,
        morning: null,
        noon: null,
        night: null,
    });
    expect(change.mock.calls[0][0]({ lines: [] })).toEqual({
        aiDraftId: 'd-prescription',
        lines: [],
    });
});

it('takes a line with a gap only when the doctor has filled it', async () => {
    show();
    const region = await opened('care_plan');
    expect(
        within(region).queryByRole('button', { name: en('take') }),
    ).toBeNull();
    await userEvent.click(
        within(region).getByRole('button', { name: en('change') }),
    );
    const put = within(region).getByRole('button', {
        name: en('take_changed'),
    });
    expect(put).toBeDisabled();
    const own = within(region).getByRole('textbox');
    await userEvent.clear(own);
    await userEvent.type(own, 'Come after 7 days');
    await userEvent.click(put);
    expect(posts()[0][1].body.decision).toBe('edited');
    expect(change.mock.calls[0][0]({ adviceBn: 'Rest', tests: [] })).toEqual({
        adviceBn: 'Rest\nCome after 7 days',
        aiDraftId: 'd-prescription',
        tests: [],
    });
});

it('says what was not heard clearly, and who was not heard naming it', async () => {
    show();
    const region = await opened('prescription');
    const parax = line(region, 'Sample Parax');
    expect(within(parax).getByText(en('not_clear'))).toBeVisible();
    const patients = line(region, 'Sample Nobody');
    expect(within(patients).getByText(en('not_by_doctor'))).toBeVisible();
    expect(within(patients).getByText(en('not_in_list'))).toBeVisible();
});

it('never offers a medicine the doctor may have forbidden, and shows the sentence', async () => {
    show();
    const region = await opened('prescription');
    const stopped = line(region, 'Sample Stop');
    expect(within(stopped).getByText(en('not_to_take'))).toBeVisible();
    expect(stopped.textContent).toContain('Sample Stop ar khaben na');
    expect(
        within(stopped)
            .getAllByRole('button')
            .map((one) => one.textContent),
    ).toEqual([en('drop')]);
});

it('keeps what is being read until the doctor asks for the newer ones', async () => {
    show();
    const region = await opened('soap');
    now = {
        ...workAi,
        drafts: {
            ...workAi.drafts,
            soap: {
                ...workAi.drafts.soap,
                items: [
                    { ...workAi.drafts.soap.items[0], id: 'i9', text: 'Newer' },
                ],
            },
        },
    };
    await userEvent.click(
        within(region).getByRole('button', { name: en('again', { n: 3 }) }),
    );
    expect(await within(region).findByText(en('newer'))).toBeVisible();
    expect(within(region).queryByText('Newer')).toBeNull();
    await userEvent.click(
        within(region).getByRole('button', { name: en('show_newer') }),
    );
    expect(within(region).getByText('Newer')).toBeVisible();
});

it('looks again while something is written, and stops when all is there', async () => {
    vi.useFakeTimers();
    now = { ...workAi, state: 'hearing' };
    show();
    await act(() => vi.advanceTimersByTimeAsync(0));
    expect(screen.getByText(en('state.hearing'))).toBeVisible();
    now = workAi;
    await act(() => vi.advanceTimersByTimeAsync(LOOK_AGAIN_MS));
    expect(requestJson).toHaveBeenCalledTimes(2);
    await act(() => vi.advanceTimersByTimeAsync(5 * LOOK_AGAIN_MS));
    expect(requestJson).toHaveBeenCalledTimes(2);
});

it('is not there at all without the AI', async () => {
    const { container } = show('en', null);
    expect(container.textContent).toBe('');
    expect(requestJson).not.toHaveBeenCalled();
    requestJson.mockResolvedValue(no(500));
    show();
    await waitFor(() => expect(requestJson).toHaveBeenCalledTimes(1));
    expect(container.textContent).toBe('');
});

it('lets a closed consult be read and nothing be taken', async () => {
    now = { ...workAi, mayDecide: false };
    show();
    const region = await opened('soap');
    expect(
        within(region)
            .getAllByRole('button')
            .map((one) => one.textContent),
    ).toEqual([en('close')]);
});

it('reads the text of the call only when it is opened, page by page', async () => {
    show();
    await part('soap');
    const said = (id: string, text: string) => ({
        id,
        speaker: 'patient',
        atMs: 754_000,
        text,
    });
    requestJson.mockImplementation(async (url: string) =>
        answer(
            url.includes('cursor')
                ? { practice: true, data: [said('2', 'Two')], nextCursor: null }
                : { practice: true, data: [said('1', 'One')], nextCursor: 'c' },
        ),
    );
    await userEvent.click(
        screen.getByRole('button', { name: en('talk.open') }),
    );
    const sheet = await screen.findByRole('dialog');
    expect(await within(sheet).findByText(/One/)).toHaveTextContent(
        'Patient 12:34 One',
    );
    await userEvent.click(
        within(sheet).getByRole('button', { name: en('talk.more') }),
    );
    expect(await within(sheet).findByText(/Two/)).toBeVisible();
    expect(within(sheet).getByText(/One/)).toBeVisible();
});
