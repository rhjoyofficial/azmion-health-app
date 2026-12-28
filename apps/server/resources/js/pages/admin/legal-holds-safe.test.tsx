// Legal holds after the review RW8E2: a hold is placed on a person only (consults have no id to
// type yet, H1), the form never opens with the person before (M8), one press places one hold (L1,
// M23), a release says which hold it is (M9), and both writes can go through the step-up (M20).
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { router } from '@inertiajs/react';
import {
    AMINA,
    STEP_UP,
    answer,
    askStepUp,
    expectStepUpDialog,
    holdsPage,
    passStepUp,
    refuse,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import LegalHolds from './legal-holds';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

type User = ReturnType<typeof userEvent.setup>;

const REASON = 'Court letter 115 asks for the whole record';

const open = (user: User) =>
    user.click(screen.getByRole('button', { name: 'Place a legal hold' }));
const sheet = () => within(screen.getByRole('dialog'));
const idBox = () => sheet().getByRole('textbox', { name: /^Person ID/ });
const reasonBox = () =>
    sheet().getByRole('textbox', { name: /^Reason for the hold/ });
/** Its name starts with "Loading" while the hold is on its way. */
const placeButton = () =>
    sheet().getByRole('button', { name: /Place the hold$/ });

async function fillAndPlace(user: User) {
    await user.type(idBox(), AMINA);
    await user.type(reasonBox(), REASON);
    await user.click(placeButton());
}

function narrowScreen() {
    vi.stubGlobal(
        'matchMedia',
        (query: string) =>
            ({
                matches: query.includes('max-width'),
                media: query,
                addEventListener: () => undefined,
                removeEventListener: () => undefined,
            }) as unknown as MediaQueryList,
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/legal-holds', {
        permissions: ['foundation.legal_holds.manage'],
        stepUp: STEP_UP,
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('the form of a new hold', () => {
    it('asks for a person only, and says where the id is', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);
        await open(user);

        expect(sheet().queryByRole('radio')).toBeNull();
        expect(idBox()).toHaveAccessibleDescription(/Patient accounts/);

        await fillAndPlace(user);

        expect(post.mock.calls[0]?.[1]).toEqual({
            person_id: AMINA,
            reason: REASON,
        });
    });

    it('closed for one person, it opens empty', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await open(user);
        await user.click(placeButton());
        await user.type(idBox(), 'person-one');
        await user.type(reasonBox(), 'About person one');
        await user.keyboard('{Escape}');
        await open(user);

        expect(idBox()).toHaveValue('');
        expect(reasonBox()).toHaveValue('');
        expect(sheet().queryByText('Type the person ID.')).toBeNull();
    });

    it('after a hold was placed, it opens empty', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await open(user);
        await fillAndPlace(user);
        answer('post');
        expect(screen.queryByRole('dialog')).toBeNull();
        await open(user);

        expect(idBox()).toHaveValue('');
        expect(reasonBox()).toHaveValue('');
    });

    it('a refusal after the step-up opens it again with what was typed', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await open(user);
        await fillAndPlace(user);
        askStepUp('post');
        expect(screen.queryByRole('dialog')).toBeNull();
        await passStepUp(user);
        refuse('post', { person_id: 'Nothing was found under this id.' });

        expect(idBox()).toHaveValue(AMINA);
        expect(idBox()).toHaveAccessibleDescription(
            /Nothing was found under this id\./,
        );
        expect(reasonBox()).toHaveValue(REASON);
    });

    it('a refusal of the whole hold is shown in the form', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await open(user);
        await fillAndPlace(user);
        refuse('post', { form: 'This could not be saved.' });

        expect(sheet().getByRole('alert')).toHaveTextContent(
            'This could not be saved.',
        );
    });

    it('one press places one hold, and the button is off while it is sent', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await open(user);
        await fillAndPlace(user);
        expect(post).toHaveBeenCalledTimes(1);
        expect(placeButton()).toHaveAttribute('aria-disabled', 'true');

        // Enter in the id box while the first one is on its way.
        await user.type(idBox(), '{Enter}');
        expect(post).toHaveBeenCalledTimes(1);
    });
});

describe('the release of a hold', () => {
    it('the button and the dialog say which of two holds on one person it is', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await user.click(
            screen.getByRole('button', {
                name: 'Release the hold on Amina Begum: Police letter 9 about another matter',
            }),
        );
        const dialog = within(screen.getByRole('alertdialog'));

        expect(
            dialog.getByText('Police letter 9 about another matter'),
        ).toBeInTheDocument();
        expect(dialog.queryByText(/Court letter 114/)).toBeNull();
        expect(
            dialog.getByText('Rafiq Hasan, 10/12/2026 10:00 am'),
        ).toBeInTheDocument();
        expect(dialog.getByText('Person')).toBeInTheDocument();
    });

    it('on a narrow screen a card shows the reason and who placed it', () => {
        narrowScreen();
        renderKit(<LegalHolds {...holdsPage} />);
        const cards = within(screen.getByRole('list', { name: 'Legal holds' }));

        expect(
            cards.getByText('Court letter 114 asks for the record'),
        ).toBeInTheDocument();
        expect(
            cards.getAllByText('Rafiq Hasan, 10/12/2026 10:00 am'),
        ).toHaveLength(2);
    });

    it('can be finished: the page opens the step-up dialog', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);

        await user.click(
            screen.getAllByRole('button', { name: /^Release the hold on/ })[0]!,
        );
        const dialog = within(screen.getByRole('alertdialog'));
        await user.type(
            dialog.getByRole('textbox', { name: /^Reason for the change/ }),
            'The case is closed',
        );
        await user.click(
            dialog.getByRole('button', { name: 'Release the hold' }),
        );
        askStepUp('visit');

        expectStepUpDialog();
    });
});

describe('another live hold on the same person', () => {
    const [row, other] = holdsPage.holds.data;
    const page = {
        ...holdsPage,
        holds: {
            ...holdsPage.holds,
            data: [{ ...row, otherHoldRemains: true }, other],
        },
    };
    const words =
        'Another hold on this person is still active. Releasing this one does not free them.';
    const rowOf = (reason: string) =>
        within(
            screen
                .getAllByRole('row')
                .find((line) => within(line).queryByText(reason) !== null)!,
        );

    it('stands in the row, so that nobody takes the release for the end of it', () => {
        renderKit(<LegalHolds {...page} />);

        expect(rowOf(row.reason).getByText(words)).toBeInTheDocument();
        expect(rowOf(other.reason).queryByText(words)).toBeNull();
    });

    it('is said again before the button of the release works', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...page} />);

        await user.click(rowOf(row.reason).getByRole('button'));

        expect(
            within(screen.getByRole('alertdialog')).getByText(words),
        ).toBeInTheDocument();
    });

    it('is said beside a hold that is released already', () => {
        renderKit(
            <LegalHolds
                {...page}
                holds={{
                    ...page.holds,
                    data: [
                        {
                            ...row,
                            otherHoldRemains: true,
                            releasedAt: '2026-12-12T10:00:00+06:00',
                            releasedByName: 'Rafiq Hasan',
                            releaseReason: 'The court is done',
                            releaseUrl: null,
                        },
                        other,
                    ],
                }}
            />,
        );

        expect(
            rowOf(row.reason).getByText(
                'Another hold on this person is still active.',
            ),
        ).toBeInTheDocument();
    });
});
