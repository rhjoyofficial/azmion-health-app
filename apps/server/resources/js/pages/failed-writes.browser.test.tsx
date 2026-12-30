// A write without an answer in a real browser: the words of the three kinds of signed-in page and of an
// open window, on a phone (360, Bangla with large text) and on a wide screen (1440), in both
// languages. Nothing reaches past the edge, the words are on the screen and stand there once, axe is
// clean. The router is a mock here: the test plays the two events of Inertia itself.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import type { ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { shiftsPage } from '@/kit/doctors/roster-samples';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { AdminPage } from '@/kit/layouts/admin-page';
import { inviteAdultProps, profileProps } from '@/kit/test/account-pages';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import ConsoleShifts from './console/shifts/index';
import FamilyInvite from './patient/account/invite-adult';
import Profile from './patient/account/profile';

// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);
// oxlint-disable-next-line typescript/unbound-method
const opened = vi.mocked(router.visit);
const visit = {
    id: 'v1',
    method: 'post',
    only: [],
    except: [],
    prefetch: false,
};

/** What Inertia fires for a write on a dead line. */
function lineBreaks() {
    const fire = (type: string, detail: unknown) =>
        on.mock.calls
            .filter(([name]) => name === type)
            .forEach(([, heard]) =>
                (heard as (event: Event) => void)(
                    new CustomEvent(type, { detail, cancelable: true }),
                ),
            );

    act(() => {
        fire('before', { visit });
        fire('start', { visit });
        fire('networkError', { error: new TypeError('Failed to fetch') });
        fire('finish', { visit });
    });
}

afterEach(() => on.mockClear());

const twoFrames = () =>
    new Promise((done) =>
        requestAnimationFrame(() => requestAnimationFrame(done)),
    );

const asking = (
    <AdminPage title="Doctors">
        <ConfirmDialog
            open
            onOpenChange={() => undefined}
            title="Stop this doctor?"
            description="The doctor can take no more consults."
            confirmLabel="Stop"
            tone="danger"
            onConfirm={() => undefined}
        />
    </AdminPage>
);

const pages: [string, ReactElement][] = [
    ['patient', <Profile key="1" {...profileProps} />],
    ['patient-form', <FamilyInvite key="2" {...inviteAdultProps} />],
    ['console', <ConsoleShifts key="3" {...shiftsPage} />],
    [
        'admin',
        <AdminPage
            key="4"
            title="Doctors"
            back={{ href: '/admin/doctors', label: 'Doctors' }}
        >
            <p>List</p>
        </AdminPage>,
    ],
    ['window', asking],
];

describe.each([360, 1440])('%i px wide', (width) => {
    it.each(
        pages.flatMap(([name, node]) =>
            (['bn', 'en'] as const).map(
                (locale) => [name, locale, node] as const,
            ),
        ),
    )('%s, %s', async (name, locale, node) => {
        await page.viewport(width, 800);
        await renderKitPage(node, {
            locale,
            largeText: width === 360 && locale === 'bn',
            props: {
                auth: { user: { id: 'u1', name: 'Rahima' }, permissions: [] },
            },
        });
        lineBreaks();

        const words = w(locale, 'feedback.failed.change');
        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent(words);
        expect(screen.getAllByText(words)).toHaveLength(1);
        const { top, bottom } = alert.getBoundingClientRect();
        expect(bottom).toBeGreaterThan(0);
        expect(top).toBeLessThan(800);
        // The words push the text of a full window together. It measures itself one frame later and can then be reached by the keyboard.
        await document.fonts.ready;
        await twoFrames();
        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(`failed-${name}-${width}-${locale}.png`, width, 'wp-18');
    });
});

it('the button that shows what is saved is 44 px high and opens this page anew', async () => {
    await page.viewport(360, 800);
    await renderKitPage(<Profile {...profileProps} />);
    lineBreaks();
    const look = await screen.findByRole('button', {
        name: w('en', 'feedback.failed.look'),
    });
    expect(look.getBoundingClientRect().height).toBeGreaterThanOrEqual(44);
    await userEvent.click(look);

    expect(opened).toHaveBeenCalledWith(
        window.location.pathname + window.location.search,
    );
});
