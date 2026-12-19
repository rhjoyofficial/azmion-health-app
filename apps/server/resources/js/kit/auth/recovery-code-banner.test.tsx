// plan-WP-07 decision 14 (verifier round 1, LOW 4): after a recovery-code sign-in the first
// signed-in page shows the kit Banner "Set up your authenticator again" with a link to the
// security page of its surface, from the shared prop notices.recoveryCodeUsed (the codes left).
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { AuthWorkArea } from './session-timeout-dialog';

function shared(recoveryCodeUsed: number | null, url = '/admin') {
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Sadia Islam' },
                permissions: [],
            },
            sidebar: 'expanded',
            sampleMode: false,
            sessionTimeout: null,
            notices: { recoveryCodeUsed },
        },
        url,
    );
}

beforeEach(() => {
    vi.clearAllMocks();
});

describe('the recovery code banner', () => {
    it.each([
        ['admin', '/admin/settings/security'],
        ['console', '/console/settings/security'],
    ] as const)(
        '%s: shows the banner with the codes left and a link to the security page',
        async (surface, href) => {
            shared(7, `/${surface}`);
            const { container } = renderKit(
                <AuthWorkArea surface={surface} title="Home" activeKey="home">
                    <p>Body</p>
                </AuthWorkArea>,
            );

            expect(
                screen.getByText('Set up your authenticator again'),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    'You signed in with a recovery code. 7 codes are left.',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', { name: 'Open security settings' }),
            ).toHaveAttribute('href', href);
            await expectNoAxeViolations(container);
        },
    );

    it('says one code when one is left', () => {
        shared(1);
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
        );

        expect(
            screen.getByText(
                'You signed in with a recovery code. 1 code is left.',
            ),
        ).toBeInTheDocument();
    });

    it('speaks Bangla on a Bangla page', () => {
        shared(7);
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
            { locale: 'bn' },
        );

        expect(
            screen.getByText('আপনার অথেনটিকেটর আবার সেট করুন'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'নিরাপত্তা সেটিংস খুলুন' }),
        ).toHaveAttribute('href', '/admin/settings/security');
    });

    it('shows nothing when the server shares no notice', () => {
        shared(null);
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
        );

        expect(
            screen.queryByText('Set up your authenticator again'),
        ).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Open security settings' }),
        ).toBeNull();
    });
});
