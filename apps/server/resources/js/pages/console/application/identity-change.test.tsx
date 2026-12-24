// DC-02 after a reviewer accepted documents (W11-A2): whoever changes what they prove (the name, the BMDC
// number, a degree, a speciality) reads before saving which ones are checked again. Which document hangs
// on which change is the server's word (`checkedAgain`).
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
import type {
    ApplicationFormPageProps,
    OwnCredential,
} from '@/types/doctors-pages';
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

const specialist: OwnCredential = {
    ...degreePdf,
    id: 'cred-4',
    typeCode: 'specialist_certificate',
    typeName: { bn: 'বিশেষজ্ঞ সনদ', en: 'Specialist certificate' },
};

// Paediatrics stands for general practice here.
const checkedAgain: ApplicationFormPageProps['checkedAgain'] = {
    name: ['cred-1', 'cred-2', 'cred-3', 'cred-4'],
    bmdcNumber: ['cred-2', 'cred-3'],
    degrees: ['cred-1', 'cred-4'],
    specialities: ['cred-4'],
    generalPractice: ['spec-2'],
};

const ALL = [
    'BMDC registration',
    'National ID',
    'Degree certificate',
    'Specialist certificate',
];

const put = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post: vi.fn(), put, delete: vi.fn() });
    setPageProps({});
});

const show = (
    values: Partial<ApplicationFormPageProps> = {},
    locale: 'en' | 'bn' = 'en',
) =>
    renderKit(
        <ApplicationForm
            {...formProps}
            status="changes_requested"
            credentials={[registration, nidPictures, degreePdf, specialist].map(
                accepted,
            )}
            checkedAgain={checkedAgain}
            {...values}
        />,
        { locale },
    );

const type = (name: RegExp, value: string) =>
    fireEvent.change(screen.getByRole('textbox', { name }), {
        target: { value },
    });

const retype = (old: string, value: string) =>
    fireEvent.change(screen.getByDisplayValue(old), { target: { value } });

const words = () => screen.queryByText(/checked again/);

/** The names of the documents in the notice; none without a notice. */
const named = () =>
    [...(words()?.closest('[role=status]')?.querySelectorAll('li') ?? [])].map(
        (one) => one.textContent,
    );

describe('a change of who the doctor is', () => {
    it.each([
        ['the name', /Full name/, 'Sample Farida Begum', ALL],
        [
            'the number',
            /BMDC registration number/,
            'SAMPLE-772',
            ['BMDC registration', 'National ID'],
        ],
    ])(
        'is announced before the save, for %s',
        async (_, field, value, list) => {
            const { container } = show();
            expect(words()).toBeNull();

            type(field, value);

            expect(words()).toBeVisible();
            expect(named()).toEqual(list);
            expect(put).not.toHaveBeenCalled();
            await expectNoAxeViolations(container);
        },
    );

    it('names a document once when both change', () => {
        show();
        type(/Full name/, 'Sample Farida Begum');
        type(/BMDC registration number/, 'SAMPLE-772');
        expect(named()).toEqual(ALL);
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

    it('says nothing when no document was accepted', () => {
        show({
            credentials: [registration, nidPictures, degreePdf],
            checkedAgain: formProps.checkedAgain,
        });
        type(/Full name/, 'Sample Farida Begum');
        expect(words()).toBeNull();
    });

    it('has its words in Bangla', () => {
        show({}, 'bn');
        retype('Sample Nasrin Akter', 'Sample Farida Begum');
        expect(screen.getByText(/আবার যাচাই/)).toBeVisible();
    });
});

describe('a change of the degrees', () => {
    const about = ['Degree certificate', 'Specialist certificate'];

    it.each([
        ['another degree', 'MBBS', 'BDS'],
        ['another institute', 'SBMC', 'DMC'],
        ['another year', '2010', '2011'],
    ])('is announced for %s', (_, old, value) => {
        show();
        expect(words()).toBeNull();
        retype(old, value);
        expect(named()).toEqual(about);
    });

    it('is announced for one more, once something is written in it', () => {
        const { container } = show();
        fireEvent.click(screen.getByText('Add a degree'));
        expect(words()).toBeNull();
        fireEvent.change(
            container.querySelector(
                '[id="qualifications.1.degree"]',
            ) as HTMLInputElement,
            { target: { value: 'FCPS' } },
        );
        expect(named()).toEqual(about);
    });

    it.each([
        ['more spaces', 'MBBS', ' MBBS '],
        ['Bangla digits', '2010', '২০১০'],
    ])('is none with %s', (_, old, value) => {
        show();
        retype(old, value);
        expect(words()).toBeNull();
    });

    it('is none when one is taken away', () => {
        show();
        fireEvent.click(screen.getByLabelText('Remove degree 1'));
        expect(words()).toBeNull();
    });
});

describe('a change of the specialities', () => {
    const both: ApplicationFormPageProps['specialities'] = [
        ...formProps.specialities,
        {
            id: 'spec-3',
            name: { bn: 'চর্মরোগ', en: 'Dermatology' },
            isPrimary: false,
        },
    ];

    it('is announced for one that is added', () => {
        show();
        fireEvent.click(screen.getByLabelText('Dermatology'));
        expect(named()).toEqual(['Specialist certificate']);
    });

    it('is none for general practice', () => {
        show();
        fireEvent.click(screen.getByLabelText('Paediatrics'));
        expect(words()).toBeNull();
    });

    it('is announced when another one is the main one', () => {
        show({ specialities: both });
        expect(words()).toBeNull();
        // The box of the list, then the choice of the main one.
        fireEvent.click(screen.getAllByLabelText('Dermatology')[1]);
        expect(named()).toEqual(['Specialist certificate']);
    });

    it('is none when one is taken away and the main one stays', () => {
        show({ specialities: both });
        fireEvent.click(screen.getAllByLabelText('Dermatology')[0]);
        expect(words()).toBeNull();
    });

    it('is announced when the main one is taken away', () => {
        show({ specialities: both });
        fireEvent.click(screen.getAllByLabelText('Cardiology')[0]);
        expect(named()).toEqual(['Specialist certificate']);
    });
});
