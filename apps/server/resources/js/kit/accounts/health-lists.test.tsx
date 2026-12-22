// Allergies and conditions on a profile (plan-WP-08 decision 9): a row the patient side wrote can be
// added, changed and removed (remove asks first and says what happens); a row a doctor wrote or an
// import brought is read-only here, with "Ask for a correction". Every URL comes from the row.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AllergyRow, ConditionRow } from '@/types/accounts-pages';
import { usePlainRun } from './account-page';
import { AllergyList, ConditionList } from './health-lists';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const penicillin: AllergyRow = {
    id: 'a1',
    substance: 'Penicillin',
    genericName: 'Amoxicillin',
    reaction: 'Rash on both arms',
    severity: 'severe',
    source: 'patient',
    updateUrl: '/app/allergies/a1',
    removeUrl: '/app/allergies/a1',
};

const peanuts: AllergyRow = {
    id: 'a2',
    substance: 'Peanuts',
    genericName: null,
    reaction: null,
    severity: 'unknown',
    source: 'doctor',
    updateUrl: null,
    removeUrl: null,
};

const diabetes: ConditionRow = {
    id: 'c1',
    condition: 'Type 2 diabetes',
    onsetDate: '2019-05-20',
    status: 'active',
    source: 'patient',
    updateUrl: '/app/conditions/c1',
    removeUrl: '/app/conditions/c1',
};

const asthma: ConditionRow = {
    id: 'c2',
    condition: 'Asthma',
    onsetDate: null,
    status: 'resolved',
    source: 'import',
    updateUrl: null,
    removeUrl: null,
};

function Allergies({
    rows = [penicillin, peanuts],
    addUrl = '/app/allergies' as string | null,
    correctionHref = '/app/data-rights' as string | null,
}) {
    const run = usePlainRun();

    return (
        <main>
            <AllergyList
                rows={rows}
                addUrl={addUrl}
                run={run}
                correctionHref={correctionHref}
            />
        </main>
    );
}

function Conditions({
    rows = [diabetes, asthma],
    addUrl = '/app/conditions' as string | null,
}) {
    const run = usePlainRun();

    return (
        <main>
            <ConditionList
                rows={rows}
                addUrl={addUrl}
                run={run}
                correctionHref="/app/data-rights"
            />
        </main>
    );
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

/** Both lists as one page holds them: one <main>, both add forms can be open at once. */
function BothLists() {
    const run = usePlainRun();

    return (
        <main>
            <AllergyList
                rows={[penicillin, peanuts]}
                addUrl="/app/allergies"
                run={run}
                correctionHref="/app/data-rights"
            />
            <ConditionList
                rows={[diabetes, asthma]}
                addUrl="/app/conditions"
                run={run}
                correctionHref="/app/data-rights"
            />
        </main>
    );
}

describe.each(looks)('health lists on one page, %s, %s', (locale, theme) => {
    it('have no axe violation, as lists and with both add forms open', async () => {
        wear(theme);

        const user = userEvent.setup();
        const { container } = renderKit(<BothLists />, { locale });

        await expectNoAxeViolations(container);

        for (const add of container.querySelectorAll('[data-add]')) {
            await user.click(add);
        }

        expect(container.querySelectorAll('form')).toHaveLength(2);
        await expectNoAxeViolations(container);
    });
});

describe.each(looks)('each health list alone, %s, %s', (locale, theme) => {
    it.each([
        ['allergies', <Allergies key="a" />],
        ['conditions', <Conditions key="c" />],
    ] as const)(
        '%s: no axe violation, as a list and with the add form open',
        async (_name, list) => {
            wear(theme);

            const user = userEvent.setup();
            const { container } = renderKit(list, { locale });

            await expectNoAxeViolations(container);
            await user.click(container.querySelector('[data-add]') as Element);
            expect(container.querySelectorAll('form')).toHaveLength(1);
            await expectNoAxeViolations(container);
        },
    );
});

describe('AllergyList', () => {
    it('shows each allergy with what it is, the reaction and how strong', () => {
        renderKit(<Allergies />);

        const rows = within(
            screen.getByRole('list', { name: 'Allergies' }),
        ).getAllByRole('listitem');

        expect(rows).toHaveLength(2);
        expect(rows[0]).toHaveTextContent('Penicillin');
        expect(rows[0]).toHaveTextContent('Amoxicillin');
        expect(rows[0]).toHaveTextContent('Rash on both arms');
        expect(rows[0]).toHaveTextContent('Severe');
    });

    it('keeps a doctor row read-only, with "Ask for a correction"', () => {
        renderKit(<Allergies />);

        const row = within(
            screen.getByRole('list', { name: 'Allergies' }),
        ).getAllByRole('listitem')[1] as HTMLElement;

        expect(row).toHaveTextContent('Added by a doctor');
        expect(within(row).queryByRole('button')).toBeNull();
        expect(
            within(row).getByRole('link', { name: 'Ask for a correction' }),
        ).toHaveAttribute('href', '/app/data-rights');
    });

    it('says so when there is none, and offers no form to a reader', () => {
        renderKit(<Allergies rows={[]} addUrl={null} />);

        expect(screen.getByText('No allergies listed.')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Add allergy' }),
        ).toBeNull();
    });

    it('adds an allergy: POST to the add URL with the four fields', async () => {
        const user = userEvent.setup();
        renderKit(<Allergies />);

        await user.click(screen.getByRole('button', { name: 'Add allergy' }));
        await user.type(screen.getByLabelText(/What causes it/), ' Dust ');
        await user.type(screen.getByLabelText(/What happens/), 'Sneezing');
        await user.selectOptions(screen.getByLabelText(/How strong/), 'mild');
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/allergies');
        expect(post.mock.calls[0]?.[1]).toEqual({
            substance: 'Dust',
            generic_name: null,
            reaction: 'Sneezing',
            severity: 'mild',
        });
    });

    it('asks for the substance before sending, and shows saving once sent', async () => {
        const user = userEvent.setup();
        renderKit(<Allergies />);

        await user.click(screen.getByRole('button', { name: 'Add allergy' }));
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('Type what causes the allergy.')).toBeVisible();

        await user.type(screen.getByLabelText(/What causes it/), 'Dust');

        // A busy button is named "Loading Save": keep the element from before the click.
        const save = screen.getByRole('button', { name: 'Save' });

        await user.click(save);
        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('shows what the server refused under the field of the open form', async () => {
        signedIn({ errors: { substance: 'Use letters only.' } });

        const user = userEvent.setup();
        renderKit(<Allergies />);

        await user.click(screen.getByRole('button', { name: 'Add allergy' }));

        expect(screen.getByText('Use letters only.')).toBeVisible();
    });

    it('changes an allergy: the form starts filled and PUTs to the row URL', async () => {
        const user = userEvent.setup();
        renderKit(<Allergies />);

        await user.click(
            screen.getByRole('button', { name: 'Change Penicillin' }),
        );

        expect(screen.getByLabelText(/What causes it/)).toHaveValue(
            'Penicillin',
        );
        expect(screen.getByLabelText(/How strong/)).toHaveValue('severe');

        await user.selectOptions(
            screen.getByLabelText(/How strong/),
            'moderate',
        );
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/allergies/a1');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'put',
            data: {
                substance: 'Penicillin',
                generic_name: 'Amoxicillin',
                reaction: 'Rash on both arms',
                severity: 'moderate',
            },
        });
    });

    it('removes only after a confirm that says what happens', async () => {
        const user = userEvent.setup();
        renderKit(<Allergies />);

        await user.click(
            screen.getByRole('button', { name: 'Remove Penicillin' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove Penicillin?',
        });

        expect(dialog).toHaveTextContent(
            'It leaves this list, and doctors will no longer see it here.',
        );
        expect(visit).not.toHaveBeenCalled();
        await expectNoAxeViolations(dialog);

        await user.click(
            within(dialog).getByRole('button', { name: 'Remove' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/allergies/a1');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
    });
});

describe('ConditionList', () => {
    it('shows each condition with since when and whether it is still there', () => {
        renderKit(<Conditions />);

        const rows = within(
            screen.getByRole('list', { name: 'Health conditions' }),
        ).getAllByRole('listitem');

        expect(rows[0]).toHaveTextContent('Type 2 diabetes');
        expect(rows[0]).toHaveTextContent('Since 20/05/2019');
        expect(rows[0]).toHaveTextContent('Still there');
        expect(rows[1]).toHaveTextContent('Asthma');
        expect(rows[1]).toHaveTextContent('Gone now');
        expect(rows[1]).toHaveTextContent('From an older record');
        expect(within(rows[1] as HTMLElement).queryByRole('button')).toBeNull();
    });

    it('adds a condition: POST with the text, the date as DD/MM/YYYY and the status', async () => {
        const user = userEvent.setup();
        renderKit(<Conditions />);

        await user.click(
            screen.getByRole('button', { name: 'Add health condition' }),
        );
        await user.type(
            screen.getByLabelText(/Condition/),
            'High blood pressure',
        );
        await user.type(screen.getByLabelText(/Since when/), '01/02/2020');
        await user.selectOptions(
            screen.getByLabelText(/Is it still there/),
            'active',
        );
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(post.mock.calls[0]?.[0]).toBe('/app/conditions');
        expect(post.mock.calls[0]?.[1]).toEqual({
            condition: 'High blood pressure',
            onset_date: '01/02/2020',
            status: 'active',
        });
    });

    it('sends no date when none was typed, and asks for the condition', async () => {
        const user = userEvent.setup();
        renderKit(<Conditions rows={[]} />);

        expect(screen.getByText('No health conditions listed.')).toBeVisible();

        await user.click(
            screen.getByRole('button', { name: 'Add health condition' }),
        );
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('Type the condition.')).toBeVisible();

        await user.type(screen.getByLabelText(/Condition/), 'Migraine');
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(post.mock.calls[0]?.[1]).toEqual({
            condition: 'Migraine',
            onset_date: null,
            status: 'unknown',
        });
    });

    it('changes a condition: the form starts filled and PUTs to the row URL', async () => {
        const user = userEvent.setup();
        renderKit(<Conditions />);

        await user.click(
            screen.getByRole('button', { name: 'Change Type 2 diabetes' }),
        );

        expect(screen.getByLabelText(/Since when/)).toHaveValue('20/05/2019');

        await user.selectOptions(
            screen.getByLabelText(/Is it still there/),
            'resolved',
        );
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0]?.[0]).toBe('/app/conditions/c1');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'put',
            data: {
                condition: 'Type 2 diabetes',
                onset_date: '20/05/2019',
                status: 'resolved',
            },
        });
    });
});
