// The board of the shift (DC-19, plan-WP-19 decision 20): counts for a duty doctor, names for the supervisor, the form after a reason.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { requestJson } from '@/kit/admin/request-json';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { DutyBoardPage, FormAnswer } from '@/types/queue-pages';
import DutyBoard from './board';
import { hasDoctor, waits } from './samples';

vi.mock('@/kit/admin/request-json', () => ({ requestJson: vi.fn() }));
vi.mock('@/kit/queue/live', () => ({ LiveBoard: () => null }));
const asked = vi.mocked(requestJson);
const word = (key: string, values = {}) => w('en', `duty_desk.${key}`, values);

const doctor: DutyBoardPage = {
    shift: { id: 's-1', endsAt: '2027-01-15T11:00:00Z' },
    serverNow: '2027-01-15T06:00:00Z',
    counts: { waiting: 3, offered: 1, assigned: 2, doctors: 4 },
    hasOffer: false,
    isSupervisor: false,
    members: [],
    rows: [],
    hasMore: false,
    reasonMin: 20,
    reasonMax: 500,
    deskUrl: '/console/duty',
    lineUrl: null,
};
const supervisor: DutyBoardPage = {
    ...doctor,
    isSupervisor: true,
    members: [
        { id: 'd-1', name: 'Dr. One', status: 'available' },
        { id: 'd-2', name: 'Dr. Two', status: 'busy' },
    ],
    rows: [waits, hasDoctor],
    hasMore: true,
    lineUrl: '/console/duty/queue',
};
const form: FormAnswer = {
    questions: [
        {
            id: 'q1',
            type: 'text',
            labelBn: 'কী সমস্যা?',
            labelEn: 'What is wrong?',
            required: true,
            options: [],
        },
    ],
    answers: [{ question: 'q1', answer: 'A cough for a week' }],
    voice: null,
};
const REASON = 'The patient called and asks what they wrote.';

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        { auth: { user: { name: 'Shift Leader' } } },
        '/console/duty/board',
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the board, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['a doctor', doctor],
            ['the supervisor', supervisor],
            ['nobody waits', { ...supervisor, rows: [], members: [] }],
            ['no shift', { ...doctor, shift: null }],
        ])('is axe clean: %s', async (_case, props) => {
            applyTheme(theme);
            const { container } = renderKit(<DutyBoard {...props} />, {
                locale,
            });
            await expectNoAxeViolations(container);
        });
    },
);

it('shows a duty doctor numbers and no patient', () => {
    renderKit(<DutyBoard {...doctor} hasOffer />, { locale: 'en' });

    expect(screen.getByText(word('board.has_offer'))).toBeInTheDocument();
    expect(
        within(
            screen.getByText(word('board.waiting')).parentElement!,
        ).getByText('3'),
    ).toBeInTheDocument();
    expect(screen.queryByText(word('board.members'))).toBeNull();
    expect(screen.queryByText(word('board.patients'))).toBeNull();
});

it('gives the supervisor the form only after a reason, and forgets it when it is closed', async () => {
    asked.mockResolvedValue({ ok: true, status: 200, data: form });
    renderKit(<DutyBoard {...supervisor} />, { locale: 'en' });
    expect(screen.getByText('Dr. Two')).toBeInTheDocument();
    await userEvent.click(
        screen.getByRole('button', {
            name: word('line.of', {
                action: word('form.read'),
                name: 'Rahima Begum',
            }),
        }),
    );
    const part = within(
        screen.getByRole('region', {
            name: word('form.title', { name: 'Rahima Begum' }),
        }),
    );
    await userEvent.type(part.getByRole('textbox'), 'too short');
    await userEvent.click(
        part.getByRole('button', { name: word('form.read') }),
    );
    expect(asked).not.toHaveBeenCalled();
    expect(
        part.getByText(word('form.reason_short', { count: 20 })),
    ).toBeInTheDocument();

    await userEvent.clear(part.getByRole('textbox'));
    await userEvent.type(part.getByRole('textbox'), REASON);
    await userEvent.click(
        part.getByRole('button', { name: word('form.read') }),
    );
    expect(asked).toHaveBeenCalledWith(waits.formUrl, {
        body: { reason: REASON },
    });
    expect(await screen.findByText('A cough for a week')).toBeInTheDocument();
    expect(screen.getByText(word('form.no_voice'))).toBeInTheDocument();

    await userEvent.click(
        part.getByRole('button', { name: word('form.close') }),
    );
    expect(screen.queryByText('A cough for a week')).toBeNull();
});

it('says so when the form cannot be opened', async () => {
    asked.mockResolvedValue({
        ok: false,
        status: 404,
        errors: {},
        code: null,
        message: null,
    });
    renderKit(<DutyBoard {...supervisor} rows={[waits]} />, { locale: 'en' });
    await userEvent.click(
        screen.getByRole('button', { name: new RegExp(word('form.read')) }),
    );
    await userEvent.type(screen.getByRole('textbox'), REASON);
    await userEvent.click(
        screen.getByRole('button', { name: word('form.read') }),
    );

    expect(await screen.findByText(word('form.failed'))).toBeInTheDocument();
});
