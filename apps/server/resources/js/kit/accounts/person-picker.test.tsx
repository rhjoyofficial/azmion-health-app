// The person picker of the patient web (PA-17, WB-17, plan-WP-08 decisions 2 and 50): whose records
// the pages show (me, my dependants, people I care for), with a "Consent needed for {name}" badge
// that opens that person's consent page. Picking posts to the URL the server gave for that person.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { PersonPicker } from './person-picker';
import type { PickerPerson } from './person-picker';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const people: PickerPerson[] = [
    {
        personId: 'p1',
        name: 'Rahima Begum',
        kind: 'self',
        relationship: null,
        consentNeeded: false,
        consentUrl: null,
        pickUrl: '/app/pick/p1',
    },
    {
        personId: 'p2',
        name: 'Nusrat Jahan',
        kind: 'dependant',
        relationship: 'daughter',
        consentNeeded: true,
        consentUrl: '/app/people/p2/consents/renew',
        pickUrl: '/app/pick/p2',
    },
    {
        personId: 'p3',
        name: 'Farid Ahmed',
        kind: 'cared_for',
        relationship: null,
        consentNeeded: false,
        consentUrl: null,
        pickUrl: '/app/pick/p3',
    },
];

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe.each(looks)('PersonPicker, %s, %s', (locale, theme) => {
    it('has no axe violation, closed and open', async () => {
        wear(theme);

        const user = userEvent.setup();
        const { baseElement } = renderKit(
            <main>
                <PersonPicker
                    people={people}
                    currentId="p1"
                    addHref="/app/family"
                />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(baseElement);
        await user.click(screen.getByRole('button', { name: /Rahima Begum/ }));
        expect(screen.getAllByRole('menuitemradio')).toHaveLength(3);
        await expectNoAxeViolations(baseElement);
    });
});

// The correct form of the open-menu axe check above: the menu is in a portal at the end of <body>,
// outside every landmark of this test, so it is checked on its own (as kit/navigation/parts.test.tsx
// does for AccountSwitcher), and the page part is checked through its container.
describe.each(looks)('PersonPicker open, %s, %s', (locale, theme) => {
    it('has no axe violation in the page part and in the open menu', async () => {
        wear(theme);

        const user = userEvent.setup();
        const { container } = renderKit(
            <main>
                <PersonPicker
                    people={people}
                    currentId="p1"
                    addHref="/app/family"
                />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
        await user.click(screen.getByRole('button', { name: /Rahima Begum/ }));
        await expectNoAxeViolations(await screen.findByRole('menu'));
    });
});

describe('PersonPicker', () => {
    it('says who each person is: me, a dependant with the relation, a person I care for', async () => {
        const user = userEvent.setup();
        renderKit(<PersonPicker people={people} currentId="p1" />);

        await user.click(
            screen.getByRole('button', {
                name: 'Showing Rahima Begum (you). Switch person',
            }),
        );

        const rows = screen.getAllByRole('menuitemradio');

        expect(rows[0]).toHaveTextContent('Rahima Begum (you)');
        expect(rows[1]).toHaveTextContent('Nusrat Jahan');
        expect(rows[1]).toHaveTextContent('Daughter');
        expect(rows[1]).toHaveTextContent('Dependant');
        expect(rows[2]).toHaveTextContent('You care for them');
    });

    it('posts the pick of another person to the URL of that person', async () => {
        const user = userEvent.setup();
        renderKit(<PersonPicker people={people} currentId="p1" />);

        await user.click(screen.getByRole('button', { name: /Rahima Begum/ }));
        await user.click(
            screen.getByRole('menuitemradio', { name: /Farid Ahmed/ }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/app/pick/p3',
            {},
            expect.any(Object),
        );
    });

    it('does not post when the current person is picked again', async () => {
        const user = userEvent.setup();
        renderKit(<PersonPicker people={people} currentId="p1" />);

        await user.click(screen.getByRole('button', { name: /Rahima Begum/ }));
        await user.click(
            screen.getByRole('menuitemradio', { name: /Rahima Begum/ }),
        );

        expect(post).not.toHaveBeenCalled();
    });

    it('shows "Consent needed" for a dependant as a link to the consent page', () => {
        renderKit(<PersonPicker people={people} currentId="p1" />);

        const due = screen.getByRole('list', { name: 'Consent needed' });
        const links = within(due).getAllByRole('link');

        expect(links).toHaveLength(1);
        expect(links[0]).toHaveTextContent('Consent needed for Nusrat Jahan');
        expect(links[0]).toHaveAttribute(
            'href',
            '/app/people/p2/consents/renew',
        );
    });

    it('shows no consent list when nobody needs it', () => {
        renderKit(
            <PersonPicker
                people={people.filter((person) => !person.consentNeeded)}
                currentId="p1"
            />,
        );

        expect(
            screen.queryByRole('list', { name: 'Consent needed' }),
        ).toBeNull();
    });

    it('offers "Add family member" when the server gave the page for it', async () => {
        const user = userEvent.setup();
        renderKit(
            <PersonPicker
                people={[people[0]]}
                currentId="p1"
                addHref="/app/family"
            />,
        );

        await user.click(screen.getByRole('button', { name: /Rahima Begum/ }));
        await user.click(
            screen.getByRole('menuitem', { name: 'Add family member' }),
        );

        expect(visit).toHaveBeenCalledWith('/app/family');
    });

    it('shows nothing without people', () => {
        const { container } = renderKit(
            <PersonPicker people={[]} currentId="p1" />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
