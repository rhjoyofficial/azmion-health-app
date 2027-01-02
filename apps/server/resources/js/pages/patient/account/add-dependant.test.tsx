// PA-87 Add dependant (plan-WP-08 decisions 11 and 13): a child, or an adult who permits it. The
// adult ticks the two sign-up texts for the dependant; for a person at or over the own-account age
// the declaration "{name} has agreed that I manage their health care on {brand}" is required too,
// and its version goes with the form. Without a group the same form creates the group first.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AddDependantPageProps } from '@/types/accounts-pages';
import AddDependant from './add-dependant';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: AddDependantPageProps = {
    seenBy: [],
    group: { groupId: 'g1', name: "Rahima's family" },
    ownAccountAge: 16,
    areas: {
        districts: [{ id: 'd1', name: 'Barguna' }],
        upazilas: [
            { id: 'u1', districtId: 'd1', name: 'Amtali' },
            { id: 'u2', districtId: 'd1', name: 'Barguna Sadar' },
        ],
    },
    languages: ['bn', 'en'],
    documents: [
        {
            key: 'signup_required',
            version: 4,
            locale: 'en',
            required: true,
            title: 'Terms, privacy and recording',
            body: ['We keep the records safe.'],
            isDraft: true,
        },
        {
            key: 'signup_optional',
            version: 2,
            locale: 'en',
            required: false,
            title: 'Offers and making the service better',
            body: ['We may send offers.'],
            isDraft: false,
        },
    ],
    declaration: {
        key: 'dependant_permission',
        version: 3,
        locale: 'en',
        required: true,
        title: 'Permission to manage care',
        body: ['The adult agrees that you manage their care.'],
        isDraft: false,
    },
    actions: {
        submit: '/app/family/g1/dependants',
        back: '/app/family',
    },
};

const year = new Date().getFullYear();

/** Fills the fields and the relation; `born` is typed as DD/MM/YYYY. */
async function fill(
    user: ReturnType<typeof userEvent.setup>,
    born: string,
    name = 'Nusrat Jahan',
) {
    await user.type(screen.getByLabelText(/Full name/), name);
    await user.type(screen.getByLabelText(/Date of birth/), born);
    await user.click(screen.getByRole('radio', { name: 'Female' }));
    await user.selectOptions(screen.getByLabelText(/District/), 'd1');
    await user.selectOptions(screen.getByLabelText(/Upazila/), 'u2');
    await user.selectOptions(
        screen.getByLabelText(/Who is this to you/),
        'daughter',
    );
}

function requiredTick() {
    return screen.getByRole('checkbox', { name: /I agree \(required\)/ });
}

function declarationTick() {
    return screen.queryByRole('checkbox', {
        name: /has agreed that I manage their health care on Dorodi/,
    });
}

function addButton() {
    return screen.getByRole('button', { name: 'Add dependant' });
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe.each(looks)('add dependant page, %s, %s', (locale, theme) => {
    it('has no axe violation, empty', async () => {
        wear(theme);

        const { container } = renderKit(<AddDependant {...props} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation with what the server refused', async () => {
        wear(theme);
        signedIn({
            errors: {
                name: 'Use letters only.',
                form: 'The family group is full (6 members).',
            },
        });

        const { container } = renderKit(<AddDependant {...props} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });
});

describe('add dependant page', () => {
    it('says which family they join, with the way back', () => {
        renderKit(<AddDependant {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Add dependant',
        );
        expect(screen.getByText("They join Rahima's family.")).toBeVisible();
        expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
            'href',
            '/app/family',
        );
    });

    it('says that the first dependant creates the family group', () => {
        renderKit(<AddDependant {...props} group={null} />);

        expect(
            screen.getByText(
                'This creates your family group and adds them to it.',
            ),
        ).toBeVisible();
    });

    it('shows both sign-up texts to tick for the dependant, the first one required', () => {
        renderKit(<AddDependant {...props} />);

        expect(
            screen.getByRole('heading', {
                name: 'Terms, privacy and recording',
            }),
        ).toBeVisible();
        expect(requiredTick()).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'I agree (optional)' }),
        ).not.toBeChecked();
        expect(declarationTick()).toBeNull();
    });

    it('adds a child: POST with the fields, the relation, both ticks and their versions', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await fill(user, `01/06/${year - 9}`);
        await user.selectOptions(screen.getByLabelText(/Blood group/), 'A+');
        await user.click(requiredTick());
        await user.click(addButton());

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/family/g1/dependants');
        expect(post.mock.calls[0]?.[1]).toEqual({
            name: 'Nusrat Jahan',
            birth_date: `01/06/${year - 9}`,
            sex: 'female',
            upazila_id: 'u2',
            preferred_language: 'bn',
            blood_group: 'A+',
            relationship: 'daughter',
            ticks: { signup_required: true, signup_optional: false },
            versions: { signup_required: 4, signup_optional: 2 },
            shownLocale: 'en',
            declaration: false,
        });
    });

    it('asks for the declaration for a person at the own-account age, naming them', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await fill(user, `01/06/${year - 70}`, 'Farid Ahmed');

        expect(
            screen.getByRole('checkbox', {
                name: /Farid Ahmed has agreed that I manage their health care on Dorodi/,
            }),
        ).not.toBeChecked();
    });

    it('does not add an adult without the declaration', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await fill(user, `01/06/${year - 70}`, 'Farid Ahmed');
        await user.click(requiredTick());
        await user.click(addButton());

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getAllByText('Tick this to confirm that they agreed.')
                .length,
        ).toBeGreaterThan(0);
    });

    it('adds an adult with the declaration and its version', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await fill(user, `01/06/${year - 70}`, 'Farid Ahmed');
        await user.click(requiredTick());
        await user.click(
            screen.getByRole('checkbox', { name: 'I agree (optional)' }),
        );
        await user.click(declarationTick() as HTMLElement);
        await user.click(addButton());

        expect(post.mock.calls[0]?.[1]).toMatchObject({
            name: 'Farid Ahmed',
            ticks: { signup_required: true, signup_optional: true },
            versions: {
                signup_required: 4,
                signup_optional: 2,
                dependant_permission: 3,
            },
            shownLocale: 'en',
            declaration: true,
        });
    });

    it('names the other adults of the family before the tick, and sends whom it named', async () => {
        const user = userEvent.setup();
        const seenBy = [
            { id: 'm2', name: 'Selina Begum' },
            { id: 'm3', name: 'Rafiq Uddin' },
        ];
        const { rerender } = renderKit(
            <AddDependant {...props} seenBy={seenBy} />,
        );

        await fill(user, `01/06/${year - 70}`, 'Farid Ahmed');
        expect(
            screen.getByText(
                'These people will also see and manage the health record of Farid Ahmed: Selina Begum, Rafiq Uddin.',
            ),
        ).toBeVisible();
        expect(
            screen.getByText(/Every adult who joins the family later/),
        ).toBeVisible();
        expect(declarationTick()).toHaveAccessibleName(
            /and that every adult of our family sees and manages it too/,
        );
        await user.click(requiredTick());
        await user.click(declarationTick() as HTMLElement);

        // Somebody joined meanwhile: the tick was not for them.
        rerender(
            <AddDependant
                {...props}
                seenBy={[...seenBy, { id: 'm4', name: 'Jamal Mia' }]}
            />,
        );
        expect(declarationTick()).not.toBeChecked();

        await user.click(declarationTick() as HTMLElement);
        await user.click(addButton());
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            declaration: true,
            seen_by: ['m2', 'm3', 'm4'],
        });
    });

    it('says to somebody who is alone in the family who will see it later', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await fill(user, `01/06/${year - 70}`, 'Farid Ahmed');

        expect(screen.queryByText(/These people will also see/)).toBeNull();
        expect(
            screen.getByText(/Every adult who joins the family later/),
        ).toBeVisible();
    });

    it('sends nothing while fields or the required tick are missing, and lists the problems', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await user.click(addButton());

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('link', { name: 'Type the name.' }),
        ).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Type the date of birth.' }),
        ).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Choose who this is to you.' }),
        ).toBeVisible();
        expect(
            screen.getByRole('link', {
                name: 'Tick the required agreement to add them.',
            }),
        ).toBeVisible();
    });

    it('shows saving and sends once', async () => {
        const user = userEvent.setup();
        renderKit(<AddDependant {...props} />);

        await fill(user, `01/06/${year - 9}`);
        await user.click(requiredTick());

        const add = addButton();

        await user.click(add);
        expect(add).toHaveAttribute('aria-busy', 'true');
        await user.click(add);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('shows what the server refused: under the field and for the whole form', () => {
        signedIn({
            errors: {
                name: 'Use letters only.',
                form: 'The family group is full (6 members).',
            },
        });
        renderKit(<AddDependant {...props} />);

        expect(screen.getByLabelText(/Full name/)).toHaveAccessibleDescription(
            /Use letters only\./,
        );
        expect(
            screen.getByText('The family group is full (6 members).'),
        ).toBeVisible();
    });
});
