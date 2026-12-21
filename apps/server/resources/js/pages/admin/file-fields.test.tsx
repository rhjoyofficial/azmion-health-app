// WP-09 step 5 follow-up D3 (screens.md R1-3; the owner's round of 21 Dec): the four WP-09 file
// fields (rule import, area import, brand logo, CMS picture) use the kit's file picker. It shows
// the kit's button and the chosen file's name, or "No file chosen", in the page language, never
// the browser's own words. The real file input stays: the same label, the same accept list, in
// reach of the keyboard, and disabled when the field is. The button words are for the eye only:
// the input is the one control a keyboard or a screen reader meets.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { CmsBlockEditor } from '@/kit/content/cms-block-editor';
import type { Locale } from '@/kit/i18n/i18n';
import { RuleSetEditor } from '@/kit/rules/rule-set-editor';
import { BASE, draftProps } from '@/kit/rules/test-fixtures';
import { setAdminPage } from '@/kit/test/admin';
import { areasProps, brandProps } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import AreasIndex from './areas/index';
import BrandIndex from './brand/index';

const picker = {
    en: { choose: 'Choose file', none: 'No file chosen' },
    bn: { choose: 'ফাইল বেছে নিন', none: 'কোনো ফাইল বেছে নেওয়া হয়নি' },
} as const;

type Field = {
    name: string;
    url: string;
    permissions: string[];
    /** The lang key of the field's label (unchanged by the picker). */
    label: string;
    /** The accept list the field has today (the picker never loosens it). */
    accept: string;
    file: () => File;
    render: (disabled?: boolean) => ReactElement;
};

const fields: Field[] = [
    {
        name: 'rule import (AD-25)',
        url: `${BASE}/set-3`,
        permissions: [],
        label: 'admin_rules.import.file_label',
        accept: '.csv,text/csv',
        file: () => new File(['code\nx'], 'signs.csv', { type: 'text/csv' }),
        render: () => <RuleSetEditor {...draftProps()} />,
    },
    {
        name: 'area import (AD-34)',
        url: '/admin/areas/d1/children',
        permissions: ['admin.areas.manage'],
        label: 'admin_areas.import.file',
        accept: '.csv,text/csv',
        file: () =>
            new File(['code,parent_code'], 'bbs.csv', { type: 'text/csv' }),
        render: () => <AreasIndex {...areasProps()} />,
    },
    {
        name: 'brand logo (AD-38)',
        url: '/admin/brand',
        permissions: ['admin.brand.set'],
        label: 'admin_brand.logo.file',
        accept: 'image/png',
        file: () => new File(['x'], 'logo.png', { type: 'image/png' }),
        render: () => <BrandIndex {...brandProps()} />,
    },
    {
        name: 'CMS picture (AD-39, AD-40 editor)',
        url: '/admin/cms/entries/p3',
        permissions: ['admin.web_pages.edit'],
        label: 'admin_cms.image.label',
        accept: 'image/png,image/jpeg',
        file: () => new File(['x'], 'clinic.jpg', { type: 'image/jpeg' }),
        render: (disabled = false) => (
            <CmsBlockEditor
                blocks={[]}
                onChange={() => undefined}
                uploadUrl="/admin/cms/images"
                disabled={disabled}
            />
        ),
    },
];

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(fields.map((field) => [field.name, field] as const))(
    'file field, %s',
    (_name, field) => {
        beforeEach(() => {
            vi.clearAllMocks();
            setAdminPage(field.url, { permissions: field.permissions });
            // One answer for the brand preview and for an upload (logo or picture).
            vi.stubGlobal(
                'fetch',
                vi.fn(
                    async () =>
                        new Response(
                            JSON.stringify({
                                cssVars: {},
                                contrast: brandProps().contrast,
                                fileId: 'f7',
                                url: '/media/f7',
                            }),
                            { status: 200 },
                        ),
                ),
            );
        });

        it.each(['en', 'bn'] as const)(
            'shows the kit button and "No file chosen" in %s, then the chosen file name',
            async (locale: Locale) => {
                const user = userEvent.setup();
                renderKit(field.render(), { locale });
                const input = screen.getByLabelText(w(locale, field.label));

                expect(input).toHaveAttribute('type', 'file');
                expect(input).toHaveAttribute('accept', field.accept);
                expect(
                    screen.getByText(picker[locale].choose),
                ).toBeInTheDocument();
                expect(
                    screen.getByText(picker[locale].none),
                ).toBeInTheDocument();

                const file = field.file();
                await user.upload(input, file);

                await waitFor(() =>
                    expect(screen.getByText(file.name)).toBeInTheDocument(),
                );
                expect(screen.queryByText(picker[locale].none)).toBeNull();
            },
        );

        it('keeps the real input as the one control, in reach of the keyboard', async () => {
            const user = userEvent.setup();
            renderKit(field.render());
            const input = screen.getByLabelText(w('en', field.label));

            expect(input).not.toHaveAttribute('hidden');
            expect(input).not.toHaveAttribute('tabindex', '-1');
            expect(
                screen.queryByRole('button', { name: picker.en.choose }),
            ).toBeNull();

            for (
                let presses = 0;
                presses < 80 && document.activeElement !== input;
                presses++
            ) {
                await user.tab();
            }

            expect(input).toHaveFocus();
        });
    },
);

describe('file field, disabled', () => {
    it('the CMS picture input is disabled when the editor is', () => {
        setAdminPage('/admin/cms/entries/p3', {
            permissions: ['admin.web_pages.edit'],
        });
        renderKit(fields[3]!.render(true));

        expect(
            screen.getByLabelText(w('en', 'admin_cms.image.label')),
        ).toBeDisabled();
    });
});
