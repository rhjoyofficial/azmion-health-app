// AD-64 the health worker beside a patient (plan-WP-24 decisions 20 to 22): each step shows only its own part, the number goes in the
// body of a POST and never comes back, "not found" gives no reason. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { HelpPageProps } from '@/types/assist-pages';
import HelpAPatient from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const look: HelpPageProps = {
    step: 'look',
    lookup: null,
    people: [],
    sessions: [],
    problem: null,
    codeMinutes: 5,
    actions: {
        lookUp: '/hw/lookup',
        sendCode: '/hw/sessions',
        checkCode: '/hw/sessions/verify',
        pick: '/hw/sessions/person',
        startOver: '/hw/start-over',
    },
};
const steps: Record<string, HelpPageProps> = {
    look,
    'not found': { ...look, lookup: { match: false, initials: null } },
    found: {
        ...look,
        step: 'found',
        lookup: { match: true, initials: 'R. B.' },
    },
    code: { ...look, step: 'code', lookup: { match: true, initials: 'R. B.' } },
    pick: {
        ...look,
        step: 'pick',
        lookup: { match: true, initials: 'R. B.' },
        people: [
            { id: 'p1', name: 'Rahima Begum', isHolder: true },
            { id: 'p2', name: 'Tuni', isHolder: false },
        ],
    },
    open: {
        ...look,
        sessions: [
            {
                id: 's1',
                name: 'Karim Uddin',
                endsAt: '2027-01-15T12:00:00Z',
                endUrl: '/hw/sessions/s1/end',
            },
        ],
    },
};

const sent = () => post.mock.calls.map(([url, data]) => [url, data]);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/hw', { permissions: ['accounts.assist.lookup_phone'] });
});

describe.each(LOOKS.map((wanted) => [lookName(wanted), wanted] as const))('the page of a health worker, %s', (_name, wanted) => {
    it.each(Object.keys(steps))(
        '%s has no axe violation',
        async (step) => {
            applyTheme(wanted.theme);
            const { container } = renderKit(
                <HelpAPatient {...steps[step]!} />,
                {
                    locale: wanted.locale,
                },
            );

            await expectNoAxeViolations(container);
        },
    );
});

it('sends the whole number in the body, and nothing when it is no number', async () => {
    renderKit(<HelpAPatient {...look} />);
    await userEvent.click(screen.getByRole('button', { name: 'Look up' }));
    expect(sent()).toEqual([]);

    await userEvent.type(
        screen.getByRole('textbox', { name: /Mobile number/ }),
        '01712345678',
    );
    await userEvent.click(screen.getByRole('button', { name: 'Look up' }));

    expect(sent()).toEqual([['/hw/lookup', { phone: '+8801712345678' }]]);
});

it('says "not found" and no reason', () => {
    renderKit(<HelpAPatient {...steps['not found']!} />);

    expect(screen.getByText('Not found')).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/lock|closed|account/i);
});

it('shows the first letters, and asks for the code before any name', async () => {
    renderKit(<HelpAPatient {...steps.found!} />);
    expect(screen.getByText('Found: R. B.')).toBeInTheDocument();

    await userEvent.click(
        screen.getByRole('button', { name: 'Send the code to the patient' }),
    );

    expect(sent()).toEqual([['/hw/sessions', {}]]);
});

it('sends the code that was read out', async () => {
    renderKit(<HelpAPatient {...steps.code!} />);
    await userEvent.type(screen.getByRole('textbox'), '123456');
    await userEvent.click(
        screen.getByRole('button', { name: 'Start helping' }),
    );

    expect(sent()).toEqual([['/hw/sessions/verify', { code: '123456' }]]);
});

it('asks for whom it is, and ends an open session', async () => {
    const page = renderKit(<HelpAPatient {...steps.pick!} />);
    await userEvent.click(screen.getByRole('button', { name: 'Tuni (child)' }));
    page.unmount();
    post.mockImplementation(() => undefined);
    renderKit(<HelpAPatient {...steps.open!} />);
    await userEvent.click(
        screen.getByRole('button', { name: 'End the help for Karim Uddin' }),
    );

    expect(sent()).toEqual([
        ['/hw/sessions/person', { person: 'p2' }],
        ['/hw/sessions/s1/end', {}],
    ]);
});
