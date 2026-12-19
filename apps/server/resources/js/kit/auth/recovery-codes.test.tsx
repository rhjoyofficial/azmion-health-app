// Authenticator pieces (plan-WP-07 decisions 13, 14, R20): the QR is an <img> with the server's
// data URI (no injected markup), the secret shows as text, one code confirms; recovery codes show
// once with a copy button. Both languages, no axe violation.
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { TotpEnrolmentProps } from '@/types/auth-pages';
import { RecoveryCodes, TotpEnrolmentPanel } from './recovery-codes';

const totp: TotpEnrolmentProps = {
    qrDataUri: 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
    secretText: 'ABCD EFGH IJKL MNOP',
    issuer: 'Dorodi',
    accountLabel: '*******678',
};

const codes = [
    'ABCDE-FGHJK',
    'BCDEF-GHJKM',
    'CDEFG-HJKMN',
    'DEFGH-JKMNP',
    'EFGHJ-KMNPQ',
    'FGHJK-MNPQR',
    'GHJKM-NPQRS',
    'HJKMN-PQRST',
];

beforeEach(() => {
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('authenticator pieces, %s', (locale) => {
    it('enrolment panel and recovery codes have no axe violation', async () => {
        const { container } = renderKit(
            <main>
                <TotpEnrolmentPanel totp={totp} onConfirm={vi.fn()} />
                <RecoveryCodes codes={codes} />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('TotpEnrolmentPanel', () => {
    it('R20: the QR is an <img> with the data URI and an alt text, never injected markup', () => {
        const { container } = renderKit(
            <TotpEnrolmentPanel totp={totp} onConfirm={vi.fn()} />,
        );

        const image = screen.getByRole('img', {
            name: 'QR code to add *******678 on Dorodi to your authenticator app',
        });
        expect(image.tagName).toBe('IMG');
        expect(image).toHaveAttribute('src', totp.qrDataUri);
        expect(container.querySelector('svg:not([aria-hidden])')).toBeNull();
        expect(screen.getByText('ABCD EFGH IJKL MNOP')).toBeInTheDocument();
    });

    it('confirms with the 6-digit code, and refuses a short one', async () => {
        const user = userEvent.setup();
        const confirm = vi.fn();
        renderKit(<TotpEnrolmentPanel totp={totp} onConfirm={confirm} />);

        const field = screen.getByRole('textbox', {
            name: /Authenticator app code/,
        });
        await user.type(field, '123');
        await user.click(
            screen.getByRole('button', { name: 'Confirm the app' }),
        );
        expect(confirm).not.toHaveBeenCalled();
        expect(field).toHaveAttribute('aria-invalid', 'true');

        await user.type(field, '456');
        await user.click(
            screen.getByRole('button', { name: 'Confirm the app' }),
        );
        expect(confirm).toHaveBeenCalledWith('123456');
    });

    it('shows the server error on the code field', () => {
        renderKit(
            <TotpEnrolmentPanel
                totp={totp}
                onConfirm={vi.fn()}
                error="This authenticator code is wrong."
            />,
        );

        expect(
            screen.getByRole('textbox', { name: /Authenticator app code/ }),
        ).toHaveAccessibleDescription(/This authenticator code is wrong\./);
    });
});

describe('RecoveryCodes', () => {
    it('lists the 8 codes once and says they show only now', () => {
        renderKit(<RecoveryCodes codes={codes} />);

        expect(
            screen.getByRole('list', { name: 'Recovery codes' }).children,
        ).toHaveLength(8);
        expect(
            screen.getByText('We show these codes only now'),
        ).toBeInTheDocument();
    });

    it('copies every code, one per line', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });
        renderKit(<RecoveryCodes codes={codes} />);

        await act(async () => {
            screen.getByRole('button', { name: 'Copy the codes' }).click();
        });

        expect(writeText).toHaveBeenCalledWith(codes.join('\n'));
        expect(
            screen.getByRole('button', { name: 'Copied' }),
        ).toBeInTheDocument();
    });
});
