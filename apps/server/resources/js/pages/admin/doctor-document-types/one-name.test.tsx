// The page of the document types has one name (browser walk N8): the button that leads there, the heading, and its place in
// the menu under "Specialities and fees".
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import DoctorDocumentTypes from './index';

it.each(['en', 'bn'] as const)(
    'has one name and its place in the menu, %s',
    (locale) => {
        setAdminPage('/admin/doctor-document-types', {
            permissions: ['doctors.specialities.manage'],
        });
        renderKit(
            <DoctorDocumentTypes
                types={[]}
                formats={['image/jpeg']}
                actions={{
                    create: {
                        url: '/admin/doctor-document-types',
                        stepUp: true,
                    },
                    specialities: '/admin/specialities',
                }}
            />,
            { locale },
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            w(locale, 'fees.specialities.document_types'),
        );
        expect(
            screen
                .getAllByRole('link', { current: 'page' })
                .map((link) => link.getAttribute('href')),
        ).toEqual(['/admin/specialities']);
    },
);
