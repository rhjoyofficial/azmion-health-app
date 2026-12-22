// The boxes of a card that stays on the page while fresh props arrive (another save on the same
// page). The NID and address card sends no row version (plan-WP-08 decision 7), so a box nobody
// touched follows the saved address and is not sent: an old address sent beside a new NID would
// undo what another manager wrote. And a health row that is gone must not leave its list without "Add".
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import type { AllergyRow, ConditionRow } from '@/types/accounts-pages';
import { usePlainRun } from './account-page';
import { AllergyList, ConditionList } from './health-lists';
import { IdentityCard } from './identity-card';
import { signedIn } from '@/kit/test/accounts';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

function Card({ address }: { address: string }) {
    return (
        <IdentityCard
            nidMasked="*********4321"
            address={address}
            showUrl={null}
            saveUrl="/app/people/p1/identity"
            run={usePlainRun()}
        />
    );
}

const allergy: AllergyRow = {
    id: 'a1',
    substance: 'Penicillin',
    genericName: null,
    reaction: null,
    severity: 'mild',
    source: 'patient',
    updateUrl: '/app/allergies/a1',
    removeUrl: '/app/allergies/a1',
};

const condition: ConditionRow = {
    id: 'c1',
    condition: 'Diabetes',
    onsetDate: null,
    status: 'active',
    source: 'patient',
    updateUrl: '/app/conditions/c1',
    removeUrl: '/app/conditions/c1',
};

function Allergies({ rows }: { rows: AllergyRow[] }) {
    return (
        <AllergyList rows={rows} addUrl="/app/allergies" run={usePlainRun()} />
    );
}

function Conditions({ rows }: { rows: ConditionRow[] }) {
    return (
        <ConditionList
            rows={rows}
            addUrl="/app/conditions"
            run={usePlainRun()}
        />
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('IdentityCard, fresh props', () => {
    it('opens with the address saved now, not the one of the first render', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Card address="House 12, Amtali" />);

        view.rerender(<Card address="House 40, Barguna" />);
        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );

        expect(screen.getByLabelText(/Address/)).toHaveValue(
            'House 40, Barguna',
        );
    });

    it('never sends an old address nobody typed', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Card address="House 12, Amtali" />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );
        await user.type(screen.getByLabelText(/NID number/), '1234567890');
        view.rerender(<Card address="House 40, Barguna" />);
        await user.click(screen.getByRole('button', { name: 'Save' }));

        // Not even the newer one: the server leaves alone what is not sent.
        expect((visit.mock.calls[0]?.[1] as { data: object }).data).toEqual({
            nid: '1234567890',
        });
    });

    it('keeps an address the person typed', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Card address="House 12, Amtali" />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );
        await user.clear(screen.getByLabelText(/Address/));
        view.rerender(<Card address="House 40, Barguna" />);

        expect(screen.getByLabelText(/Address/)).toHaveValue('');
    });
});

describe('health lists, a row that is gone', () => {
    it('allergies: the open form of a removed row closes and "Add" is back', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Allergies rows={[allergy]} />);

        await user.click(
            screen.getByRole('button', { name: 'Change Penicillin' }),
        );
        expect(screen.getByRole('button', { name: 'Save' })).toBeVisible();
        view.rerender(<Allergies rows={[]} />);

        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
        expect(
            screen.getByRole('button', { name: /Add allergy/ }),
        ).toBeVisible();
    });

    it('conditions: the open form of a removed row closes and "Add" is back', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Conditions rows={[condition]} />);

        await user.click(
            screen.getByRole('button', { name: 'Change Diabetes' }),
        );
        view.rerender(<Conditions rows={[]} />);

        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
        expect(
            screen.getByRole('button', { name: /Add health condition/ }),
        ).toBeVisible();
    });
});
