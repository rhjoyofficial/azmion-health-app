// A write without an answer, on every signed-in page. Three facts are kept apart: it was saved, it was
// not saved, and "we do not know yet": the line can break AFTER the server did the work. In the third
// case the page says so, once, in the open window or else at the top of the page, and leads to the
// place to look. One test for each way a page sends a write, one for each kind of page.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useLimitToast } from '@/hooks/use-limit-toast';
import {
    AccountPage,
    useAccountRun,
    useBusy,
    usePlainRun,
} from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { sendAction } from '@/kit/auth/step-up-dialog';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { shiftsPage } from '@/kit/doctors/roster-samples';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import {
    signedIn,
    stepUp,
    tabs,
    useBroughtIntoView,
} from '@/kit/test/accounts';
import {
    noAnswer,
    pageAnswer,
    rawAnswer,
    useFakeNetwork,
} from '@/kit/test/dead-line';
import { renderKit } from '@/kit/test/render';
import { formProps } from '@/kit/test/doctor-own-fixtures';
import AdminHome from '@/pages/admin/home';
import ApplicationForm from '@/pages/console/application/form';
import ConsoleShifts from '@/pages/console/shifts/index';
import Preferences from '@/pages/patient/account/preferences';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const UNKNOWN = 'We do not know yet whether this went through';
const LOOK = 'Show what is saved now';
const network = useFakeNetwork();
const said = vi.fn();
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const once = async () => {
    const alert = await screen.findByRole('alert');
    expect(screen.getAllByText(UNKNOWN)).toHaveLength(1);

    return alert;
};

beforeEach(() => {
    said.mockClear();
    signedIn({ stepUp }, '/start');
});

const action = { method: 'delete', url: '/write' } as const;
const heard = {
    onSuccess: () => said('saved'),
    onError: () => said('refused'),
    onFinish: () => said('over'),
};

/** What app.tsx mounts beside every page: the words of a used-up limit. */
function Limits() {
    useLimitToast();

    return null;
}

function Go({ run }: { run: RunAction }) {
    const { busy, send } = useBusy(run);

    return (
        <Button loading={busy} onClick={() => send(action, heard)}>
            Go
        </Button>
    );
}

function Plain() {
    return (
        <AccountPage title="Test" back={{ href: '/list', label: 'The list' }}>
            <Go run={usePlainRun()} />
        </AccountPage>
    );
}

/** A page that is only the form: what it makes stands on another page. */
function Making() {
    return (
        <AccountPage
            title="Test"
            back={{ href: '/list', label: 'The list' }}
            failedWrite="create"
        >
            <Go run={usePlainRun()} />
        </AccountPage>
    );
}

function WithSecondStep() {
    const { run, dialog } = useAccountRun(stepUp);

    return (
        <AccountPage title="Test" dialog={dialog}>
            <Go run={run} />
        </AccountPage>
    );
}

function Admin() {
    const { run, dialog } = useAdminRun();

    return (
        <AdminPage
            title="Test"
            back={{ href: '/list', label: 'The list' }}
            dialog={dialog}
        >
            <Go run={run} />
        </AdminPage>
    );
}

function Console({ send }: { send: () => void }) {
    return (
        <AuthWorkArea surface="console" title="Test" activeKey="home">
            <Button onClick={send}>Go</Button>
        </AuthWorkArea>
    );
}

const senders: [string, ReactElement][] = [
    ['usePlainRun', <Plain key="1" />],
    ['useAccountRun', <WithSecondStep key="2" />],
    ['useAdminRun', <Admin key="3" />],
    ['sendAction', <Console key="4" send={() => sendAction(action, heard)} />],
    [
        'the router itself',
        <Console key="5" send={() => router.delete('/write', heard)} />,
    ],
];

describe.each(senders)('a write through %s', (name, page) => {
    const isRaw = name === 'the router itself';
    const seen = useBroughtIntoView();

    it('without an answer: says once that nobody knows, and where to look', async () => {
        renderKit(page);
        let isStopped: boolean | undefined;
        const off = router.on('networkError', (event) => {
            isStopped = event.defaultPrevented;
        });
        await press('Go');
        const alert = await once();
        off();

        // Or else the browser reports an error that nobody caught.
        expect(isStopped).toBe(true);
        expect(alert).toHaveTextContent('The connection broke off.');
        expect(alert).toHaveTextContent('It may have worked all the same.');
        expect(alert).not.toHaveTextContent(/not saved/i);
        expect(seen.join()).toContain(UNKNOWN);
        expect(said.mock.calls.flat()).toEqual(['over']);

        network.reply = pageAnswer();
        await userEvent.click(
            within(alert).getByRole('button', { name: LOOK }),
        );
        await waitFor(() => expect(alert).not.toBeInTheDocument());
        expect(network.sent).toEqual(['delete /write', 'get /start']);
    });

    it.each([
        ['500, the error page', pageAnswer({}, 500)],
        ['503, the error page', pageAnswer({}, 503)],
        ['502 of the web server', rawAnswer(502)],
    ])('a fault of the server, %s: the page stays', async (_fault, reply) => {
        network.reply = reply;
        renderKit(page);
        await press('Go');
        const alert = await once();

        expect(alert).toHaveTextContent('Something went wrong on our side.');
        expect(screen.getByRole('button', { name: 'Go' })).toBeEnabled();
        expect(document.querySelector('dialog')).toBeNull();
        expect(said.mock.calls.flat()).toEqual(['over']);
    });

    it('that the server did not do, because the page was too old, is no success', async () => {
        network.reply = pageAnswer({ errors: { expired: '' } });
        renderKit(page);
        await press('Go');
        await waitFor(() => expect(said).toHaveBeenCalledWith('over'));

        // What a page does on a refusal (it closes the window, it empties the PIN) is wrong here: only a
        // page with a router call of its own hears it at all.
        expect(said.mock.calls.flat()).toEqual(
            isRaw ? ['refused', 'over'] : ['over'],
        );
        // The toast of the server says it (ErrorPages); the page adds nothing.
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('that was saved, or that the server refused, says none of this', async () => {
        network.reply = pageAnswer();
        renderKit(
            <>
                {page}
                <Limits />
            </>,
        );
        await press('Go');
        await waitFor(() => expect(said).toHaveBeenCalledWith('saved'));

        network.reply = rawAnswer(429, { title: 'Too many tries.' });
        await press('Go');
        await waitFor(() => expect(network.sent).toHaveLength(2));
        expect(screen.queryByText(UNKNOWN)).not.toBeInTheDocument();
    });
});

describe('the words', () => {
    it('go when the write is sent again, and come back', async () => {
        renderKit(<Plain />);
        await press('Go');
        await once();

        let fail = () => {};
        network.reply = () =>
            new Promise((_resolve, reject) => {
                fail = () => reject(new TypeError('Failed to fetch'));
            });
        await press('Go');
        await waitFor(() =>
            expect(screen.queryByRole('alert')).not.toBeInTheDocument(),
        );
        act(() => fail());
        await once();
    });

    it.each([
        ['patient', <Plain key="1" />],
        ['admin', <Admin key="2" />],
    ])('lead to the list of a form page: %s', async (_name, page) => {
        renderKit(page);
        await press('Go');

        expect(
            within(await once()).getByRole('link', { name: 'The list' }),
        ).toHaveAttribute('href', '/list');
    });

    it('lead to the list first when the page is only a form', async () => {
        renderKit(<Making />);
        await press('Go');
        const alert = await once();
        expect(within(alert).queryByRole('link')).toBeNull();

        network.reply = pageAnswer();
        await press(LOOK);
        await waitFor(() => expect(network.sent.at(-1)).toBe('get /list'));
    });

    it.each([
        ['a page', <Plain key="1" />],
        ['a form', <Making key="2" />],
    ])('say that the look takes what was typed: %s', async (_name, page) => {
        renderKit(page);
        await press('Go');

        expect(await once()).toHaveTextContent(
            'What you typed and did not save is not kept then.',
        );
    });

    it('stay when the look fails too', async () => {
        renderKit(<Plain />);
        await press('Go');
        await once();
        await press(LOOK);
        await waitFor(() => expect(network.sent).toHaveLength(2));

        expect(await once()).toHaveTextContent('The connection broke off.');
    });

    it('stay when only a part of the page is fetched', async () => {
        renderKit(<Plain />);
        await press('Go');
        await once();
        network.reply = pageAnswer();
        act(() => router.reload({ only: ['rows'] }));
        await waitFor(() => expect(network.sent).toHaveLength(2));
        await act(() => new Promise((done) => setTimeout(done, 20)));

        await once();
    });

    it('blame the write, not the list that was fetched beside it', async () => {
        network.reply = (path, method) =>
            method === 'delete'
                ? new Promise((_resolve, reject) =>
                      setTimeout(() => reject(new TypeError('x')), 30),
                  )
                : pageAnswer()(path, method);
        renderKit(<Plain />);
        await press('Go');
        act(() => router.reload({ only: ['rows'] }));

        await once();
    });

    it('are others for a page that did not open', async () => {
        renderKit(<Plain />);
        await userEvent.click(screen.getByRole('link', { name: 'The list' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The next page did not open',
        );
        expect(screen.queryByText(UNKNOWN)).not.toBeInTheDocument();
    });

    it('do not wait for the next person who signs in', async () => {
        const { unmount } = renderKit(<Plain />);
        await press('Go');
        await once();
        unmount();
        await act(async () => {});
        renderKit(<Plain />);

        expect(screen.queryByText(UNKNOWN)).not.toBeInTheDocument();
    });
});

/** A window over the page; `closes` = its page shuts it whatever the end was. */
function Asking({
    kind,
    closes,
}: {
    kind: 'dialog' | 'sheet';
    closes: boolean;
}) {
    const [open, setOpen] = useState(true);
    const run = usePlainRun();
    const { busy, send } = useBusy(run);
    const confirm = () =>
        send(action, { onFinish: () => (closes ? setOpen(false) : undefined) });

    return (
        <AccountPage title="Test">
            {kind === 'dialog' ? (
                <ConfirmDialog
                    open={open}
                    onOpenChange={setOpen}
                    title="Sure?"
                    confirmLabel="Go"
                    onConfirm={confirm}
                    busy={busy}
                />
            ) : (
                <Sheet open={open} onOpenChange={setOpen} title="Sure?">
                    <Button onClick={confirm}>Go</Button>
                </Sheet>
            )}
        </AccountPage>
    );
}

describe('an open window', () => {
    it.each(['dialog', 'sheet'] as const)(
        'says it itself, and the page only after it is shut: %s',
        async (kind) => {
            renderKit(<Asking kind={kind} closes={false} />);
            await press('Go');
            const alert = await once();

            expect(
                alert.closest('[role=dialog], [role=alertdialog]'),
            ).not.toBeNull();
            expect(alert).toHaveTextContent('Close this window and look');
            // The button would open the page under the window, and the typed reason would go.
            expect(
                within(alert).queryByRole('button', { name: LOOK }),
            ).toBeNull();

            await press('Cancel');
            await waitFor(() => expect(alert).not.toBeInTheDocument());
            expect(
                within(await once()).getByRole('button', { name: LOOK }),
            ).toBeVisible();
        },
    );

    it('that its page shuts at once leaves the words on the page', async () => {
        renderKit(<Asking kind="dialog" closes />);
        await press('Go');
        await waitFor(() =>
            expect(screen.queryByText('Sure?')).not.toBeInTheDocument(),
        );

        await once();
    });
});

describe('a page that is left before the answer came', () => {
    it('is named on the next page, with the way back, until that one is left', async () => {
        network.reply = (path, method) =>
            method === 'delete'
                ? new Promise(() => {})
                : pageAnswer()(path, method);
        renderKit(<Plain />);
        await press('Go');
        await userEvent.click(screen.getByRole('link', { name: 'The list' }));
        await waitFor(() =>
            expect(network.sent).toEqual(['delete /write', 'get /list']),
        );
        await waitFor(() => expect(window.location.pathname).toBe('/list'));
        await act(() => new Promise((done) => setTimeout(done, 20)));

        const alert = await once();
        expect(alert).toHaveTextContent('You went on before the answer came.');
        await press('Go back and look');
        await waitFor(() => expect(network.sent).toContain('get /start'));
        await waitFor(() => expect(alert).not.toBeInTheDocument());
    });

    it.each([
        [
            'a stale save, which opens the page anew',
            () =>
                Promise.resolve({
                    status: 409,
                    data: '',
                    headers: { 'x-inertia-redirect': '/start' },
                }),
            () => router.delete('/write'),
        ],
        [
            'a save that goes on to another page',
            pageAnswer(),
            () =>
                router.delete('/write', {
                    onSuccess: () => router.visit('/list'),
                }),
        ],
    ])('is not mistaken for %s', async (_name, reply, send) => {
        network.reply = (path, method) =>
            method === 'delete'
                ? reply(path, method)
                : pageAnswer()(path, method);
        renderKit(<Console send={send} />);
        await press('Go');
        await waitFor(() => expect(network.sent).toHaveLength(2));
        await act(() => new Promise((done) => setTimeout(done, 20)));

        expect(screen.queryByText(UNKNOWN)).not.toBeInTheDocument();
    });

    // Inertia lets one write run at a time: the second cuts the first off, whatever it is about.
    it.each([
        ['another write took its place', '/other', true],
        ['the very same write was sent again', '/write', false],
    ])('is told or not: %s', async (_name, second, isTold) => {
        const urls = ['/write', second];
        network.reply = () => new Promise(() => {});
        renderKit(<Console send={() => router.delete(urls.shift()!, heard)} />);
        await press('Go');
        network.reply = pageAnswer();
        await press('Go');
        await waitFor(() => expect(said).toHaveBeenCalledWith('saved'));

        expect(screen.queryAllByText(UNKNOWN)).toHaveLength(isTold ? 1 : 0);
    });
});

describe('the application of a doctor, sent with a key', () => {
    async function openLastStep() {
        network.reply = pageAnswer();
        renderKit(<ApplicationForm {...formProps} missingDocuments={[]} />);

        for (const step of [1, 2, 3, 4]) {
            await userEvent.click(
                await screen.findByRole('button', {
                    name: step === 4 ? 'Continue' : 'Save and continue',
                }),
            );
        }
    }

    it('may simply be sent once more', async () => {
        await openLastStep();

        network.reply = noAnswer;
        await userEvent.click(
            await screen.findByRole('checkbox', { name: /I agree/ }),
        );
        await press('Send application');
        const alert = await once();

        expect(alert).toHaveTextContent('nothing is sent twice');
        expect(within(alert).queryByRole('button')).toBeNull();
    });

    // The first try had arrived, and its kept answer comes again. When the form still opens after that, it is
    // neither a success nor nothing.
    it('says that it is not sent when the kept answer leads back to the form', async () => {
        await openLastStep();
        await userEvent.click(
            await screen.findByRole('checkbox', { name: /I agree/ }),
        );
        network.reply = noAnswer;
        await press('Send application');
        await once();

        const kept = rawAnswer(303);
        network.reply = async (path, method) =>
            method === 'post'
                ? {
                      ...(await kept(path, method)),
                      headers: { 'idempotent-replayed': 'true' },
                  }
                : pageAnswer()(path, method);
        await press('Send application');

        expect(
            await screen.findByText(
                'This did not go through. Look the page over, then press the button once more.',
            ),
        ).toBeVisible();
        expect(screen.queryByText(UNKNOWN)).not.toBeInTheDocument();
        expect(network.sent.at(-1)).toMatch(/^get /);
        expect(
            screen.getByRole('button', { name: 'Send application' }),
        ).toBeEnabled();
    });
});

describe('each kind of page', () => {
    it.each([
        [
            'patient: save the preferences',
            <Preferences
                key="1"
                tabs={tabs}
                actions={{ save: '/app/account/preferences' }}
            />,
            () => press('Save'),
        ],
        [
            'console: the duty switch',
            <ConsoleShifts key="2" {...shiftsPage} />,
            () =>
                userEvent.click(
                    screen.getByRole('radio', { name: 'Short break' }),
                ),
        ],
        [
            'admin: work as another role',
            <AdminHome
                key="3"
                roles={[
                    { code: 'support', name: 'Support' },
                    { code: 'finance', name: 'Finance' },
                ]}
                activeRole="support"
                actions={{ setActiveRole: '/admin/active-role' }}
                lateEmergencies={null}
            />,
            async () => {
                await userEvent.click(
                    screen.getByRole('radio', { name: 'Finance' }),
                );
                await press('Switch role');
            },
        ],
    ])('%s', async (_name, page, send) => {
        network.reply = noAnswer;
        renderKit(page);
        await send();

        await once();
        expect(screen.queryByText(/are saved/)).not.toBeInTheDocument();
    });
});
