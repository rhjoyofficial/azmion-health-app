// AD-38 against a lost update (review RW8E2, M10): one save writes every brand key, so the typed
// values and the brand version they stand on are ONE snapshot. Old names are never sent under a
// newer version: Save waits for the fresh values. The page's own save goes on from what is stored.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import {
    answer,
    confirmWithReason,
    lastWrite,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { brandProps } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import type { BrandPageProps } from '@/types/admin-pages';
import BrandIndex from './index';

type User = ReturnType<typeof userEvent.setup>;

const CHANGED = 'This was changed by someone else after you opened the form.';

const first = brandProps();
/** The page after another admin renamed the product. */
const second = brandProps({
    brandVersion: 8,
    values: { ...first.values, nameEn: 'Dorodi Care' },
});

const phone = () => screen.getByRole('textbox', { name: /^Support phone/ });
const productName = () =>
    screen.getByRole('textbox', { name: /^Product name/ });
const save = () => screen.getByRole('button', { name: 'Save' });

async function retype(user: User, box: HTMLElement, text: string) {
    await user.clear(box);
    await user.type(box, text);
}

async function saveBrand(user: User) {
    await user.click(save());
    await confirmWithReason(user, 'Save brand');
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/brand', { permissions: ['admin.brand.set'] });
    vi.stubGlobal(
        'fetch',
        vi.fn(
            async () =>
                new Response(
                    JSON.stringify({ cssVars: {}, contrast: first.contrast }),
                ),
        ),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('brand, a newer version under a kept page', () => {
    it('typing is kept, and nothing is saved until the fresh values are loaded', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<BrandIndex {...first} />);

        await retype(user, phone(), '01334000001');
        rerender(<BrandIndex {...second} />);

        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(phone()).toHaveValue('01334000001');
        expect(save()).toBeDisabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );
        expect(productName()).toHaveValue('Dorodi Care');
        await retype(user, phone(), '01334000001');
        await saveBrand(user);

        expect(lastWrite('visit').data).toMatchObject({
            brandVersion: 8,
            nameEn: 'Dorodi Care',
            supportPhone: '01334000001',
        });
    });

    it('an untouched form goes on from the fresh values', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<BrandIndex {...first} />);

        rerender(<BrandIndex {...second} />);
        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(productName()).toHaveValue('Dorodi Care');
        await saveBrand(user);

        expect(lastWrite('visit').data).toMatchObject({
            brandVersion: 8,
            nameEn: 'Dorodi Care',
        });
    });

    it('its own save is no change by someone else, also when the server trimmed the words', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<BrandIndex {...first} />);
        const stored: BrandPageProps = brandProps({
            brandVersion: 8,
            values: { ...first.values, supportPhone: '01334000001' },
        });

        await retype(user, phone(), ' 01334000001 ');
        await saveBrand(user);
        rerender(<BrandIndex {...stored} />);
        answer('visit', { ...stored });

        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(phone()).toHaveValue('01334000001');
        await saveBrand(user);
        expect(lastWrite('visit').data).toMatchObject({ brandVersion: 8 });
    });
});
