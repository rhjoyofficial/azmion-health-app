// The contents of medicines (plan-WP-17 decision 10): forbidding says first what goes along, everything else is a question for another person.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    RxContentRow,
    RxContentQuestion,
    RxContentsPageProps,
} from '@/types/prescriptions-pages';
import ContentsIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const free: RxContentRow = {
    id: 'c1',
    name: 'alphadol',
    otherNames: ['alfadol'],
    groups: ['test group'],
    neverRemote: false,
    source: null,
    ofTheLaw: false,
    openUrl: '/admin/contents?open=c1',
};
const forbidden: RxContentRow = {
    ...free,
    id: 'c2',
    name: 'betadol',
    otherNames: [],
    groups: [],
    neverRemote: true,
    source: 'The schedule, item 9',
    ofTheLaw: true,
    openUrl: '/admin/contents?open=c2',
};
const question: RxContentQuestion = {
    id: 'q1',
    kind: 'other_name',
    name: 'alfadol',
    content: 'alphadol',
    group: null,
    holdsForbiddenName: true,
    reason: 'The British spelling',
    source: 'A book, page 12',
    askedBy: 'Nadia Rahman',
    askedAt: '2026-12-10T10:00:00Z',
    mine: false,
    answerUrl: '/admin/content-questions/q1/answer',
};
const props: RxContentsPageProps = {
    contents: pageOf([free, forbidden]),
    questions: [question, { ...question, id: 'q2', mine: true }],
    moreQuestions: false,
    signingWaitsFor: ['no_seal_key', 'open_questions'],
    opened: null,
    actions: { ask: '/admin/content-questions' },
};
const en = (key: string, values = {}) => w('en', `rx_contents.${key}`, values);
const button = (name: string) => screen.getByRole('button', { name });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/contents', {
        permissions: ['prescriptions.medicine_rules.edit'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the contents, %s',
    (_name, look) => {
        it('shows the list and the questions without an axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<ContentsIndex {...props} />, {
                locale: look.locale,
            });

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                w(look.locale, 'rx_contents.title'),
            );
            expect(container).not.toHaveTextContent('rx_contents.');
            await expectNoAxeViolations(container);
        });
    },
);

describe('what the office does', () => {
    it('says what still keeps the doctors from signing', () => {
        const { rerender } = renderKit(<ContentsIndex {...props} />);
        expect(screen.getByText(en('signing.no_seal_key'))).toBeInTheDocument();
        rerender(<ContentsIndex {...props} signingWaitsFor={[]} />);
        expect(screen.queryByText(en('signing.title'))).toBeNull();
    });

    it('says what is forbidden along with a content before it sends anything', async () => {
        const user = userEvent.setup();
        renderKit(<ContentsIndex {...props} />);

        await user.click(button(en('forbid.of', { name: 'alphadol' })));
        expect(post).not.toHaveBeenCalled();
        expect(get.mock.calls[0]?.[0]).toBe('/admin/contents?open=c1');
        act(() => {
            get.mock.calls[0]?.[2]?.onSuccess?.({
                props: {
                    opened: {
                        id: 'c1',
                        name: 'alphadol',
                        goesAlong: ['alphadol sulphate'],
                        forbidUrl: '/admin/contents/c1/forbid',
                    },
                },
            } as never);
        });

        const sheet = await screen.findByRole('dialog');
        expect(sheet).toHaveTextContent('alphadol sulphate');
        await user.type(
            within(sheet).getByRole('textbox', {
                name: new RegExp(en('field.source').replace('?', '\\?')),
            }),
            'A letter',
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: new RegExp(w('en', 'admin_common.reason.label')),
            }),
            'The law has changed',
        );
        await user.click(button(en('forbid.send')));

        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            '/admin/contents/c1/forbid',
            { source: 'A letter', reason: 'The law has changed' },
        ]);
    });

    it('opens no form when somebody else was faster', async () => {
        const user = userEvent.setup();
        renderKit(<ContentsIndex {...props} />);
        await user.click(button(en('forbid.of', { name: 'alphadol' })));
        act(() => {
            get.mock.calls[0]?.[2]?.onSuccess?.({
                props: { opened: null },
            } as never);
        });

        expect(screen.queryByRole('dialog')).toBeNull();
        // oxlint-disable-next-line typescript/unbound-method
        expect(router.reload).toHaveBeenCalledTimes(1);
    });

    it('asks a second person with the fields of the kind and no others', async () => {
        const user = userEvent.setup();
        renderKit(<ContentsIndex {...props} />);
        await user.click(button(en('ask.more', { name: 'alphadol' })));
        const sheet = await screen.findByRole('dialog');
        await user.selectOptions(
            within(sheet).getByRole('combobox'),
            'group_add',
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: new RegExp(en('ask.group')),
            }),
            'penicillins',
        );
        await user.click(button(en('ask.send')));

        expect(post.mock.calls[0]?.[1]).toEqual({
            kind: 'group_add',
            ingredientId: 'c1',
            group: 'penicillins',
            source: '',
            reason: '',
        });
    });

    it('warns before a name of the law is asked to be allowed', async () => {
        const user = userEvent.setup();
        renderKit(<ContentsIndex {...props} />);
        await user.click(button(en('take_off.of', { name: 'betadol' })));

        expect(await screen.findByRole('dialog')).toHaveTextContent(
            en('take_off.law'),
        );
    });

    it('lets another person answer and never the one who asked', async () => {
        const user = userEvent.setup();
        renderKit(<ContentsIndex {...props} />);
        expect(screen.getByText(en('questions.mine'))).toBeInTheDocument();
        const answers = screen.getAllByRole('button', {
            name: en('questions.answer', { what: 'alphadol, alfadol' }),
        });
        expect(answers).toHaveLength(1);

        await user.click(answers[0]);
        const sheet = await screen.findByRole('dialog');
        expect(sheet).toHaveTextContent(en('questions.holds_forbidden'));
        // No answer is chosen beforehand.
        within(sheet)
            .getAllByRole('radio')
            .forEach((radio) => expect(radio).not.toBeChecked());
        await user.click(
            within(sheet).getByRole('radio', { name: en('answer.no') }),
        );
        await user.click(button(en('answer.send')));

        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            '/admin/content-questions/q1/answer',
            { answer: 'no', reason: '' },
        ]);
    });
});
