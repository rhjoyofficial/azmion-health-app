// The private part of the warnings (plan-WP-17 decision 17): asked for, with a reason where one is needed, and shown only then.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { PrivateWarnings } from './private-warnings';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const url = '/admin/prescriptions/r1/private-warnings';

beforeEach(() => {
    vi.clearAllMocks();
    requestJson.mockResolvedValue({
        ok: true,
        status: 200,
        data: {
            warnings: [
                {
                    version: 2,
                    medicine: 'PRIVATE TABLET',
                    text: 'paracetamol is in PRIVATE TABLET too.',
                    reason: 'She stops it today',
                },
            ],
        },
    });
});

it('sends the reason of the medical lead and shows what the doctor read and answered', async () => {
    const { container } = renderKit(<PrivateWarnings url={url} needsReason />, {
        locale: 'en',
    });
    expect(screen.queryByText(/PRIVATE TABLET/)).toBeNull();
    await userEvent.type(screen.getByRole('textbox'), 'The patient became ill');
    await userEvent.click(
        screen.getByRole('button', { name: w('en', 'rx_office.private.show') }),
    );

    expect(requestJson).toHaveBeenCalledWith(url, {
        body: { reason: 'The patient became ill' },
    });
    expect(
        await screen.findByText('paracetamol is in PRIVATE TABLET too.'),
    ).toBeVisible();
    expect(screen.getByText(/She stops it today/)).toBeVisible();
    await expectNoAxeViolations(container);
});

it('asks the signing doctor for no reason, and says why nothing came', async () => {
    requestJson.mockResolvedValue({
        ok: false,
        status: 404,
        errors: {},
        code: null,
        message: null,
    });
    renderKit(<PrivateWarnings url={url} needsReason={false} />, {
        locale: 'en',
    });
    expect(screen.queryByRole('textbox')).toBeNull();
    await userEvent.click(
        screen.getByRole('button', { name: w('en', 'rx_office.private.show') }),
    );

    expect(await screen.findByRole('alert')).toHaveTextContent(
        w('en', 'rx_office.not_there'),
    );
});
