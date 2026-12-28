// A write can be answered with another page: the sign-in, the emergency page, the page of what was just made. That page opens at its
// top, and only the page of the button keeps its place (lib/next-page.ts). The runs of the admin pages and of the account pages say it
// for every page that uses them, and so does the second step.
import type { Page, VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useAccountRun, usePlainRun } from '@/kit/accounts/account-page';
import { WithdrawApplication } from '@/kit/doctors/withdraw-application';
import { useAdminRun } from '@/kit/layouts/admin-page';
import { stepUp } from '@/kit/test/accounts';
import { STEP_UP } from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { currentTestPage, setPageProps } from '@/kit/test/setup';
import type { RunAction } from './step-up-dialog';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

/** What the client asks about the answer: does the page that comes keep the place? */
function keepsPlace(component: string): unknown {
    const { preserveScroll } = post.mock.calls.at(-1)![2] as VisitOptions;

    return typeof preserveScroll === 'function'
        ? preserveScroll({ component, props: {} } as unknown as Page)
        : preserveScroll;
}

function expectNextPageAtItsTop() {
    expect(keepsPlace(currentTestPage().component)).toBe(true);
    expect(keepsPlace('patient/auth/sign-in')).toBe(false);
}

function Press({ run }: { run: RunAction }) {
    return (
        <button
            type="button"
            onClick={() => run({ method: 'post', url: '/thing' })}
        >
            Do it
        </button>
    );
}

function Admin() {
    const { run, dialog } = useAdminRun();

    return (
        <>
            <Press run={run} />
            {dialog}
        </>
    );
}

function Account() {
    const { run, dialog } = useAccountRun(stepUp);

    return (
        <>
            <Press run={run} />
            {dialog}
        </>
    );
}

function Plain() {
    return <Press run={usePlainRun()} />;
}

const doIt = () =>
    userEvent.click(screen.getByRole('button', { name: 'Do it' }));

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe('another page that answers a write opens at its top', () => {
    it.each([
        ['with a second step', STEP_UP],
        ['without one', null],
    ])('an admin page, %s', async (_name, step) => {
        setAdminPage('/admin/x', { stepUp: step });
        renderKit(<Admin />);
        await doIt();

        expectNextPageAtItsTop();
    });

    it('an account page', async () => {
        renderKit(<Account />);
        await doIt();

        expectNextPageAtItsTop();
    });

    it('an account page without a second step', async () => {
        renderKit(<Plain />);
        await doIt();

        expectNextPageAtItsTop();
    });

    it('the second step itself', async () => {
        renderKit(<Account />);
        await doIt();
        act(() =>
            post.mock.calls[0]![2]!.onSuccess?.({
                props: { errors: {}, problem: { code: 'step_up_required' } },
            } as never),
        );
        await userEvent.type(
            (await screen.findByRole('alertdialog')).querySelector('input')!,
            '482913',
        );

        expect(post.mock.calls.at(-1)![0]).toBe(stepUp.url);
        expectNextPageAtItsTop();
    });

    // The server signs the browser out: the answer is the start page.
    it('deleting an own application', async () => {
        renderKit(<WithdrawApplication url="/console/application/withdraw" />);
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'doctors.withdraw.button'),
            }),
        );
        await userEvent.type(
            screen.getByRole('alertdialog').querySelector('input')!,
            '482913',
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'doctors.withdraw.confirm'),
            }),
        );

        expectNextPageAtItsTop();
    });
});
