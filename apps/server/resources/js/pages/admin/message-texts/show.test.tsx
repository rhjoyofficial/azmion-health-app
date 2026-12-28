// One message text (plan-WP-15 decision 19): a content editor saves a draft and has no button to publish; an admin publishes the words
// on the page with a yes to what they cost; the second of two editors loses no typed word; the same press goes with the same key.
import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { adminPage, draft, mailPage, side, textPage } from './samples';
import MessageText from './show';
import type { MessageTextPage } from './types';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const URL = '/admin/message-texts/v-1';

type Sent = {
    url: string;
    data: Record<string, unknown>;
    options: VisitOptions;
    key: string | undefined;
};

/** The write that was sent as number `at` (the last one by default). */
function sent(at = -1): Sent {
    const [url, data, options] = post.mock.calls.at(at) as unknown as [
        string,
        Record<string, unknown>,
        VisitOptions,
    ];

    return {
        url,
        data,
        options,
        key: (options.headers as Record<string, string> | undefined)?.[
            'Idempotency-Key'
        ],
    };
}

const answer = (props: object) =>
    ({ props: { errors: {}, ...props }, url: URL }) as never;

const card = (name: 'English' | 'Bangla') =>
    within(screen.getByRole('heading', { level: 2, name }).closest('section')!);
const box = () => card('English').getByRole('textbox', { name: /^Words/ });
const button = (name: string) => card('English').getByRole('button', { name });

async function type(words: string) {
    const user = userEvent.setup();
    await user.clear(box());
    // The brackets are signs of userEvent itself.
    await user.type(box(), words.replaceAll('{', '{{'));

    return user;
}

/** Ends a write the way Inertia does: the answer first, the end after it. */
function end(work: (options: VisitOptions) => unknown, at = -1) {
    const { options } = sent(at);
    act(() => {
        void work(options);
        options.onFinish?.({} as never);
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(URL, {
        stepUp: { url: '/admin/step-up', method: 'pin', minutes: 10 },
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'one message text, %s',
    (_name, look) => {
        it.each([
            ['of an editor', textPage()],
            ['of an admin', adminPage()],
            ['of a mail', mailPage()],
        ])(
            'has no axe violation, %s',
            async (_who, page) => {
                applyTheme(look.theme);
                const { container } = renderKit(<MessageText {...page} />, {
                    locale: look.locale,
                });

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

describe('a content editor', () => {
    it('saves the typed words with the version they stand on, and nothing else', async () => {
        renderKit(<MessageText {...textPage()} />);
        const user = await type('See you on {{date}}.');
        await user.click(button('Save draft'));

        expect(sent().url).toBe(URL);
        expect(sent().data).toEqual({
            body: 'See you on {{date}}.',
            version: 'W/"en-1"',
        });
        expect(sent().key).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('has no button to publish and none to go back, and reads who will publish', () => {
        renderKit(
            <MessageText
                {...textPage({
                    draft,
                    old: [{ ...draft, id: 'v-0', restoreUrl: null }],
                })}
            />,
        );

        expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
        expect(screen.queryByRole('button', { name: /Go back/ })).toBeNull();
        expect(screen.getByText('An admin publishes the draft.')).toBeVisible();
    });

    it('puts a value where the cursor stands', async () => {
        renderKit(<MessageText {...textPage()} />);
        const user = await type('On , see you.');
        (box() as HTMLTextAreaElement).setSelectionRange(3, 3);
        await user.click(button('Put in Date'));

        expect(box()).toHaveValue('On {{date}}, see you.');
    });

    it('reads what is wrong beside the field, and keeps the words', async () => {
        renderKit(<MessageText {...textPage()} />);
        const user = await type('Your test.');
        await user.click(button('Save draft'));
        end((options) =>
            options.onError?.({ body: '"test" may not stand here' }),
        );

        expect(box()).toHaveAccessibleDescription(/"test" may not stand here/);
        expect(box()).toHaveValue('Your test.');
        expect(button('Save draft')).toBeEnabled();
    });

    it('sends a double press once', async () => {
        renderKit(<MessageText {...textPage()} />);
        const user = await type('Hello.');
        await user.dblClick(button('Save draft'));

        expect(post).toHaveBeenCalledTimes(1);
    });

    it('presses again after a dead line with the same key, and with a new one after an answer', async () => {
        renderKit(<MessageText {...textPage()} />);
        const user = await type('Hello.');
        await user.click(button('Save draft'));
        end((options) => options.onNetworkError?.(new Error('down') as never));
        expect(screen.getByText(/No answer came/)).toBeVisible();
        expect(box()).toHaveValue('Hello.');

        await user.click(button('Save draft'));
        expect(sent(1).key).toBe(sent(0).key);
        end((options) => options.onError?.({ body: 'No.' }));

        await user.click(button('Save draft'));
        expect(sent(2).key).not.toBe(sent(0).key);
    });

    it('opens the page again when an earlier press had done it', async () => {
        const { rerender } = renderKit(<MessageText {...textPage()} />);
        const user = await type('Hello.');
        await user.click(button('Save draft'));
        end((options) =>
            options.onHttpException?.({
                status: 303,
                data: '',
                headers: { 'idempotent-replayed': 'true' },
            } as never),
        );

        expect(visit).toHaveBeenCalledWith(URL, expect.any(Object));
        const options = visit.mock.calls[0][1] as VisitOptions;
        const now = textPage({
            version: 'W/"en-2"',
            draft: { ...draft, body: 'Hello.' },
        });
        // As in life: the page has its new props before the answer is told.
        rerender(<MessageText {...now} />);
        act(() => {
            options.onSuccess?.(answer(now));
            options.onFinish?.({} as never);
        });

        expect(box()).toHaveValue('Hello.');
        expect(button('Save draft')).toBeDisabled();
    });
});

describe('our name typed as letters', () => {
    beforeEach(() => {
        setAdminPage(URL, {
            extra: { brand: { name_en: 'Sukhee', name_bn: 'সুখী' } },
        });
    });

    it('is seen at once, and one press puts the value in its place', async () => {
        renderKit(<MessageText {...textPage()} />);
        const user = await type('SUKHEE: see সুখীর app, Sukheen.');

        expect(
            card('English').getByText('Our name is typed as letters.'),
        ).toBeVisible();
        await user.click(button('Put in {{brand}}, Words'));

        expect(box()).toHaveValue('{{brand}}: see {{brand}}র app, Sukheen.');
        expect(
            card('English').queryByRole('button', {
                name: /^Put in \{\{brand/,
            }),
        ).toBeNull();
    });

    it('is seen in a title too', async () => {
        renderKit(<MessageText {...mailPage()} />);
        const user = userEvent.setup();
        const title = card('English').getByRole('textbox', { name: /^Title/ });
        await user.clear(title);
        await user.type(title, 'News from Sukhee');
        await user.click(button('Put in {{brand}}, Title'));

        expect(title).toHaveValue('News from {{brand}}');
    });
});

it('offers only our name for a title, and puts it where the cursor stood', async () => {
    const user = userEvent.setup();
    renderKit(<MessageText {...mailPage()} />);
    const title = card('English').getByRole('textbox', { name: /^Title/ });
    await user.clear(title);
    await user.type(title, 'News from ');

    expect(
        card('English')
            .getAllByRole('button', { name: /, Title$/ })
            .map((one) => one.textContent),
    ).toEqual(['Our name']);
    await user.click(button('Put in Our name, Title'));

    expect(title).toHaveValue('News from {{brand}}');
    expect(box()).toHaveValue(
        'A patient booked your time on {{date}} at {{time}}.',
    );
});

describe('two editors at once', () => {
    const others: MessageTextPage = textPage({ version: 'W/"en-2"', draft });

    async function refused() {
        const { rerender } = renderKit(<MessageText {...textPage()} />);
        const user = await type('My own long words.');
        await user.click(button('Save draft'));
        // The 409 leads the client to the page as it is now, with the state of this one.
        expect(sent().options.preserveState).toBe(true);
        rerender(<MessageText {...others} />);
        end((options) =>
            options.onError?.({ stale_write: 'Someone else changed this.' }),
        );

        return user;
    }

    it('keeps the typed words of the second one and shows what the first one saved', async () => {
        await refused();

        expect(box()).toHaveValue('My own long words.');
        const alert = within(
            screen
                .getByText('Somebody else changed this while you were writing')
                .closest('[role=alert],[role=status]') as HTMLElement,
        );
        expect(
            alert.getByText('Dorodi: see you on 15/01/2027 at 5:30 pm.'),
        ).toBeVisible();
        expect(button('Save draft')).toBeDisabled();
    });

    it('saves the own words over the new ones only after that choice', async () => {
        const user = await refused();
        await user.click(button('Keep my words'));
        await user.click(button('Save draft'));

        expect(sent().data).toEqual({
            body: 'My own long words.',
            version: 'W/"en-2"',
        });
    });

    it('takes the new words on the other choice', async () => {
        const user = await refused();
        await user.click(button('Take the new words'));

        expect(box()).toHaveValue(draft.body);
        expect(post).toHaveBeenCalledTimes(1);
    });
});

describe('an admin', () => {
    it('publishes the words on the page, after a yes to their number of SMS', async () => {
        const user = userEvent.setup();
        renderKit(<MessageText {...adminPage()} />);
        await user.click(button('Publish'));
        const dialog = within(screen.getByRole('alertdialog'));
        expect(
            dialog.getByText('Dorodi: see you on 15/01/2027 at 5:30 pm.'),
        ).toBeVisible();

        await user.click(dialog.getByRole('button', { name: 'Publish' }));
        expect(post).not.toHaveBeenCalled();
        expect(dialog.getByText('Tick the box first.')).toBeVisible();

        await user.click(dialog.getByRole('checkbox', { name: /2 SMS/ }));
        await user.click(dialog.getByRole('button', { name: 'Publish' }));
        expect(sent().url).toBe('/admin/message-texts/v-1/publish');
        expect(sent().data).toEqual({ version: 'W/"en-2"', accept_parts: 2 });
    });

    it('does not publish while words are typed that are not saved', async () => {
        renderKit(<MessageText {...adminPage()} />);
        await type('Not saved.');

        expect(button('Publish')).toBeDisabled();
        expect(
            screen.getByText('Save the draft first, then publish it.'),
        ).toBeVisible();
    });

    it('gives the second step and then sends the same thing with the same key', async () => {
        const user = userEvent.setup();
        renderKit(<MessageText {...adminPage()} />);
        await user.click(button('Go back to version 0'));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Go back',
            }),
        );
        expect(sent().url).toBe('/admin/message-texts/v-0/restore');
        end((options) =>
            options.onSuccess?.(
                answer({ problem: { code: 'step_up_required' } }),
            ),
        );
        const dialog = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });
        await user.type(dialog.querySelector('input')!, '123456');
        expect(sent(1).url).toBe('/admin/step-up');
        expect(sent(1).key).toBeUndefined();
        end((options) => options.onSuccess?.(answer({ problem: null })), 1);

        expect(sent(2).url).toBe(sent(0).url);
        expect(sent(2).data).toEqual(sent(0).data);
        expect(sent(2).key).toBe(sent(0).key);
    });

    it('says a refusal of the server on the card, and closes the window', async () => {
        const user = userEvent.setup();
        const page = adminPage();
        page.texts.en = side({
            ...page.texts.en,
            draft: { ...draft, costs: null },
        });
        renderKit(<MessageText {...page} />);
        await user.click(button('Publish'));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Publish',
            }),
        );
        end((options) =>
            options.onError?.({ accept_parts: 'These words cost 2 SMS.' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            card('English').getByText('These words cost 2 SMS.'),
        ).toBeVisible();
    });
});
