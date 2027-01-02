// The person picker on the patient home (PA-17, WB-17, plan-WP-08 decisions 2 and 50): whose
// records the pages show, with "Consent needed for {name}" for a dependant whose consent is due.
// It comes from an optional prop the page contract does not have yet (`picker`); without it the
// home page is as before (pages/patient/home.test.tsx).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { PickerPerson } from '@/kit/accounts/person-picker';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import PatientHome from './home';
import { emptyHome } from './home-fixtures';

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
];

const picker = { people, currentId: 'p1', addUrl: '/app/family' };

// The exact name: the top bar of the frame has its own button with the person's name.
const trigger = 'Showing Rahima Begum (you). Switch person';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app');
});

describe.each(looks)(
    'patient home with the picker, %s, %s',
    (locale, theme) => {
        it('has one h1 and no axe violation, closed and with the menu open', async () => {
            wear(theme);

            const user = userEvent.setup();
            const { container } = renderKit(
                <PatientHome {...emptyHome} picker={picker} />,
                { locale },
            );

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            await expectNoAxeViolations(container);
            await user.click(
                screen.getByRole('button', {
                    name: /Switch person|অন্য জন বেছে নিন/,
                }),
            );
            // The menu is in a portal at the end of <body>: it is checked on its own.
            await expectNoAxeViolations(await screen.findByRole('menu'));
        });
    },
);

describe('patient home with the picker', () => {
    it('has no picker without the prop, and none for a null', () => {
        const view = renderKit(<PatientHome {...emptyHome} />);

        expect(
            screen.queryByRole('button', { name: /Switch person/ }),
        ).toBeNull();
        expect(screen.queryByText(/Consent needed/)).toBeNull();

        view.rerender(<PatientHome {...emptyHome} picker={null} />);

        expect(
            screen.queryByRole('button', { name: /Switch person/ }),
        ).toBeNull();
    });

    it('shows whose records are shown and keeps the rest of the page', () => {
        renderKit(<PatientHome {...emptyHome} picker={picker} />);

        const main = screen.getByRole('main');

        expect(
            within(main).getByRole('button', { name: trigger }),
        ).toBeVisible();
        expect(within(main).getByText('Whose records you see')).toBeVisible();
        expect(
            within(main).getByRole('link', { name: 'Book a doctor' }),
        ).toBeVisible();
    });

    it('shows "Consent needed" for the dependant as a link to that consent page', () => {
        renderKit(<PatientHome {...emptyHome} picker={picker} />);

        expect(
            screen.getByRole('link', {
                name: 'Consent needed for Nusrat Jahan',
            }),
        ).toHaveAttribute('href', '/app/people/p2/consents/renew');
    });

    it('picking another person posts to the URL of that person', async () => {
        const user = userEvent.setup();
        renderKit(<PatientHome {...emptyHome} picker={picker} />);

        await user.click(screen.getByRole('button', { name: trigger }));
        await user.click(
            await screen.findByRole('menuitemradio', { name: /Nusrat Jahan/ }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/app/pick/p2',
            {},
            expect.any(Object),
        );
    });

    it('"Add family member" opens the URL from the prop', async () => {
        const user = userEvent.setup();
        renderKit(<PatientHome {...emptyHome} picker={picker} />);

        await user.click(screen.getByRole('button', { name: trigger }));
        await user.click(
            await screen.findByRole('menuitem', { name: 'Add family member' }),
        );

        expect(visit).toHaveBeenCalledWith('/app/family');
    });

    it('has no "Add family member" without the URL', async () => {
        const user = userEvent.setup();
        renderKit(
            <PatientHome {...emptyHome} picker={{ ...picker, addUrl: null }} />,
        );

        await user.click(screen.getByRole('button', { name: trigger }));

        expect(await screen.findAllByRole('menuitemradio')).toHaveLength(2);
        expect(
            screen.queryByRole('menuitem', { name: 'Add family member' }),
        ).toBeNull();
    });

    it('keeps Home as the one current menu item', () => {
        renderKit(<PatientHome {...emptyHome} picker={picker} />);

        expect(
            screen.getByRole('link', { name: 'Home', current: 'page' }),
        ).toHaveAttribute('href', '/app');
    });
});
