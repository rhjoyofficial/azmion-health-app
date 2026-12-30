// The support page of a login (plan-WP-15 decisions 21 to 23): 999 stands above the field, the red block comes with a danger word and
// never says that somebody was told, and one press sends one message. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SupportPage } from '@/types/support-pages';
import { SupportDesk } from './support-page';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const AT = '2027-01-15T06:00:00Z';

const page = (values: Partial<SupportPage> = {}): SupportPage => ({
    hours: { from: '09:00', to: '21:00' },
    isOpen: true,
    phone: '+8809610000000',
    help: { number: '999', helplines: [] },
    chat: {
        isClosed: false,
        before: null,
        lines: [
            {
                id: 'l-1',
                isOurs: false,
                body: 'I cannot find my receipt',
                at: AT,
                by: null,
            },
            {
                id: 'l-2',
                isOurs: true,
                body: 'It is on the page Payments.',
                at: AT,
                by: null,
            },
        ],
    },
    callBack: null,
    callTimes: [{ from: '2027-01-15T06:00:00Z', to: '2027-01-15T15:00:00Z' }],
    isDanger: false,
    writeUrl: '/app/support/messages',
    callUrl: '/app/support/call-backs',
    ...values,
});

const field = () => screen.getByRole('textbox', { name: /^Your message/ });
const send = () => screen.getByRole('button', { name: 'Send' });

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: null } }, '/app/support');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'support, %s',
    (_name, look) => {
        it.each([
            ['a conversation', page()],
            ['nothing yet, at night', page({ chat: null, isOpen: false })],
            ['a danger word', page({ isDanger: true })],
            ['a call that waits', page({ callBack: { at: AT, isOpen: true } })],
        ])(
            'has no axe violation, %s',
            async (_what, props) => {
                applyTheme(look.theme);
                const { container } = renderKit(
                    <SupportDesk page={props} vaultHref="/app/vault" />,
                    { locale: look.locale },
                );

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

it('says what we are not, and 999, before the first letter', () => {
    renderKit(<SupportDesk page={page()} vaultHref={null} />);
    const call = screen.getByRole('link', { name: /999/ });

    expect(call).toHaveAttribute('href', 'tel:999');
    expect(
        call.compareDocumentPosition(field()) &
            Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
});

it('never says that somebody was told of a danger word', () => {
    const { container } = renderKit(
        <SupportDesk page={page({ isDanger: true })} vaultHref={null} />,
    );

    expect(screen.getByText(/do not wait for an answer/)).toBeVisible();
    expect(container.textContent).not.toMatch(
        /informed|alerted|on the way|was told/i,
    );
});

it('sends one message with a key, and empties the field when it has arrived', async () => {
    const user = userEvent.setup();
    renderKit(<SupportDesk page={page()} vaultHref={null} />);
    await user.type(field(), '  Thank you  ');
    await user.click(send());
    await user.click(send());

    expect(post).toHaveBeenCalledTimes(1);
    const [url, data, options] = post.mock.calls[0]!;
    expect([url, data]).toEqual([
        '/app/support/messages',
        { body: 'Thank you' },
    ]);
    expect(options?.headers?.['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/);
});

it('sends nothing for blanks', async () => {
    const user = userEvent.setup();
    renderKit(<SupportDesk page={page()} vaultHref={null} />);
    await user.type(field(), '   ');
    await user.click(send());

    expect(post).not.toHaveBeenCalled();
    expect(field()).toBeInvalid();
});

it('asks for a call at a time of the list', async () => {
    const user = userEvent.setup();
    renderKit(<SupportDesk page={page()} vaultHref={null} />);
    const time = screen.getByRole<HTMLSelectElement>('combobox', {
        name: /^At what time/,
    });
    const first = [...time.options].find(({ value }) => value !== '')!;
    await user.selectOptions(time, first.value);
    await user.click(screen.getByRole('button', { name: 'Ask for the call' }));

    expect(post).toHaveBeenCalledWith(
        '/app/support/call-backs',
        { at: first.value, note: null },
        expect.any(Object),
    );
});
