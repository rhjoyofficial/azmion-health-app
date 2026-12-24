// The own fee of an applicant or a doctor (plan-WP-11 decision 30).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { ownOffers } from '@/kit/test/fee-fixtures';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import FeeOffers from './index';

// A vi.fn() of the test setup: no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router).post;
const button = (key: string, values = {}) =>
    screen.getByRole('button', { name: w('en', key, values) });

const nothing = { propose: null, answer: null, withdraw: null };

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/console/fee-offers');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the page, %s',
    (_name, look) => {
        it('has words for everything and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <FeeOffers
                    {...ownOffers}
                    consentDueUrl="/console/consent/doctor"
                />,
                { locale: look.locale },
            );

            expect(container.textContent).not.toMatch(/fees\.[a-z]/);
            // The fixed words of the server are translated, also on the English page.
            expect(container.textContent).not.toContain('application rejected');
            await expectNoAxeViolations(container);
        });
    },
);

it('stands in the menu of the console, for an applicant without a role too', () => {
    renderKit(<FeeOffers {...ownOffers} />);
    const link = screen.getByRole('link', { name: w('en', 'fees.own.title') });

    expect(link).toHaveAttribute('href', '/console/fee-offers');
    expect(link).toHaveAttribute('aria-current', 'page');
});

it("tells the talk from the doctor's side, oldest step first", () => {
    renderKit(<FeeOffers {...ownOffers} />);
    const steps = within(
        screen.getByRole('list', { name: 'Heart, Video' }),
    ).getAllByRole('listitem');

    expect(steps).toHaveLength(2);
    expect(steps[0]).toHaveTextContent('You offered 1,200৳');
    expect(steps[1]).toHaveTextContent('The office offered 600৳');
    expect(steps[1]).toHaveTextContent('Starts on 01/02/2027');
    expect(steps[1]).toHaveTextContent('Note: For your evening hours');
    expect(steps[1]).toHaveAttribute('aria-current', 'step');
});

it('accepts after one more question and needs no reason', async () => {
    renderKit(<FeeOffers {...ownOffers} />);
    await userEvent.click(button('fees.offers.accept', { amount: '600৳' }));
    expect(post).not.toHaveBeenCalled();
    await userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: w('en', 'fees.offers.accept_now'),
        }),
    );

    expect(post.mock.calls[0].slice(0, 2)).toEqual([
        '/console/fee-offers/o-1/answer',
        { answer: 'accept' },
    ]);
});

it('answers with another amount and with a no, the words are optional', async () => {
    renderKit(<FeeOffers {...ownOffers} />);
    await userEvent.click(button('fees.offers.counter'));
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.amount')),
        '800',
    );
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.note_office')),
        'Evenings are long',
    );
    await userEvent.click(button('fees.offers.send'));
    expect(post.mock.calls[0][1]).toEqual({
        answer: 'counter',
        fee_taka: 800,
        reason: 'Evenings are long',
    });
    // The sheet has two ways to close; Escape is the third.
    await userEvent.keyboard('{Escape}');

    await userEvent.click(button('fees.offers.decline'));
    await userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: w('en', 'fees.offers.decline'),
        }),
    );
    expect(post.mock.calls[1][1]).toEqual({ answer: 'decline' });
});

it('lets an applicant answer with another amount but not accept', () => {
    renderKit(<FeeOffers {...ownOffers} canAccept={false} />);

    expect(button('fees.offers.accept', { amount: '600৳' })).toBeDisabled();
    expect(
        screen.getByText(w('en', 'fees.offers.after_approval.doctor')),
    ).toBeVisible();
    expect(button('fees.offers.counter')).toBeEnabled();
});

it('offers no other amount when the server names no way', () => {
    renderKit(<FeeOffers {...ownOffers} modes={[]} />);

    expect(
        screen.queryByRole('button', { name: w('en', 'fees.offers.counter') }),
    ).toBeNull();
    expect(button('fees.offers.decline')).toBeEnabled();
});

it('makes a first offer', async () => {
    renderKit(
        <FeeOffers
            {...ownOffers}
            threads={[]}
            actions={{ ...nothing, propose: '/console/fee-offers' }}
        />,
    );
    expect(screen.getByText(w('en', 'fees.offers.none'))).toBeVisible();
    await userEvent.click(button('fees.offers.make'));
    await userEvent.selectOptions(
        screen.getByLabelText(like('en', 'fees.field.mode')),
        'audio',
    );
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.amount')),
        '500',
    );
    await userEvent.click(button('fees.offers.send'));

    expect(post.mock.calls[0].slice(0, 2)).toEqual([
        '/console/fee-offers',
        { mode: 'audio', fee_taka: 500 },
    ]);
});

it('asks for a main speciality first', () => {
    renderKit(
        <FeeOffers
            {...ownOffers}
            threads={[]}
            speciality={null}
            actions={{ ...nothing, propose: '/console/fee-offers' }}
        />,
    );

    expect(
        screen.getByText(w('en', 'fees.problem.speciality_first')),
    ).toBeVisible();
    expect(
        screen.queryByRole('button', { name: w('en', 'fees.offers.make') }),
    ).toBeNull();
});

it('takes the own open offer back', async () => {
    renderKit(
        <FeeOffers
            {...ownOffers}
            actions={{ ...nothing, withdraw: '/console/fee-offers/o-1' }}
        />,
    );
    await userEvent.click(button('fees.offers.withdraw'));
    await userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: w('en', 'fees.offers.withdraw'),
        }),
    );

    expect(vi.mocked(router).visit.mock.calls[0]).toEqual([
        '/console/fee-offers/o-1',
        expect.objectContaining({ method: 'delete', data: {} }),
    ]);
});
