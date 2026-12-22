// The profile form and the row version (plan-WP-08 decision 8): the version travels WITH the values
// the form started from, as one snapshot. Fresh props that arrive while the form keeps its state
// (another action on the page, a step-up repeat) must never put a NEW version beside OLD values:
// that save would pass the stale check and overwrite what someone else saved in between.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, stepUp, tabs } from '@/kit/accounts/test-support';
import { renderKit } from '@/kit/test/render';
import type { ProfilePageProps } from '@/types/accounts-pages';
import Profile from './profile';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: ProfilePageProps = {
    tabs,
    person: {
        personId: 'p1',
        name: 'Rahima Begum',
        age: 46,
        sex: 'female',
        birthDate: '1980-03-09',
        preferredLanguage: 'bn',
        upazilaId: 'u2',
        bloodGroup: 'O+',
        allergies: [],
        conditions: [],
        nidMasked: null,
        address: null,
        completenessPct: 100,
        missingFields: [],
    },
    version: 'v-1',
    editable: [
        'display_name',
        'birth_date',
        'sex',
        'preferred_language',
        'upazila_id',
        'blood_group',
    ],
    areas: {
        districts: [{ id: 'd1', name: 'Barguna' }],
        upazilas: [
            { id: 'u1', districtId: 'd1', name: 'Amtali' },
            { id: 'u2', districtId: 'd1', name: 'Barguna Sadar' },
        ],
    },
    languages: ['bn', 'en'],
    ownAccountAge: 16,
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/account',
        saveIdentity: '/app/account/identity',
        showNid: null,
        addAllergy: '/app/people/p1/allergies',
        addCondition: '/app/people/p1/conditions',
        changePhone: '/app/settings/security',
    },
};

/** What operations saved in between: another name, another upazila, the next version. */
const fresh: ProfilePageProps = {
    ...props,
    version: 'v-2',
    person: { ...props.person, name: 'Rahima Khatun', upazilaId: 'u1' },
};

function save() {
    return within(
        screen.getByRole('region', { name: 'Personal details' }),
    ).getByRole('button', { name: 'Save' });
}

function sent(index = 0) {
    return (visit.mock.calls[index]![1] as { data: unknown }).data;
}

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('profile page, stale version', () => {
    it('an untouched save after fresh props sends the old values with the OLD version', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Profile {...props} />);

        view.rerender(<Profile {...fresh} />);
        await user.click(save());

        expect(sent()).toEqual({
            name: 'Rahima Begum',
            birth_date: '09/03/1980',
            sex: 'female',
            upazila_id: 'u2',
            preferred_language: 'bn',
            blood_group: 'O+',
            version: 'v-1',
        });
    });

    it('an edited save after fresh props still sends the version the edit started from', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Profile {...props} />);
        const form = screen.getByRole('region', { name: 'Personal details' });

        await user.selectOptions(
            within(form).getByLabelText(/Blood group/),
            'B+',
        );
        view.rerender(<Profile {...fresh} />);
        await user.click(save());

        expect(sent()).toMatchObject({
            name: 'Rahima Begum',
            upazila_id: 'u2',
            blood_group: 'B+',
            version: 'v-1',
        });
    });

    it('after a save the saved values and their version are the new start', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Profile {...props} />);

        await user.click(save());

        const callbacks = visit.mock.calls[0]?.[1] as {
            onSuccess?: (page: Page) => void;
            onFinish?: () => void;
        };

        view.rerender(<Profile {...fresh} />);
        act(() => {
            callbacks.onSuccess?.({
                props: { ...fresh, errors: {}, problem: null },
            } as unknown as Page);
            callbacks.onFinish?.();
        });

        expect(
            within(
                screen.getByRole('region', { name: 'Personal details' }),
            ).getByLabelText(/Full name/),
        ).toHaveValue('Rahima Khatun');

        await user.click(save());

        expect(sent(1)).toMatchObject({
            name: 'Rahima Khatun',
            upazila_id: 'u1',
            version: 'v-2',
        });
    });

    it('a save the step-up dialog holds back takes no new start', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Profile {...props} />);

        await user.click(save());

        const callbacks = visit.mock.calls[0]?.[1] as {
            onSuccess?: (page: Page) => void;
        };

        view.rerender(<Profile {...fresh} />);
        act(() =>
            callbacks.onSuccess?.({
                props: {
                    ...fresh,
                    errors: {},
                    problem: { code: 'step_up_required' },
                },
            } as unknown as Page),
        );

        expect(
            within(
                screen.getByRole('region', { name: 'Personal details' }),
            ).getByLabelText(/Full name/),
        ).toHaveValue('Rahima Begum');
    });

    // The corrected case: behind the open step-up dialog the page is hidden from the roles.
    it('a save the step-up dialog holds back takes no new start, seen behind the dialog', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Profile {...props} />);

        await user.click(save());

        const callbacks = visit.mock.calls[0]?.[1] as {
            onSuccess?: (page: Page) => void;
        };

        view.rerender(<Profile {...fresh} />);
        act(() =>
            callbacks.onSuccess?.({
                props: {
                    ...fresh,
                    errors: {},
                    problem: { code: 'step_up_required' },
                },
            } as unknown as Page),
        );

        expect(
            within(
                screen.getByRole('region', {
                    name: 'Personal details',
                    hidden: true,
                }),
            ).getByLabelText(/Full name/),
        ).toHaveValue('Rahima Begum');
    });
});
