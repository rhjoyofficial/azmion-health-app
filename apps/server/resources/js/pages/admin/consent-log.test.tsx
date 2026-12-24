// AD-57 consent log (plan-WP-08 decision 28): a person is found by exact phone or person id, sent
// with the reason only in the body of a POST; the fields are empty again after a search; operations
// see neither a person nor a row before a written reason; a miss has the one sentence of AD-09.
// Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ConsentLogPageProps, ConsentLogRow } from '@/types/admin-pages';
import ConsentLog from './consent-log';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const rows: ConsentLogRow[] = [
    {
        id: 'c2',
        documentKey: 'signup_required',
        version: 2,
        locale: 'bn',
        purpose: 'ai_listening',
        action: 'withdrawn',
        method: 'in_app_tick',
        context: 'settings',
        givenByName: 'Amina Begum',
        recordedAt: '2026-12-20T18:30:00+06:00',
    },
    {
        id: 'c1',
        documentKey: 'signup_optional',
        version: 1,
        locale: 'en',
        purpose: null,
        action: 'given',
        method: 'caregiver_on_behalf',
        context: 'signup',
        givenByName: 'Karim Uddin',
        recordedAt: '2026-11-02T09:00:00+06:00',
    },
];

const empty: ConsentLogPageProps = {
    filters: { personId: null, key: null, from: null, to: null },
    textKeys: ['signup_optional', 'signup_required'],
    needsReason: false,
    person: null,
    records: null,
    actions: { search: '/admin/consent-log/search' },
};

const found: ConsentLogPageProps = {
    ...empty,
    filters: { ...empty.filters, personId: 'p1' },
    person: { personId: 'p1', name: 'Amina Begum' },
    records: pageOf(rows),
};

const REASON = 'The patient asked what they agreed to';

function phoneField() {
    return screen.getByRole('textbox', { name: /^Phone number/ });
}

function reasonField() {
    return screen.getByRole('textbox', { name: /^Reason for opening/ });
}

async function find(user: ReturnType<typeof userEvent.setup>) {
    await user.click(
        screen.getByRole('button', { name: 'Show the consent log' }),
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/consent-log', {
        permissions: ['accounts.consent_log.read'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'consent log, %s',
    (_name, look) => {
        it('has the title, the person, the rows and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<ConsentLog {...found} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Consent log' : 'সম্মতির লগ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('heading', { level: 2, name: 'Amina Begum' }),
            ).toBeInTheDocument();
            expect(
                within(screen.getByRole('table')).getByText(
                    en ? 'Withdrawn' : 'প্রত্যাহার করা হয়েছে',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('the empty form of operations has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ConsentLog {...empty} needsReason />,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        });
    },
);

describe('consent log', () => {
    it('sends the phone and the reason only in the body of a POST', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} needsReason />);

        await user.type(phoneField(), '01712345678');
        await user.type(reasonField(), REASON);
        await find(user);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/admin/consent-log/search',
            { phone: '+8801712345678', reason: REASON },
            expect.any(Object),
        );
        expect(get).not.toHaveBeenCalled();
        expect(visit).not.toHaveBeenCalled();
    });

    it('finds by person id as well', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} />);

        await user.click(screen.getByRole('radio', { name: 'Person ID' }));
        await user.type(
            screen.getByRole('textbox', { name: /^Person ID/ }),
            'p-77',
        );
        await user.type(reasonField(), REASON);
        await find(user);

        expect(post.mock.calls[0]?.[1]).toEqual({
            person_id: 'p-77',
            reason: REASON,
        });
    });

    it('a number typed before the other way was chosen does not wait unseen', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} />);

        await user.type(phoneField(), '01712345678');
        await user.click(screen.getByRole('radio', { name: 'Person ID' }));
        await user.click(screen.getByRole('radio', { name: 'Phone number' }));

        expect(phoneField()).toHaveValue('');

        await find(user);

        // The field is empty, so there is nothing to search for.
        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('Type the full mobile number.'),
        ).toBeInTheDocument();
    });

    it('operations must write a reason of 10 characters or more', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} needsReason />);

        await user.type(phoneField(), '01712345678');
        await find(user);
        expect(post).not.toHaveBeenCalled();

        await user.type(reasonField(), 'too short');
        await find(user);
        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('Write a reason of at least 10 characters.'),
        ).toBeInTheDocument();
    });

    it('an admin may search without a reason, and then none is sent', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} />);

        await user.type(phoneField(), '01712345678');
        await find(user);

        expect(post.mock.calls[0]?.[1]).toEqual({ phone: '+8801712345678' });
    });

    it('half a number or no person id is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} />);

        await user.type(phoneField(), '01712');
        await find(user);
        expect(
            screen.getByText('Type the full mobile number.'),
        ).toBeInTheDocument();

        await user.click(screen.getByRole('radio', { name: 'Person ID' }));
        await find(user);
        expect(screen.getByText('Type the person ID.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('the fields are empty again after a search that found someone', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} />);

        await user.type(phoneField(), '01712345678');
        await user.type(reasonField(), REASON);
        await find(user);
        const sent = post.mock.calls[0]?.[2] as unknown as {
            onSuccess: (page: unknown) => void;
        };
        act(() => sent.onSuccess({ props: {} }));

        expect(phoneField()).toHaveValue('');
        expect(reasonField()).toHaveValue('');
    });

    it('a miss shows the one sentence, and the fields are empty again', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...empty} />);

        await user.type(phoneField(), '01712345678');
        await find(user);
        const sent = post.mock.calls[0]?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ search: 'No account for this number' }));

        expect(
            screen.getByText('No account for this number'),
        ).toBeInTheDocument();
        expect(phoneField()).toHaveValue('');
        expect(screen.queryByRole('table')).toBeNull();
    });

    it('before a reason operations are told why nothing is shown', () => {
        renderKit(<ConsentLog {...empty} needsReason />);

        expect(
            screen.getByText(
                'Your role sees a consent history only with a written reason. Until then neither the person nor any row is shown.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('table')).toBeNull();
    });

    it('says not given for a consent that had never been given', () => {
        renderKit(
            <ConsentLog
                {...found}
                records={
                    found.records && {
                        ...found.records,
                        data: found.records.data.map((row) => ({
                            ...row,
                            action: 'not_given' as const,
                        })),
                    }
                }
            />,
        );

        expect(screen.getAllByText('Not given').length).toBeGreaterThan(0);
        expect(screen.queryByText('Withdrawn')).toBeNull();
        // Nobody gave it, so no row names a way it was given or a giver; the place and the day of the answer stay.
        const table = within(screen.getByRole('table'));
        expect(table.queryByText('Ticked in the app')).toBeNull();
        expect(table.queryByText('By a caregiver, on behalf')).toBeNull();
        expect(table.queryByText('Amina Begum')).toBeNull();
        expect(table.queryByText('Karim Uddin')).toBeNull();
        expect(table.getAllByText('None')).toHaveLength(2);
        expect(table.getByText(/20\/12\/2026/)).toBeInTheDocument();
    });

    it('a row says what, the version and language, how, by whom and when', () => {
        renderKit(<ConsentLog {...found} />);
        const table = within(screen.getByRole('table'));
        const withdrawn = within(
            table.getByRole('row', { name: /Terms and privacy/ }),
        );
        const given = within(
            table.getByRole('row', { name: /Service improvement and offers/ }),
        );

        expect(withdrawn.getByText('AI listening')).toBeInTheDocument();
        expect(withdrawn.getByText('Version 2, Bangla')).toBeInTheDocument();
        expect(withdrawn.getByText('Ticked in the app')).toBeInTheDocument();
        expect(withdrawn.getByText(/20\/12\/2026/)).toBeInTheDocument();
        expect(given.getByText('Given')).toBeInTheDocument();
        expect(
            given.getByText('By a caregiver, on behalf'),
        ).toBeInTheDocument();
        expect(given.getByText('Karim Uddin')).toBeInTheDocument();
    });

    it('a person without rows gets the empty state', () => {
        renderKit(<ConsentLog {...found} records={pageOf([])} />);

        expect(screen.getByText('No consent rows')).toBeInTheDocument();
    });
});
