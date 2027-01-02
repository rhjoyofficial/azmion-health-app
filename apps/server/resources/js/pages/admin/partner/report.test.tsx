// What a laboratory reads when its report did not go (AD-64, finding 42 of the walk, 2 January 2027): whose fault it is, and what helps.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { UploadBroke, VaultUpload } from '@/lib/vault-upload';
import { preparePhoto } from '@/pages/patient/vault/parts/prepare';
import PartnerReport from './report';

vi.mock('@/pages/patient/vault/parts/prepare', async (importOriginal) => ({
    ...(await importOriginal<
        typeof import('@/pages/patient/vault/parts/prepare')
    >()),
    preparePhoto: vi.fn(),
}));

const AT = '/admin/partner/orders/o1';
const page = {
    number: 'SO-1',
    partner: 'City Lab',
    patient: { name: 'Rahima Begum', age: 36 },
    title: 'CBC',
    rules: {
        accept: ['image/jpeg'],
        maxPages: 10,
    } as unknown as Parameters<typeof PartnerReport>[0]['rules'],
    openUrl: `${AT}/report/uploads`,
    saveUrl: `${AT}/report`,
    backUrl: AT,
};

beforeEach(() => {
    setPageProps({});
    URL.createObjectURL = vi.fn(() => 'blob:page');
    URL.revokeObjectURL = vi.fn();
    vi.mocked(preparePhoto).mockResolvedValue(new Blob(['page']));
});

const offline = new UploadBroke(null, null, false, true);
const server = new UploadBroke(null, 1, false, false);
const gone = new UploadBroke(null, null, false, false, false, true, true);

it.each([
    ['the line is dead', offline, 'again'],
    ['our server failed', server, 'our_side'],
    ['something else broke', new Error('no idea'), 'our_side'],
    ['the order takes no report any more', gone, 'closed'],
] as const)(
    'says what it was when %s, in both languages',
    async (_case, broke, key) => {
        const send = vi
            .spyOn(VaultUpload.prototype, 'send')
            .mockRejectedValue(broke);

        for (const locale of ['en', 'bn'] as const) {
            const user = userEvent.setup();
            const { container, unmount } = renderKit(
                <PartnerReport {...page} />,
                { locale },
            );
            await user.upload(
                container.querySelector('input[type=file]') as HTMLInputElement,
                new File(['x'], 'a.jpg', { type: 'image/jpeg' }),
            );
            await user.click(await screen.findByRole('checkbox'));
            await user.click(
                screen.getByRole('button', {
                    name: w(locale, 'partner_desk.report.send'),
                }),
            );

            expect(
                await screen.findByText(
                    w(locale, `partner_desk.report.${key}`),
                ),
            ).toBeInTheDocument();
            unmount();
        }

        send.mockRestore();
    },
);

it('keeps the words of the server when it gave some', async () => {
    const send = vi
        .spyOn(VaultUpload.prototype, 'send')
        .mockRejectedValue(
            new UploadBroke('This page is too small.', 1, true, false),
        );
    const user = userEvent.setup();
    const { container } = renderKit(<PartnerReport {...page} />);
    await user.upload(
        container.querySelector('input[type=file]') as HTMLInputElement,
        new File(['x'], 'a.jpg', { type: 'image/jpeg' }),
    );
    await user.click(await screen.findByRole('checkbox'));
    await user.click(
        screen.getByRole('button', {
            name: w('en', 'partner_desk.report.send'),
        }),
    );

    expect(
        await screen.findByText('This page is too small.'),
    ).toBeInTheDocument();
    send.mockRestore();
});
