// The sheets the second browser walk saw without space at the sides (N3), on a phone and on a desktop, at their real width.
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { sampleIdentity } from '@/kit/doctors/review-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';
import { doctorPage } from '@/kit/test/fee-fixtures';
import { w } from '@/kit/test/lang-words';
import type { DoctorProfileTab, DocumentTypeRow } from '@/types/doctors-pages';
import DoctorDocumentTypes from './doctor-document-types/index';
import DoctorShow from './doctors/show';

const type: DocumentTypeRow = {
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
};
const types = (
    <DoctorDocumentTypes
        types={[type]}
        formats={['image/jpeg', 'application/pdf']}
        actions={{
            create: { url: '/admin/doctor-document-types', stepUp: true },
            specialities: '/admin/specialities',
        }}
    />
);
const profile: DoctorProfileTab = {
    sex: 'male',
    languages: ['bn', 'en'],
    bioBn: null,
    bioEn: null,
    photoUrl: null,
    qualifications: sampleIdentity.qualifications,
    specialities: sampleIdentity.specialities,
    pendingChange: null,
    choices: {
        sexes: ['female', 'male', 'other'],
        languages: ['bn', 'en'],
        specialities: [{ id: 's-3', name: { bn: 'চর্ম রোগ', en: 'Skin' } }],
        maxSpecialities: 2,
    },
    actions: {
        saveIdentity: '/admin/doctors/d-1/identity',
        saveSpecialities: '/admin/doctors/d-1/specialities',
        correctBmdc: { url: '/admin/doctors/d-1/bmdc', stepUp: true },
    },
};
const doctor = (
    <DoctorShow
        {...doctorPage()}
        tabs={[{ key: 'profile', url: '/admin/doctors/d-1?tab=profile' }]}
        tab="profile"
        fees={null}
        profile={profile}
    />
);

describe.each([360, 1280])('%i wide', (width) => {
    it.each([
        ['a new document type', types, 'doctors_admin.types.add', {}],
        [
            'a document type',
            types,
            'doctors_admin.types.edit.name',
            { name: 'Training certificate' },
        ],
        ['name and degrees', doctor, 'doctors_admin.profile.edit', {}],
        ['specialities', doctor, 'doctors_admin.profile.specialities.edit', {}],
    ])('%s', async (_name, screen, button, values) => {
        await page.viewport(width, 900);
        await renderKitPage(screen, { url: '/admin/doctors/d-1' });
        await page
            .getByRole('button', { name: w('en', button, values), exact: true })
            .click();
        await expect.element(page.getByRole('dialog')).toBeVisible();

        const sheet = document.querySelector('[role="dialog"]') as HTMLElement;
        await Promise.all(sheet.getAnimations().map((move) => move.finished));
        const edge = sheet.getBoundingClientRect();
        const controls = [
            ...sheet.querySelectorAll<HTMLElement>(
                '[data-slot="overlay-body"] :is(input, textarea, select, button)',
            ),
        ].filter((control) => control.getBoundingClientRect().width > 1);
        expect(controls.length).toBeGreaterThan(1);
        for (const control of controls) {
            const box = control.getBoundingClientRect();
            expect(box.left - edge.left).toBeGreaterThanOrEqual(12);
            expect(edge.right - box.right).toBeGreaterThanOrEqual(12);
        }
    });
});
