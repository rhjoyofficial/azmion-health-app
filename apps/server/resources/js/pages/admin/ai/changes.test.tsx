// The two pages of the medical lead about the AI (plan-WP-20 decision 21 and the routes of 20b).
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type * as Json from '@/kit/admin/request-json';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { workAi } from '@/kit/test/work-samples';
import AiChanges from './changes';
import AiOfConsult from './consult';
import { aiChanges } from './samples';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));

const say = (key: string) => w('en', key);
const consult = (
    <AiOfConsult
        openUrl="/admin/consults/c1/ai"
        reasonMinChars={10}
        case={{ kind: 'complaint', id: 'k1' }}
    />
);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Nadia Office' } } });
    requestJson.mockResolvedValue({
        ok: true,
        status: 200,
        data: {
            ai: { ...workAi, mayDecide: false },
            talk: {
                practice: true,
                data: [
                    { id: '1', speaker: 'doctor', atMs: 1000, text: 'Rest' },
                ],
                nextCursor: null,
            },
        },
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the pages of the medical lead, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['the numbers', <AiChanges key="changes" {...aiChanges} />],
            ['one consult', consult],
        ])('%s are axe clean', async (_what, page) => {
            applyTheme(theme);
            const { container } = renderKit(page, { locale });
            await expectNoAxeViolations(container);
        });
    },
);

it('shows the numbers and what a high one can mean', () => {
    renderKit(<AiChanges {...aiChanges} />);
    expect(screen.getByText(say('admin_ai.changes.tired'))).toBeVisible();
    expect(screen.getByText(/taken 61 · changed 12 · left 7/)).toBeVisible();
});

it('asks for a reason first, then shows and lets nothing be taken', async () => {
    renderKit(consult);
    const open = screen.getByRole('button', {
        name: say('admin_ai.consult.open'),
    });
    await userEvent.type(screen.getByRole('textbox'), 'Too short');
    expect(open).toBeDisabled();
    await userEvent.type(screen.getByRole('textbox'), ' no more');
    await userEvent.click(open);
    expect(requestJson).toHaveBeenCalledExactlyOnceWith(
        '/admin/consults/c1/ai',
        {
            method: 'POST',
            body: {
                reason: 'Too short no more',
                case: 'complaint',
                case_id: 'k1',
            },
        },
    );
    expect(await screen.findByText('Rest')).toBeVisible();
    for (const button of screen.getAllByRole('button', {
        name: say('ai.work.open'),
    })) {
        await userEvent.click(button);
    }
    expect(screen.getByText('Pain under the ribs')).toBeVisible();
    for (const word of ['take', 'take_medicine', 'change', 'drop']) {
        expect(
            screen.queryByRole('button', { name: say(`ai.work.${word}`) }),
        ).toBeNull();
    }
});

it('says how to get what was said, when no case was named', async () => {
    requestJson.mockResolvedValue({
        ok: true,
        status: 200,
        data: { ai: { ...workAi, mayDecide: false }, talk: null },
    });
    renderKit(
        <AiOfConsult
            openUrl="/admin/consults/c1/ai"
            reasonMinChars={10}
            case={null}
        />,
    );
    await userEvent.type(screen.getByRole('textbox'), 'A long enough reason');
    await userEvent.click(
        screen.getByRole('button', { name: say('admin_ai.consult.open') }),
    );
    expect(
        await screen.findByText(say('admin_ai.consult.talk_shut')),
    ).toBeVisible();
    expect(screen.queryByText(say('ai.work.talk.empty'))).toBeNull();
});
