// The pages of the office about partners (AD-47, AD-48, plan-WP-22): what stands there, and what each tap sends.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    MoreList,
    OfficePartnerPage,
    OfficePartnersPage,
} from '@/types/service-pages';
import Partners from './index';
import Partner from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const say = (key: string) => w('en', `partners.${key}`);

const AT = '/admin/partners/p1';
const list = <T,>(...data: T[]): MoreList<T> => ({
    data,
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: { next: null },
});
const row = {
    id: 'p1',
    name: 'Green Lab',
    kind: 'lab',
    status: 'active',
    isSample: false,
    place: 'Savar, Dhaka',
    openOrders: 2,
    logins: 1,
    url: AT,
} as const;
const listPage: OfficePartnersPage = {
    partners: list(row),
    kinds: ['lab', 'pharmacy'],
    createUrl: '/admin/partners',
};
const page: OfficePartnerPage = {
    partner: {
        ...row,
        upazilaId: 'u1',
        areasServed: ['u1'],
        phone: '02-9876543',
        address: 'Road 5',
        version: 'v1',
    },
    places: {
        districts: [
            { id: 'd1', name: 'Dhaka' },
            { id: 'd2', name: 'Khulna' },
        ],
        upazilas: [
            { id: 'u1', districtId: 'd1', name: 'Savar' },
            { id: 'u2', districtId: 'd1', name: 'Dhamrai' },
            { id: 'u3', districtId: 'd2', name: 'Dacope' },
        ],
    },
    prices: list({
        id: 'l1',
        code: 'CBC-1',
        nameEn: 'Blood count',
        nameBn: 'রক্ত পরীক্ষা',
        taka: 400,
        isActive: true,
        saveUrl: `${AT}/prices/l1`,
    }),
    logins: [
        {
            name: 'Lina Lab',
            phoneMasked: '*******333',
            since: '2027-01-10T06:00:00Z',
            removeUrl: `${AT}/logins/x1/remove`,
        },
    ],
    share: { ownBp: null, forAllBp: 1000, isOwnSide: false, waiting: null },
    actions: {
        save: AT,
        pause: `${AT}/pause`,
        resume: null,
        end: `${AT}/end`,
        addPrice: `${AT}/prices`,
        addLogin: `${AT}/logins`,
        askShare: `${AT}/share`,
    },
    listUrl: '/admin/partners',
};
const waiting = {
    shareBp: 1250,
    askedBy: 'Omar Office',
    note: 'Agreed with them today.',
    askedAt: '2027-01-15T06:00:00Z',
    endsAt: '2027-01-22T06:00:00Z',
    approveUrl: '/admin/money/approvals/a1/approve',
    refuseUrl: '/admin/money/approvals/a1/refuse',
    whyNot: null,
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Nadia Office' } } });
});

const show = (change: Partial<OfficePartnerPage> = {}) =>
    renderKit(<Partner {...page} {...change} />);

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the partner pages, %s',
    (_name, { locale, theme }) => {
        it('are axe clean', async () => {
            applyTheme(theme);
            const first = renderKit(<Partners {...listPage} />, { locale });
            await expectNoAxeViolations(first.container);
            first.unmount();
            const second = renderKit(
                <Partner {...page} share={{ ...page.share, waiting }} />,
                { locale },
            );
            await expectNoAxeViolations(second.container);
        });
    },
);

describe('the list of partners', () => {
    it('makes a new one out of its kind and its name', async () => {
        const user = userEvent.setup();
        renderKit(<Partners {...listPage} />);
        await user.click(screen.getByRole('button', { name: say('add') }));
        const sheet = within(screen.getByRole('dialog'));
        const save = sheet.getByRole('button', { name: 'Save' });
        expect(save).toBeDisabled();
        await user.click(sheet.getByRole('radio', { name: say('kind.lab') }));
        await user.type(sheet.getByRole('textbox'), ' New Lab ');
        await user.click(save);

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/admin/partners',
            { kind: 'lab', name: 'New Lab' },
        ]);
    });
});

describe('one partner', () => {
    it('saves the facts with the version of the page', async () => {
        const user = userEvent.setup();
        show();
        await user.selectOptions(
            screen.getByLabelText(say('areas_district')),
            'd1',
        );
        await user.click(screen.getByRole('checkbox', { name: 'Dhamrai' }));
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit.mock.lastCall?.[0]).toBe(AT);
        expect(visit.mock.lastCall?.[1]).toMatchObject({
            method: 'put',
            data: {
                areas_served: ['u1', 'u2'],
                upazila_id: 'u1',
                version: 'v1',
            },
        });
    });

    it('sends a new price with the version, and never the code', async () => {
        const user = userEvent.setup();
        show();
        await user.click(
            screen.getByRole('button', { name: 'Change: Blood count' }),
        );
        const sheet = within(screen.getByRole('dialog'));
        const price = sheet.getByLabelText(new RegExp(`^${say('price')}`));
        await user.clear(price);
        await user.type(price, '450');
        await user.click(sheet.getByRole('button', { name: 'Save' }));

        expect(visit.mock.lastCall?.[1]).toMatchObject({ method: 'put' });
        expect(visit.mock.lastCall?.[1]?.data).toEqual({
            name_bn: 'রক্ত পরীক্ষা',
            name_en: 'Blood count',
            price_taka: 450,
            is_active: true,
            version: 'v1',
        });
    });

    it('ends only with a reason, and with the version of the page', async () => {
        const user = userEvent.setup();
        show();
        await user.click(screen.getByRole('button', { name: say('end') }));
        const dialog = within(screen.getByRole('alertdialog'));
        await user.type(dialog.getByRole('textbox'), 'They close.');
        await user.click(dialog.getByRole('button', { name: say('end') }));

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            `${AT}/end`,
            { reason: 'They close.', version: 'v1' },
        ]);
    });

    it('asks for another share, also with Bangla digits', async () => {
        const user = userEvent.setup();
        show();
        await user.type(screen.getByLabelText(say('share_new')), '১২.৫');
        await user.type(
            screen.getByLabelText(new RegExp(`^${say('share_note')}`)),
            'Agreed with them today.',
        );
        await user.click(
            screen.getByRole('button', { name: say('share_ask') }),
        );

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            `${AT}/share`,
            { share: '12.5', note: 'Agreed with them today.' },
        ]);
    });

    it('shows a waiting question with buttons only for whoever may answer', async () => {
        const user = userEvent.setup();
        const mine = show({
            share: {
                ...page.share,
                waiting: {
                    ...waiting,
                    approveUrl: null,
                    refuseUrl: null,
                    whyNot: 'asked_yourself',
                },
            },
        });
        expect(screen.getByText(say('share_asked_yourself'))).toBeVisible();
        expect(
            screen.queryByRole('button', { name: say('share_agree') }),
        ).toBeNull();
        mine.unmount();

        show({ share: { ...page.share, waiting } });
        await user.click(
            screen.getByRole('button', { name: say('share_agree') }),
        );
        expect(post.mock.lastCall?.[0]).toBe(waiting.approveUrl);
    });

    it('leaves nothing to press when it has ended', () => {
        show({
            partner: { ...page.partner, status: 'ended' },
            prices: null,
            logins: [],
            actions: {
                save: null,
                pause: null,
                resume: null,
                end: null,
                addPrice: null,
                addLogin: null,
                askShare: null,
            },
        });

        expect(screen.getByText(say('status_text.ended'))).toBeVisible();
        for (const name of ['pause', 'end', 'add_login', 'share_ask']) {
            expect(
                screen.queryByRole('button', { name: say(name) }),
            ).toBeNull();
        }
    });
});
