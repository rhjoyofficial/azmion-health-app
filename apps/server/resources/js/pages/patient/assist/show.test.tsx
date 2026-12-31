// Who helps the patient now, and the button that ends it (plan-WP-24 decision 22).
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AssistShowPageProps } from '@/types/assist-pages';
import AssistShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const here = '/app/people/p1/assist/s1';

const open: AssistShowPageProps = {
    helper: 'Rina Helper',
    personName: null,
    startedAt: '2027-01-15T06:00:00Z',
    endsAt: '2027-01-15T18:00:00Z',
    isOpen: true,
    endUrl: `${here}/end`,
};
const over: AssistShowPageProps = { ...open, isOpen: false, endUrl: null };

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, here);
});

describe.each(looks)('the help, %s, %s', (locale, theme) => {
    it.each([
        ['open', open],
        ['of a child', { ...open, personName: 'Tuni' }],
        ['over', over],
    ] as const)('%s has no axe violation', async (_, props) => {
        wear(theme);
        const { container } = renderKit(<AssistShow {...props} />, { locale });

        await expectNoAxeViolations(container);
    });
});

it('says who helps, what they may not see, and ends it with one press', async () => {
    renderKit(<AssistShow {...open} />);
    expect(screen.getByText('Rina Helper is helping now')).toBeInTheDocument();
    expect(screen.getByText(/cannot see reports/)).toBeInTheDocument();

    await userEvent.click(
        screen.getByRole('button', { name: 'End the help now' }),
    );

    expect(visit.mock.calls.map(([url]) => url)).toEqual([`${here}/end`]);
});

it('offers nothing to end when it is over', () => {
    renderKit(<AssistShow {...over} />);

    expect(
        screen.getByText('Rina Helper is no longer helping'),
    ).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /End the help/ })).toBeNull();
});
