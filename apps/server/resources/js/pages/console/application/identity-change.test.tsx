// The first step of DC-02 after a reviewer accepted documents (W11-A2): whoever changes the name or the
// BMDC number reads before saving that the registration and the NID are checked again.
import { router } from '@inertiajs/react';
import { fireEvent, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    degreePdf,
    formProps,
    nidPictures,
} from '@/kit/test/doctor-own-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { OwnCredential } from '@/types/doctors-pages';
import ApplicationForm from './form';

const accepted = (one: OwnCredential): OwnCredential => ({
    ...one,
    status: 'verified',
    removeUrl: null,
});

const registration: OwnCredential = {
    ...degreePdf,
    id: 'cred-3',
    typeCode: 'bmdc_registration',
    typeName: { bn: 'বিএমডিসি সনদ', en: 'BMDC registration' },
    number: 'SAMPLE-771',
};

const title = /checked again/;

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post: vi.fn(), put: vi.fn(), delete: vi.fn() });
    setPageProps({});
});

const show = (
    credentials: OwnCredential[] = [
        accepted(registration),
        accepted(nidPictures),
        accepted(degreePdf),
    ],
    locale: 'en' | 'bn' = 'en',
) =>
    renderKit(
        <ApplicationForm
            {...formProps}
            status="changes_requested"
            credentials={credentials}
        />,
        { locale },
    );

const type = (name: RegExp, value: string) =>
    fireEvent.change(screen.getByRole('textbox', { name }), {
        target: { value },
    });

const words = () => screen.queryByText(title);

describe('a change of who the doctor is', () => {
    it.each([
        ['the name', /Full name/, 'Sample Farida Begum'],
        ['the number', /BMDC registration number/, 'SAMPLE-772'],
    ])('is announced before the save, for %s', async (_, field, value) => {
        const { container } = show();
        expect(words()).toBeNull();

        type(field, value);

        expect(words()).toBeVisible();
        const box = words()?.closest('[role=status]');
        expect(box).toHaveTextContent('BMDC registration');
        expect(box).toHaveTextContent('National ID');
        expect(box).not.toHaveTextContent('Degree certificate');
        expect(router.put).not.toHaveBeenCalled();
        await expectNoAxeViolations(container);
    });

    it.each([
        ['more spaces in the name', /Full name/, ' Sample  Nasrin Akter '],
        ['small letters', /BMDC registration number/, 'sample771'],
        ['Bangla digits', /BMDC registration number/, 'SAMPLE-৭৭১'],
        ['another title', /^Title/, 'Prof. Dr.'],
    ])('is none with %s', (_, field, value) => {
        show();
        type(field, value);
        expect(words()).toBeNull();
    });

    it('goes away when the old name comes back', () => {
        show();
        type(/Full name/, 'Sample Farida Begum');
        type(/Full name/, 'Sample Nasrin Akter');
        expect(words()).toBeNull();
    });

    it('says nothing when neither document was accepted', () => {
        show([registration, nidPictures, accepted(degreePdf)]);
        type(/Full name/, 'Sample Farida Begum');
        expect(words()).toBeNull();
    });

    it('names only the document that was accepted', () => {
        show([registration, accepted(nidPictures)]);
        type(/Full name/, 'Sample Farida Begum');
        const box = words()?.closest('[role=status]');
        expect(box?.querySelectorAll('li')).toHaveLength(1);
        expect(box).toHaveTextContent('National ID');
    });

    it('has its words in Bangla', () => {
        show(undefined, 'bn');
        fireEvent.change(screen.getByDisplayValue('Sample Nasrin Akter'), {
            target: { value: 'Sample Farida Begum' },
        });
        expect(screen.getByText(/আবার যাচাই/)).toBeVisible();
    });
});
