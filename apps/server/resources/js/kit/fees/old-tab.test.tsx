// An answer from an old tab, to an offer that was already answered elsewhere (browser walk M3): the page that comes back has no
// open offer any more, so the buttons and their dialog go. The words of the refusal stay, on both sides of the talk.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import {
    doctorPage,
    feesTab,
    offerStep,
    ownOffers,
    talk,
} from '@/kit/test/fee-fixtures';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import FeesTab from '@/pages/admin/doctors/tabs/fees';
import FeeOffers from '@/pages/console/fee-offers/index';
import type { FeeOfferThread } from '@/types/doctors-pages';

// A vi.fn() of the test setup: no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router).post;
const words = w('en', 'fees.problem.offer_already_answered');
const nothing = { propose: null, answer: null, withdraw: null };
const answered: FeeOfferThread[] = [
    {
        ...talk,
        steps: [
            offerStep({ status: 'accepted', answeredAt: talk.steps[0].madeAt }),
        ],
    },
];
const press = (name: string, inside: HTMLElement = document.body) =>
    userEvent.click(within(inside).getByRole('button', { name }));

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/console/fee-offers');
});

/** What Inertia does with a refusal: the new page first, then the words. */
const refuse = (newPage: () => void, errors: Record<string, string>) => {
    const options = post.mock.lastCall?.[2];
    act(newPage);
    act(() => {
        options?.onError?.(errors);
        options?.onFinish?.({} as never);
    });
};

describe('the page of the doctor', () => {
    const decline = async () => {
        await press(w('en', 'fees.offers.decline'));
        await press(
            w('en', 'fees.offers.decline'),
            screen.getByRole('alertdialog'),
        );
    };

    it('says that the offer was already answered', async () => {
        const { rerender } = renderKit(<FeeOffers {...ownOffers} />);
        await decline();
        refuse(
            () =>
                rerender(
                    <FeeOffers
                        {...ownOffers}
                        threads={answered}
                        actions={nothing}
                    />,
                ),
            { form: words },
        );

        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
        expect(screen.getByRole('alert')).toHaveTextContent(words);
        expect(screen.getAllByText(words)).toHaveLength(1);
    });

    it('says it once when another offer is open by now, with its own buttons', async () => {
        const { rerender } = renderKit(<FeeOffers {...ownOffers} />);
        await decline();
        const next = {
            ...talk,
            steps: [
                offerStep({ status: 'withdrawn' }),
                offerStep({ id: 'o-2', feeTaka: 700 }),
            ],
        };
        refuse(() => rerender(<FeeOffers {...ownOffers} threads={[next]} />), {
            form: words,
        });

        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
        expect(screen.getAllByText(words)).toHaveLength(1);
        expect(
            screen.getByRole('button', {
                name: w('en', 'fees.offers.accept', { amount: '700৳' }),
            }),
        ).toBeEnabled();
    });

    it('leaves the words in the dialog while the offer is still open, and forgets them with the next answer', async () => {
        renderKit(<FeeOffers {...ownOffers} />);
        await decline();
        refuse(() => undefined, { form: 'Not now.' });
        expect(screen.getAllByText('Not now.')).toHaveLength(1);
        expect(screen.getByRole('alertdialog')).toHaveTextContent('Not now.');

        await press('Cancel', screen.getByRole('alertdialog'));
        expect(screen.queryByText('Not now.')).toBeNull();
    });

    it('says it too when the first offer was made in another tab', async () => {
        const { rerender } = renderKit(
            <FeeOffers
                {...ownOffers}
                threads={[]}
                actions={{ ...nothing, propose: '/console/fee-offers' }}
            />,
        );
        await press(w('en', 'fees.offers.make'));
        await userEvent.type(
            screen.getByLabelText(like('en', 'fees.field.amount')),
            '500',
        );
        await press(w('en', 'fees.offers.send'));
        const open = w('en', 'fees.problem.offer_open');
        refuse(() => rerender(<FeeOffers {...ownOffers} actions={nothing} />), {
            form: open,
        });

        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getAllByText(open)).toHaveLength(1);
    });
});

it('the tab of staff says it as well', async () => {
    setAdminPage('/admin/doctors/d-1');
    const asked = {
        ...feesTab,
        threads: [
            {
                ...talk,
                steps: [offerStep({ madeBy: 'doctor', appliesFrom: null })],
            },
        ],
        actions: {
            setFee: null,
            makeOffer: null,
            answerOffer: {
                url: '/admin/doctors/d-1/fee-offers/o-1/answer',
                stepUp: true,
            },
            withdrawOffer: null,
        },
    };
    const { rerender } = renderKit(
        <FeesTab data={asked} page={doctorPage()} />,
    );
    await press(w('en', 'fees.offers.decline'));
    const dialog = screen.getByRole('alertdialog');
    await userEvent.type(
        within(dialog).getByLabelText(like('en', 'fees.field.reason_doctor')),
        'Too high',
    );
    await press(w('en', 'fees.offers.decline'), dialog);
    refuse(
        () =>
            rerender(
                <FeesTab
                    data={{
                        ...asked,
                        threads: answered,
                        actions: { ...asked.actions, answerOffer: null },
                    }}
                    page={doctorPage()}
                />,
            ),
        { form: words },
    );

    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(screen.getByRole('alert')).toHaveTextContent(words);
});
