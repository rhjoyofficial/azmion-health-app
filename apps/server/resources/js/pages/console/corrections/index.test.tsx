// "Please correct my record" (plan-WP-19 decision 27): the doctor corrects the signed paper and says so, or says no with the reason.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, pageOf } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { CorrectionRow } from '@/types/accounts-pages';
import Corrections from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
type Options = {
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};
const lastPost = () => post.mock.lastCall?.[2] as unknown as Options;
const word = (key: string, values = {}) =>
    w('en', `corrections.${key}`, values);
const row: CorrectionRow = {
    requestId: 'r1',
    patient: 'Rahima Begum',
    details: 'The paper says left knee, it was the right one.',
    askedAt: '2027-01-15T05:00:00Z',
    dueAt: '2027-02-14T05:00:00Z',
    papers: [
        { at: '2027-01-10T05:00:00Z', url: '/console/consults/c1/work' },
        { at: '2027-01-02T05:00:00Z', url: '/console/consults/c2/work' },
    ],
    answerUrl: '/console/corrections/r1',
};
const send = () =>
    userEvent.click(screen.getByRole('button', { name: word('send') }));

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        { auth: { user: { name: 'Dr. One' } } },
        '/console/corrections',
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the requests, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['one waits', [row]],
            ['none', []],
            ['switched off', [{ ...row, answerUrl: null }]],
        ])('is axe clean: %s', async (_case, rows) => {
            applyTheme(theme);
            const { container } = renderKit(
                <Corrections requests={pageOf(rows)} />,
                { locale },
            );
            await expectNoAxeViolations(container);
        });
    },
);

it('leads to the consults, and asks for an answer and the words before it sends', async () => {
    renderKit(<Corrections requests={pageOf([row])} />, { locale: 'en' });
    expect(screen.getByText(row.details)).toBeInTheDocument();
    expect(
        screen
            .getAllByRole('link')
            .map((link) => link.getAttribute('href'))
            .filter((href) => href?.endsWith('/work')),
    ).toEqual(row.papers.map((paper) => paper.url));

    await send();
    expect(post).not.toHaveBeenCalled();
    expect(screen.getByText(word('answer_missing'))).toBeInTheDocument();
    expect(
        screen.getByText(word('words_short', { count: 10 })),
    ).toBeInTheDocument();
});

it('sends the answer once, and says when no correction was signed yet', async () => {
    renderKit(<Corrections requests={pageOf([row])} />, { locale: 'en' });
    await userEvent.click(
        screen.getByRole('radio', { name: word('answer.corrected') }),
    );
    await userEvent.type(
        screen.getByRole('textbox'),
        'I wrote the right knee now.',
    );
    await send();
    await send();
    expect(post).toHaveBeenCalledExactlyOnceWith(
        row.answerUrl,
        { answer: 'corrected', words: 'I wrote the right knee now.' },
        expect.anything(),
    );

    act(() => {
        lastPost().onError?.({ answer: 'Correct it in the consult first.' });
        lastPost().onFinish?.();
    });
    expect(
        screen.getByText('Correct it in the consult first.'),
    ).toBeInTheDocument();
    expect(screen.getByRole('textbox')).toHaveValue(
        'I wrote the right knee now.',
    );
});

it('takes no answer while the patient has switched the account off', () => {
    renderKit(
        <Corrections requests={pageOf([{ ...row, answerUrl: null }])} />,
        {
            locale: 'en',
        },
    );
    expect(screen.getByText(word('off'))).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: word('send') })).toBeNull();
});
