// One row of the consent history (FR-ACC-15, PA-96, plan-WP-08 decision 28): which text and version,
// in which language, the purposes one by one, given or withdrawn (in words, never colour alone), how,
// by whom, when in Dhaka time, and "Read the text" that opens the frozen text the server keeps.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ConsentHistoryRow } from '@/types/accounts-pages';
import { ConsentRow, ConsentTextDialog } from './consent-row';
import { looks, useLooks, wear } from '@/kit/test/accounts';

const given: ConsentHistoryRow = {
    id: 'c1',
    documentKey: 'signup_required',
    version: 3,
    locale: 'bn',
    purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
    purpose: null,
    action: 'given',
    method: 'in_app_tick',
    context: 'signup',
    givenBy: { kind: 'self', name: 'Rahima Begum' },
    // 14:05 UTC = 20:05 in Dhaka on the same day.
    recordedAt: '2026-12-04T14:05:00Z',
    textUrl: '/app/consent-texts/d1',
};

const aiOff: ConsentHistoryRow = {
    ...given,
    id: 'c2',
    purpose: 'ai_listening',
    action: 'withdrawn',
    context: 'settings',
    givenBy: { kind: 'guardian', name: 'Karim Uddin' },
};

useLooks();

afterEach(() => {
    vi.unstubAllGlobals();
});

function answer(body: unknown, ok = true) {
    const fetchMock = vi.fn<(url: string) => Promise<unknown>>(async () =>
        Response.json(body, { status: ok ? 200 : 404 }),
    );
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

describe.each(looks)('ConsentRow, %s, %s', (locale, theme) => {
    it('has no axe violation, given and withdrawn', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <ul>
                    <li>
                        <ConsentRow row={given} onRead={() => undefined} />
                    </li>
                    <li>
                        <ConsentRow row={aiOff} onRead={() => undefined} />
                    </li>
                </ul>
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('ConsentRow', () => {
    it('names the text, its version and language, and lists the purposes one by one', () => {
        renderKit(<ConsentRow row={given} onRead={() => undefined} />);

        expect(
            screen.getByRole('heading', {
                name: 'Terms and privacy (required)',
            }),
        ).toBeVisible();
        expect(screen.getByText('Version 3')).toBeVisible();
        expect(screen.getByText('বাংলা')).toBeVisible();

        const purposes = within(
            screen.getByRole('list', { name: 'What it covers' }),
        ).getAllByRole('listitem');

        expect(purposes.map((item) => item.textContent)).toEqual([
            'Terms of use',
            'Privacy',
            'Call recording',
            'AI listening',
        ]);
    });

    it('says given in words, how, by whom and when in Dhaka time', () => {
        renderKit(<ConsentRow row={given} onRead={() => undefined} />);

        expect(screen.getByText('Given')).toBeVisible();
        expect(screen.getByText('Ticked in the app')).toBeVisible();
        expect(screen.getByText('Rahima Begum')).toBeVisible();
        expect(screen.getByText(/04\/12\/2026/)).toBeVisible();
        expect(screen.getByText(/8:05/)).toBeVisible();
    });

    it('says withdrawn in words, names the one purpose and the guardian', () => {
        renderKit(<ConsentRow row={aiOff} onRead={() => undefined} />);

        expect(screen.getByText('Withdrawn')).toBeVisible();
        expect(screen.getByText('Only: AI listening')).toBeVisible();
        expect(screen.getByText('Karim Uddin (guardian)')).toBeVisible();
    });

    it('says not given in words when it had never been given', () => {
        renderKit(
            <ConsentRow
                row={{
                    ...given,
                    documentKey: 'signup_optional',
                    action: 'not_given',
                }}
                onRead={() => undefined}
            />,
        );

        expect(screen.getByText('Not given')).toBeVisible();
        expect(screen.queryByText('Withdrawn')).toBeNull();
        // Nobody gave it, so no way it was given and no giver stand there; the day of the answer does.
        expect(screen.queryByText('Ticked in the app')).toBeNull();
        expect(screen.queryByText('Given by')).toBeNull();
        expect(screen.queryByText('Rahima Begum')).toBeNull();
        expect(screen.getByText(/04\/12\/2026/)).toBeVisible();
    });

    it('shows the key itself for a text of a later module', () => {
        renderKit(
            <ConsentRow
                row={{ ...given, documentKey: 'a_later_module' }}
                onRead={() => undefined}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'a_later_module' }),
        ).toBeVisible();
    });

    it('"Read the text" hands the row to the page', async () => {
        const user = userEvent.setup();
        const onRead = vi.fn();
        renderKit(<ConsentRow row={given} onRead={onRead} />);

        await user.click(screen.getByRole('button', { name: 'Read the text' }));

        expect(onRead).toHaveBeenCalledWith(given);
    });

    it('has words for every purpose, method and context in both languages', () => {
        const purposes = [
            'terms',
            'privacy',
            'recording',
            'ai_listening',
            'improvement',
            'offers',
            'consult',
            'sharing',
        ];
        const methods = [
            'in_app_tick',
            'caregiver_on_behalf',
            'doctor_verbal',
            'patient_otp',
        ];
        const contexts = [
            'signup',
            'reconsent',
            'consult',
            'pharmacy_send',
            'referral',
            'bionic_link',
            'caregiver_link',
            'settings',
            'doctor_onboarding',
            'call_invite',
            'family',
            'dependant',
        ];

        for (const locale of ['en', 'bn'] as const) {
            const words = messagesFor(locale);

            for (const purpose of purposes) {
                expect(
                    words[`accounts.consent.purpose.${purpose}`],
                    purpose,
                ).toBeTruthy();
            }

            for (const method of methods) {
                expect(
                    words[`accounts.consent.method.${method}`],
                    method,
                ).toBeTruthy();
            }

            for (const context of contexts) {
                expect(
                    words[`accounts.consent.context.${context}`],
                    context,
                ).toBeTruthy();
            }
        }
    });
});

describe('the name of a consent', () => {
    it.each([
        ['consult_consent', 'Consent to a consult'],
        ['referral_share', 'Consent to go to another doctor'],
        ['pharmacy_send', 'Sending a prescription to a pharmacy'],
        ['invitee_call', 'Joining the call of somebody else'],
    ])('%s has words and is never shown as its key', (documentKey, name) => {
        renderKit(
            <ConsentRow row={{ ...given, documentKey }} onRead={vi.fn()} />,
        );

        expect(screen.getByRole('heading', { name })).toBeVisible();
        expect(screen.queryByText(documentKey)).toBeNull();
    });
});

describe('ConsentTextDialog', () => {
    it('is closed without a URL and asks for nothing', () => {
        const fetchMock = answer({ title: 'Terms', body: ['One.'] });
        renderKit(<ConsentTextDialog url={null} onClose={() => undefined} />);

        expect(screen.queryByRole('dialog')).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('gets the text from the URL of the row and shows title and paragraphs', async () => {
        const fetchMock = answer({
            title: 'Terms, privacy and recording',
            body: ['We keep your records safe.', 'You can withdraw.'],
        });
        renderKit(
            <ConsentTextDialog
                url="/app/consent-texts/d1"
                onClose={() => undefined}
            />,
        );

        const dialog = await screen.findByRole('dialog', {
            name: 'Terms, privacy and recording',
        });

        expect(
            within(dialog).getByText('We keep your records safe.'),
        ).toBeVisible();
        expect(within(dialog).getByText('You can withdraw.')).toBeVisible();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/app/consent-texts/d1');
    });

    it('says so when the text cannot be loaded, and can try again', async () => {
        const user = userEvent.setup();
        const fetchMock = answer(null, false);
        renderKit(
            <ConsentTextDialog
                url="/app/consent-texts/d1"
                onClose={() => undefined}
            />,
        );

        expect(
            await screen.findByText('The text could not be loaded.'),
        ).toBeVisible();

        await user.click(screen.getByRole('button', { name: 'Try again' }));

        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('closing tells the page', async () => {
        const user = userEvent.setup();
        const onClose = vi.fn();
        answer({ title: 'Terms', body: ['One.'] });
        renderKit(
            <ConsentTextDialog url="/app/consent-texts/d1" onClose={onClose} />,
        );

        await screen.findByRole('dialog', { name: 'Terms' });
        await user.click(screen.getByRole('button', { name: 'Close' }));

        expect(onClose).toHaveBeenCalled();
    });
});
