// AD-38 Brand (plan-WP-09 decisions 25 to 27, 56): names, logo (PNG only), colour tokens and the
// support phone; the live preview from the server; Save stays off while a contrast pair fails;
// one save with a reason and the brand version. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BrandPageProps } from '@/types/admin-pages';
import BrandIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: BrandPageProps = {
    values: {
        nameEn: 'Dorodi',
        nameBn: 'দরদী',
        logo: null,
        colourTokens: { primary: '#0E7C74', ai: '#5B47D6' },
        supportPhone: '01334000000',
    },
    brandVersion: 7,
    tokenNames: ['primary', 'ai'],
    contrast: [
        { name: 'on_primary on primary', ratio: 5.1, passes: true },
        { name: 'white on ai', ratio: 6.3, passes: true },
    ],
    write: { stepUp: true },
    actions: {
        preview: '/admin/brand/preview',
        uploadLogo: '/admin/brand/logo',
        save: '/admin/brand',
        history: '/admin/brand/history',
    },
};

function answer(status: number, body: unknown) {
    return vi.fn(async () => new Response(JSON.stringify(body), { status }));
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/brand', { permissions: ['admin.brand.set'] });
    vi.stubGlobal(
        'fetch',
        answer(200, { cssVars: {}, contrast: props.contrast }),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

const words = {
    en: [
        'Product name',
        'Bangla name',
        'Logo',
        'Colours',
        'Support phone',
        'Preview',
        'Brand history',
    ],
    bn: [
        'পণ্যের নাম',
        'বাংলা নাম',
        'লোগো',
        'রং',
        'সহায়তার ফোন নম্বর',
        'প্রিভিউ',
        'ব্র্যান্ডের ইতিহাস',
    ],
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'brand page, %s',
    (_name, look) => {
        it('has the form, the preview, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<BrandIndex {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: look.locale === 'en' ? 'Brand' : 'ব্র্যান্ড',
                }),
            ).toBeInTheDocument();

            for (const word of words[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('brand page', () => {
    it('keeps Save off while a contrast pair fails', () => {
        renderKit(
            <BrandIndex
                {...props}
                contrast={[
                    {
                        name: 'on_primary on primary',
                        ratio: 2.1,
                        passes: false,
                    },
                ]}
            />,
        );

        expect(
            screen.getAllByText('Too little contrast: hard to read').length,
        ).toBeGreaterThan(0);
        expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    });

    it('asks the server for a new preview when a colour changes', async () => {
        const fetchMock = answer(200, {
            cssVars: { '--color-surface-primary': '#4FC3B8' },
            contrast: [
                { name: 'on_primary on primary', ratio: 2.1, passes: false },
            ],
        });
        vi.stubGlobal('fetch', fetchMock);
        const user = userEvent.setup();
        renderKit(<BrandIndex {...props} />);

        const primary = screen.getByLabelText(/^primary/);
        await user.clear(primary);
        await user.type(primary, '#4FC3B8');

        await waitFor(() =>
            expect(
                screen.getAllByText('Too little contrast: hard to read').length,
            ).toBeGreaterThan(0),
        );
        const [url, init] = fetchMock.mock.calls.at(-1) as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe('/admin/brand/preview');
        expect(JSON.parse(init.body as string)).toEqual({
            nameEn: 'Dorodi',
            nameBn: 'দরদী',
            colourTokens: { primary: '#4FC3B8', ai: '#5B47D6' },
            logoFileId: null,
        });
        expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    });

    it('refuses a colour that is not #RRGGBB before asking the server', async () => {
        const user = userEvent.setup();
        renderKit(<BrandIndex {...props} />);

        const ai = screen.getByLabelText(/^ai/);
        await user.clear(ai);
        await user.type(ai, '#12');

        expect(
            screen.getByText(
                'Type the colour as # and six letters or digits, for example #0E7C74.',
            ),
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    });

    it('takes a PNG logo only and uploads it to the URL from the props', async () => {
        const fetchMock = answer(200, { fileId: 'f7', url: '/brand/logo/f7' });
        vi.stubGlobal('fetch', fetchMock);
        const user = userEvent.setup({ applyAccept: false });
        renderKit(<BrandIndex {...props} />);

        await user.upload(
            screen.getByLabelText(/^Logo file/),
            new File(['x'], 'logo.svg', { type: 'image/svg+xml' }),
        );
        expect(
            screen.getByText('The logo must be a PNG file of at most 1 MB.'),
        ).toBeInTheDocument();
        expect(fetchMock).not.toHaveBeenCalledWith(
            '/admin/brand/logo',
            expect.anything(),
        );

        await user.upload(
            screen.getByLabelText(/^Logo file/),
            new File(['x'], 'logo.png', { type: 'image/png' }),
        );
        await waitFor(() =>
            expect(fetchMock).toHaveBeenCalledWith(
                '/admin/brand/logo',
                expect.anything(),
            ),
        );
        await waitFor(() =>
            expect(
                screen
                    .getAllByRole('img')
                    .some(
                        (img) => img.getAttribute('src') === '/brand/logo/f7',
                    ),
            ).toBe(true),
        );
    });

    it('saves every brand key at once with a reason and the brand version', async () => {
        const user = userEvent.setup();
        renderKit(<BrandIndex {...props} />);

        const phone = screen.getByLabelText(/^Support phone/);
        await user.clear(phone);
        await user.type(phone, '01334000001');
        await user.click(screen.getByRole('button', { name: 'Save' }));
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox'),
            'New support line',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Save brand' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/brand',
            expect.objectContaining({
                method: 'put',
                data: {
                    nameEn: 'Dorodi',
                    nameBn: 'দরদী',
                    colourTokens: { primary: '#0E7C74', ai: '#5B47D6' },
                    supportPhone: '01334000001',
                    logoFileId: null,
                    brandVersion: 7,
                    reason: 'New support line',
                },
            }),
        );
    });

    it('links the brand history', () => {
        renderKit(<BrandIndex {...props} />);

        expect(
            screen.getByRole('link', { name: 'Brand history' }),
        ).toHaveAttribute('href', '/admin/brand/history');
    });
});
