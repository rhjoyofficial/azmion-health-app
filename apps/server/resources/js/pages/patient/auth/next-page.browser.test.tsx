// Where the page after a step of the sign-up opens (WALK-W12A-2, finding B). Whoever wished for a doctor comes from the long form
// straight to the danger question, and that page opened with its question and "Call 999" above the screen. The real client of
// Inertia, only the server is played; the page after it is a tall stand-in.
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
import type {
    SignInPageProps,
    SignUpDetailsPageProps,
} from '@/types/auth-pages';
import type { Locale } from '@/types/ui-kit';
import PatientSignIn from './sign-in';
import SignUpDetails from './sign-up-details';

vi.unmock('@inertiajs/react');

const DETAILS = '/app/sign-up/details';
const SIGN_IN = '/app/sign-in';
const DANGER = '/app/people/p1/book';
const startUrl = window.location.href;
const details: SignUpDetailsPageProps = {
    phoneMasked: '*******678',
    ownAccountAge: 18,
    districts: [{ id: 'd1', name: 'Barguna' }],
    upazilas: [{ id: 'u1', districtId: 'd1', name: 'Amtali' }],
    sexes: ['female', 'male', 'other'],
    languages: ['bn', 'en'],
    pinLength: 6,
    takesInvites: true,
    problem: null,
    actions: { submit: DETAILS, back: '/app/sign-up/back' },
};
const signIn: SignInPageProps = {
    surface: 'patient_web',
    step: 'phone',
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 45,
    codeValidMinutes: 5,
    problem: null,
    devMessagesUrl: null,
    accounts: null,
    notice: null,
    actions: {
        sendCode: `${SIGN_IN}/code`,
        verifyCode: `${SIGN_IN}/verify`,
        changeNumber: `${SIGN_IN}/change-number`,
        chooseAccount: null,
        forgotPin: '/app/pin/forgot',
    },
};
const pages: Record<string, unknown> = {
    'patient/auth/sign-up-details': SignUpDetails,
    'patient/auth/sign-in': PatientSignIn,
    'patient/auth/second-step': () => (
        <main style={{ height: 3000 }}>
            <h1>The PIN</h1>
            {/* oxlint-disable-next-line jsx-a11y/no-autofocus -- a step that puts the focus itself */}
            <input autoFocus aria-label="PIN" />
        </main>
    ),
    'patient/booking/start': () => (
        <main style={{ height: 3000 }}>
            <h1>The danger question</h1>
        </main>
    ),
};
const focused = () => document.activeElement;

/** As on a phone: the page stands where the button is. */
async function pressBelow(name: string) {
    const button = browser.getByRole('button', { name, exact: true }).element();

    button.scrollIntoView({ block: 'end' });
    await drawn();
    expect(window.scrollY).toBeGreaterThan(100);
    await userEvent.click(button);
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('opens the page after a step at its top with the focus on its heading', async () => {
    let locale: Locale = 'bn';
    let refuses = false;
    const at = (component: string, url: string, props: object = {}) => ({
        page: serverPage(component, url, props, { locale }),
    });
    playServer(({ method, path }) => {
        if (path === signIn.actions.sendCode) {
            return at('patient/auth/sign-in', SIGN_IN, {
                ...signIn,
                step: 'code',
                phoneMasked: '*******678',
            });
        }
        if (path === signIn.actions.verifyCode) {
            return at('patient/auth/second-step', '/app/sign-in/second-step');
        }
        if (path === SIGN_IN) {
            return at('patient/auth/sign-in', SIGN_IN, signIn);
        }
        if (method === 'POST' && !refuses) {
            return at('patient/booking/start', DANGER);
        }

        return at('patient/auth/sign-up-details', DETAILS, {
            ...details,
            errors: refuses ? { name: 'This name cannot be used.' } : {},
        });
    });
    await browser.viewport(360, 740);
    await startApp(
        pages,
        serverPage('patient/auth/sign-in', SIGN_IN, signIn, { locale }),
    );

    for (locale of ['bn', 'en'] as const) {
        for (const width of [360, 1280]) {
            const where = `${width} px, ${locale}`;
            await browser.viewport(width, width === 360 ? 740 : 600);

            // The long form.
            refuses = false;
            await openPage(DETAILS);
            await filled();
            await pressBelow(w(locale, 'auth.create_account'));
            await expect
                .poll(() => window.location.pathname, { message: where })
                .toBe(DANGER);
            await drawn();
            expect(window.scrollY, where).toBe(0);
            expect(focused()?.tagName, where).toBe('H1');

            // Refused: the same page. The list of what is wrong has the focus, not the heading.
            refuses = true;
            await openPage(DETAILS);
            await filled();
            await pressBelow(w(locale, 'auth.create_account'));
            await expect
                .poll(() => focused()?.textContent, { message: where })
                .toContain('This name cannot be used.');
            expect(focused()?.tagName, where).not.toBe('H1');
        }
    }

    // The next step of the same page begins as a page does, and a step that puts the focus in its own field keeps it.
    await browser.viewport(360, 740);
    await openPage(SIGN_IN);
    await userEvent.fill(browser.getByRole('textbox').first(), '01712345678');
    document.body.style.paddingTop = '900px';
    await pressBelow(w('en', 'auth.send_code'));
    await expect
        .poll(() =>
            document.querySelector('input[autocomplete="one-time-code"]'),
        )
        .not.toBeNull();
    await drawn();
    expect(window.scrollY).toBe(0);
    document.body.style.paddingTop = '';
    expect(focused()?.tagName).toBe('H1');
    await userEvent.fill(browser.getByRole('textbox').first(), '123456');
    await expect
        .poll(() => document.querySelector('h1')?.textContent)
        .toBe('The PIN');
    await drawn();
    expect(focused()?.tagName).toBe('INPUT');
    expect(window.scrollY).toBe(0);
});

async function filled() {
    const field = (id: string) => document.getElementById(id)!;

    await userEvent.fill(field('name'), 'Morium Khatun');
    await userEvent.fill(field('birth_date'), '15/01/1990');
    await userEvent.click(field('sex').querySelector('[role="radio"]')!);
    await userEvent.selectOptions(field('district_id'), 'd1');
    await userEvent.selectOptions(field('upazila_id'), 'u1');
    for (const box of document.querySelectorAll('input[type="password"]')) {
        await userEvent.fill(box, '246810');
    }
}
