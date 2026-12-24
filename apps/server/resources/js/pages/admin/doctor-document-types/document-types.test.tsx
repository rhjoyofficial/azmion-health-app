// The documents a doctor must send (plan-WP-11 decision 15; R9, L5): what a save carries, the type that is fixed, and the
// one that may never hold a number.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    DocumentTypeRow,
    DocumentTypesPageProps,
} from '@/types/doctors-pages';
import DoctorDocumentTypes from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const word = (key: string, values = {}) =>
    w('en', `doctors_admin.${key}`, values);

function type(over: Partial<DocumentTypeRow> = {}): DocumentTypeRow {
    return {
        code: 'training',
        name: { bn: 'প্রশিক্ষণের সনদ', en: 'Training certificate' },
        isRequired: false,
        requiredWhen: 'always',
        accepts: ['image/jpeg', 'application/pdf'],
        hasNumber: true,
        hasExpiry: true,
        sort: 40,
        isActive: true,
        isLocked: false,
        version: 'W/"t1"',
        save: { url: '/admin/doctor-document-types/t-1', stepUp: true },
        ...over,
    };
}

const props: DocumentTypesPageProps = {
    types: [
        type({
            code: 'bmdc_registration',
            name: { bn: 'বিএমডিসি রেজিস্ট্রেশন', en: 'BMDC registration' },
            isRequired: true,
            isLocked: true,
            sort: 10,
        }),
        type({
            code: 'nid',
            name: { bn: 'এনআইডি', en: 'NID' },
            hasNumber: false,
            sort: 20,
        }),
        type(),
    ],
    formats: ['image/jpeg', 'image/png', 'application/pdf'],
    actions: {
        create: { url: '/admin/doctor-document-types', stepUp: true },
        specialities: '/admin/specialities',
    },
};

const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const field = (key: string) =>
    screen.getByRole('textbox', {
        name: new RegExp(`^${word(`types.form.${key}`)}`),
    });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctor-document-types', {
        permissions: ['doctors.specialities.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'document types, %s',
    (_name, look) => {
        it('has its words and no axe violation, the form open or not', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <DoctorDocumentTypes {...props} />,
                {
                    locale: look.locale,
                },
            );
            await expectNoAxeViolations(container);

            await press(w(look.locale, 'doctors_admin.types.add'));
            await expectNoAxeViolations(screen.getByRole('dialog'));
        });
    },
);

describe('document types', () => {
    it('offers no change of the BMDC registration and says why', () => {
        renderKit(<DoctorDocumentTypes {...props} />);

        expect(
            screen.queryByRole('button', { name: 'Change BMDC registration' }),
        ).toBeNull();
        expect(screen.getByText(word('types.locked'))).toBeInTheDocument();
    });

    it('sends the whole row with its version and the reason', async () => {
        renderKit(<DoctorDocumentTypes {...props} />);
        await press('Change Training certificate');
        await userEvent.click(
            screen.getByRole('switch', {
                name: new RegExp(`^${word('types.form.required')}`),
            }),
        );
        await userEvent.type(field('reason'), 'The rules changed');
        await press(word('types.form.save'));

        expect(visit.mock.calls[0]?.[0]).toBe(
            '/admin/doctor-document-types/t-1',
        );
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'patch',
            data: {
                name_bn: 'প্রশিক্ষণের সনদ',
                name_en: 'Training certificate',
                is_required: true,
                required_when: 'always',
                accepts: ['image/jpeg', 'application/pdf'],
                has_number: true,
                has_expiry: true,
                sort: 40,
                is_active: true,
                reason: 'The rules changed',
                version: 'W/"t1"',
            },
        });
    });

    it('sends the version of the values in the form, also when the page has a newer row', async () => {
        const { rerender } = renderKit(<DoctorDocumentTypes {...props} />);
        await press('Change Training certificate');
        rerender(
            <DoctorDocumentTypes
                {...props}
                types={[
                    type({
                        version: 'W/"t2"',
                        name: { bn: 'নতুন নাম', en: 'New name' },
                    }),
                ]}
            />,
        );
        await userEvent.type(field('reason'), 'Why');
        await press(word('types.form.save'));

        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            data: { name_en: 'Training certificate', version: 'W/"t1"' },
        });
    });

    it('never lets the NID have a number', async () => {
        renderKit(<DoctorDocumentTypes {...props} />);
        await press('Change NID');

        expect(
            screen.getByRole('switch', {
                name: new RegExp(`^${word('types.form.has_number')}`),
            }),
        ).toBeDisabled();
        expect(
            screen.getByText(word('types.form.has_number.nid')),
        ).toBeVisible();
    });

    it('warns under the number switch, and adds a type only when its fields are there', async () => {
        renderKit(<DoctorDocumentTypes {...props} />);
        await press(word('types.add'));
        const form = screen.getByRole('dialog');
        expect(
            within(form).getByText(word('types.form.has_number.hint')),
        ).toBeVisible();

        await press(word('types.form.save'));
        expect(post).not.toHaveBeenCalled();
        expect(
            within(form).getAllByText(w('en', 'forms.required')).length,
        ).toBe(3);

        await userEvent.type(field('name_bn'), 'কোর্সের সনদ');
        await userEvent.type(field('name_en'), 'Course certificate');
        await userEvent.type(field('reason'), 'New need');
        await press(word('types.form.save'));
        expect(post.mock.calls[0]?.[0]).toBe('/admin/doctor-document-types');
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            name_en: 'Course certificate',
            has_number: false,
            sort: 50,
        });
        expect(post.mock.calls[0]?.[1]).not.toHaveProperty('version');
    });
});
