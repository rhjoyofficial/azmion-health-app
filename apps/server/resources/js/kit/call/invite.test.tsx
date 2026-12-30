// Inviting somebody into a call (plan-WP-16 decision 6): a number is asked, the list says how it stands, and taking back is one press.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CallInvitation, CallInvitations } from '@/types/calls-pages';
import { CallInvite } from './invite';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const URL = '/app/people/p1/consults/c1/call/invitations';

const one = (
    id: string,
    over: Partial<CallInvitation> = {},
): CallInvitation => ({
    id,
    phone: '*******678',
    state: 'waiting',
    expiresAt: '2027-01-15T07:30:00Z',
    ...over,
});
const ok = (invitations: CallInvitation[], status = 200) => ({
    ok: true,
    status,
    data: { invitations, codeMinutes: 30 } satisfies CallInvitations,
});

const written = () =>
    requestJson.mock.calls
        .filter(([, options]) => options?.method !== 'GET')
        .map(([url, options]) => [url, options.method ?? 'POST', options.body]);

beforeEach(() => {
    vi.clearAllMocks();
    requestJson.mockResolvedValue(
        ok([
            one('1'),
            one('2', { state: 'accepted', phone: '*******111' }),
            one('3', { state: 'expired', phone: '*******222' }),
        ]),
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the invitations, %s',
    (_name, { locale, theme }) => {
        it('axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<CallInvite url={URL} news={0} />, {
                locale,
            });
            await waitFor(() =>
                expect(screen.getAllByRole('listitem')).toHaveLength(3),
            );
            await expectNoAxeViolations(container);
        });
    },
);

it('says how each invitation stands', async () => {
    renderKit(<CallInvite url={URL} news={0} />, { locale: 'en' });
    const rows = await screen.findAllByRole('listitem');

    expect(rows[0]).toHaveTextContent('Invited, not here yet');
    expect(rows[1]).toHaveTextContent('May join the call');
    expect(rows[2]).toHaveTextContent('The code does not work any more');
});

it('asks a number, says how long the code counts, and empties the field', async () => {
    const user = userEvent.setup();
    renderKit(<CallInvite url={URL} news={0} />, { locale: 'en' });
    const field = await screen.findByLabelText('Mobile number');
    expect(
        screen.getByText('works for 30 minutes', { exact: false }),
    ).toBeVisible();
    await user.type(field, '01712345678');
    requestJson.mockResolvedValue(ok([one('9')], 201));
    await user.click(screen.getByRole('button', { name: 'Invite' }));
    await waitFor(() =>
        expect(screen.getAllByRole('listitem')).toHaveLength(1),
    );

    expect(written()).toEqual([[URL, 'POST', { phone: '+8801712345678' }]]);
    expect(screen.getByLabelText('Mobile number')).toHaveValue('');
});

it.each([
    ['before the list is there', new Promise(() => {})],
    [
        'when the list cannot be loaded',
        Promise.resolve({
            ok: false,
            status: 0,
            errors: {},
            code: null,
            message: null,
        }),
    ],
    ['with the list', Promise.resolve(ok([one('1')]))],
])(
    'says for every number that the person needs an account, %s',
    async (_name, answer) => {
        requestJson.mockReturnValue(answer);
        renderKit(<CallInvite url={URL} news={0} />, { locale: 'en' });

        expect(
            await screen.findByText(
                /The person needs a Dorodi account with this number\. The code goes by SMS to that account alone/,
            ),
        ).toBeVisible();
    },
);

it('keeps the number and says why when it is refused', async () => {
    const user = userEvent.setup();
    renderKit(<CallInvite url={URL} news={0} />, { locale: 'en' });
    const field = await screen.findByLabelText('Mobile number');
    await user.type(field, '01712345678');
    requestJson.mockResolvedValue({
        ok: false,
        status: 422,
        errors: { phone: 'You cannot invite yourself.' },
        code: 'invite_self',
        message: null,
    });
    await user.click(screen.getByRole('button', { name: 'Invite' }));

    expect(
        await screen.findByText('You cannot invite yourself.'),
    ).toBeVisible();
    expect(field).not.toHaveValue('');
});

it('takes an invitation back', async () => {
    const user = userEvent.setup();
    renderKit(<CallInvite url={URL} news={0} />, { locale: 'en' });
    await screen.findAllByRole('listitem');
    requestJson.mockResolvedValue(ok([]));
    await user.click(
        screen.getByRole('button', { name: 'Take back: *******111' }),
    );
    await waitFor(() => expect(screen.queryAllByRole('listitem')).toEqual([]));

    expect(written()).toEqual([[`${URL}/2`, 'DELETE', undefined]]);
});
