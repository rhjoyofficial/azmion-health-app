// AD-13 (browser walk N9): a department and its speciality often have the same name; their buttons must not.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { GENERAL, specialitiesPage } from '@/kit/test/fee-fixtures';
import { renderKit } from '@/kit/test/render';
import type { SpecialitiesPageProps } from '@/types/doctors-pages';
import Specialities from './index';

const catalogue = specialitiesPage.catalogue as NonNullable<
    SpecialitiesPageProps['catalogue']
>;

it.each(['en', 'bn'] as const)('no two buttons say the same, %s', (locale) => {
    setAdminPage('/admin/specialities');
    renderKit(
        <Specialities
            catalogue={{
                ...catalogue,
                departments: [{ ...catalogue.departments[0], name: GENERAL }],
            }}
            fees={null}
        />,
        { locale },
    );
    const names = screen
        .getAllByRole('button')
        .map(
            (button) => button.getAttribute('aria-label') ?? button.textContent,
        )
        .filter((name) => name?.includes(GENERAL[locale]));

    expect(names.length).toBeGreaterThanOrEqual(3);
    expect(new Set(names).size).toBe(names.length);
});
