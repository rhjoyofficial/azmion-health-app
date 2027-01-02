// Which request the words of "we do not know yet" belong to, and when they go (review of wp/18a-failed): several
// requests can be on their way at once, one can take the place of another, and an answer that tells
// nothing new must not take away what is still not known.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useLimitToast } from '@/hooks/use-limit-toast';
import { AccountPage, usePlainRun } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { caregiverLinkProps, inviteAdultProps } from '@/kit/test/account-pages';
import { signedIn, stepUp } from '@/kit/test/accounts';
import {
    noAnswer,
    pageAnswer,
    rawAnswer,
    useFakeNetwork,
} from '@/kit/test/dead-line';
import { renderKit } from '@/kit/test/render';
import { vaultPageStates } from '@/kit/test/vault-pages';
import AddDependant from '@/pages/patient/account/add-dependant';
import CaregiverLink from '@/pages/patient/account/caregiver-link';
import InviteAdult from '@/pages/patient/account/invite-adult';
import VaultShareNew from '@/pages/patient/vault/share-new';
import type { AddDependantPageProps } from '@/types/accounts-pages';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const UNKNOWN = 'We do not know yet whether this went through';
const shareNew = vaultPageStates['patient/vault/share-new'].full.props;
const dependant: AddDependantPageProps = {
    seenBy: [],
    group: null,
    ownAccountAge: 18,
    areas: { districts: [], upazilas: [] },
    languages: ['bn', 'en'],
    documents: [],
    declaration: {
        key: 'dependant_permission',
        version: 1,
        locale: 'en',
        required: true,
        title: 'Permission to manage care',
        body: ['The adult agrees.'],
        isDraft: false,
    },
    actions: { submit: '/app/family/dependants', back: '/app/family' },
};
const network = useFakeNetwork();
const said = vi.fn();
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const rest = (ms = 30) =>
    act(() => new Promise((done) => setTimeout(done, ms)));
const never = () => new Promise<never>(() => {});
const late =
    (reply: typeof noAnswer, ms = 40): typeof noAnswer =>
    (path, method) =>
        new Promise((resolve, reject) =>
            setTimeout(() => reply(path, method).then(resolve, reject), ms),
        );
const words = () => screen.queryByText(UNKNOWN);

beforeEach(() => {
    said.mockClear();
    signedIn({ stepUp }, '/start');
});

function Page() {
    const run = usePlainRun();
    const [open, setOpen] = useState(false);
    const send = (url: string) =>
        run(
            { method: 'delete', url },
            {
                onSuccess: () => said('saved'),
                onError: () => said('refused'),
                onFinish: () => said('over'),
            },
        );
    // What app.tsx mounts beside every page.
    useLimitToast();

    return (
        <AccountPage title="Test">
            <Button onClick={() => send('/write')}>Go</Button>
            <Button onClick={() => send('/other')}>Other</Button>
            <Button onClick={() => setOpen(true)}>Ask</Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Delete the paper?"
                confirmLabel="Delete"
                onConfirm={() => send('/paper')}
            />
        </AccountPage>
    );
}

const show = async (isFailed = true) => {
    renderKit(<Page />);

    if (isFailed) {
        await press('Go');
        await screen.findByText(UNKNOWN);
        said.mockClear();
    }
};

describe('two requests at once', () => {
    it('a list that breaks beside a write says nothing about the write, which is saved', async () => {
        network.reply = (path, method) =>
            method === 'delete'
                ? late(pageAnswer())(path, method)
                : noAnswer(path, method);
        await show(false);
        await press('Go');
        act(() => router.reload({ only: ['rows'] }));
        await waitFor(() => expect(said).toHaveBeenCalledWith('saved'));
        await rest();

        expect(words()).not.toBeInTheDocument();
    });

    it('another write that takes the place of the first leaves its words, also when it is saved', async () => {
        network.reply = (path, method) =>
            path === '/write' ? never() : pageAnswer()(path, method);
        await show(false);
        await press('Go');
        await press('Other');
        await waitFor(() => expect(said).toHaveBeenCalledWith('saved'));
        await rest();

        expect(screen.getByRole('alert')).toHaveTextContent(
            'You went on before the answer came.',
        );
        expect(words()).toBeInTheDocument();
    });
});

describe('the words stay', () => {
    it('when the person goes back before the answer comes', async () => {
        network.reply = pageAnswer();
        await show(false);
        act(() => router.visit('/second'));
        await waitFor(() => expect(window.location.pathname).toBe('/second'));
        await rest();
        network.reply = never;
        await press('Go');
        act(() => window.history.back());
        await waitFor(() => expect(window.location.pathname).toBe('/start'));

        expect(await screen.findByText(UNKNOWN)).toBeInTheDocument();
        await press('Go back and look');
        await waitFor(() => expect(network.sent.at(-1)).toBe('get /second'));
    });

    it.each([
        ['a used-up limit', rawAnswer(429, { title: 'Too many tries.' })],
        [
            'a page that was open too long',
            pageAnswer({ errors: { expired: '' } }),
        ],
    ])('when the next try is turned away: %s', async (_name, reply) => {
        await show();
        network.reply = reply;
        await press('Go');
        await waitFor(() => expect(said).toHaveBeenCalledWith('over'));
        await rest();

        expect(words()).toBeInTheDocument();
    });

    it('when the first try is still at work on the server', async () => {
        network.reply = rawAnswer(409, {
            code: 'idempotency_request_in_progress',
        });
        await show(false);
        await press('Go');

        // Not the words of a broken line: the server did answer.
        expect(await screen.findByRole('alert')).toHaveTextContent(
            `${UNKNOWN}Something went wrong on our side.`,
        );
    });
});

describe('the words go', () => {
    it('when the look brings the page with a refusal on it', async () => {
        await show();
        network.reply = pageAnswer({ errors: { form: 'Refused.' } });
        await press('Show what is saved now');

        await waitFor(() => expect(words()).not.toBeInTheDocument());
    });

    // A list filter (kit/data/use-list.ts) is no page the person went on to: the look after it is the look.
    it('at the first look, also when a list filter had cut off the write', async () => {
        network.reply = (path, method) =>
            path === '/write' ? never() : pageAnswer()(path, method);
        await show(false);
        await press('Go');
        act(() => router.get('/start', { q: 'a' }, { only: ['rows'] }));
        expect(await screen.findByText(UNKNOWN)).toBeInTheDocument();
        await rest();
        expect(words()).toBeInTheDocument();

        await press('Go back and look');
        await rest();
        expect(words()).not.toBeInTheDocument();
    });

    it('when the next try is refused in words of its own', async () => {
        await show();
        network.reply = pageAnswer({ errors: { form: 'Refused.' } });
        await press('Go');
        await waitFor(() => expect(said).toHaveBeenCalledWith('refused'));
        await rest();

        expect(words()).not.toBeInTheDocument();
    });
});

describe('a window', () => {
    it('that is opened later is about something else, and stays silent', async () => {
        await show();
        await press('Ask');
        const dialog = await screen.findByRole('alertdialog');

        expect(within(dialog).queryByText(UNKNOWN)).not.toBeInTheDocument();
        // Its own write is told in it.
        await userEvent.click(
            within(dialog).getByRole('button', { name: 'Delete' }),
        );
        expect(await within(dialog).findByText(UNKNOWN)).toBeInTheDocument();
        expect(screen.getAllByText(UNKNOWN)).toHaveLength(1);
    });
});

// What these pages make stands on another page: their own form could not show it.
describe('the look of a page that is only a form', () => {
    it.each([
        [
            'share a paper',
            <VaultShareNew key="1" {...shareNew} />,
            shareNew.backUrl,
        ],
        [
            'invite an adult',
            <InviteAdult key="2" {...inviteAdultProps} />,
            inviteAdultProps.actions.back,
        ],
        [
            'add a dependant',
            <AddDependant key="3" {...dependant} />,
            dependant.actions.back,
        ],
        [
            'invite a caregiver',
            <CaregiverLink key="4" {...caregiverLinkProps} />,
            caregiverLinkProps.actions.back,
        ],
    ])('leads to the list: %s', async (_name, page, list) => {
        renderKit(page);
        act(() => router.post('/write'));
        await screen.findByText(UNKNOWN);
        network.reply = pageAnswer();
        await press('Show what is saved now');

        await waitFor(() => expect(network.sent.at(-1)).toBe(`get ${list}`));
    });
});

describe('a part of the page', () => {
    it('that did not come is no page that did not open, and the words go once it is there', async () => {
        await show(false);
        act(() => router.reload({ only: ['rows'] }));
        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent(
            'A part of this page could not be loaded',
        );
        expect(alert).toHaveTextContent('Please try again.');
        expect(alert).not.toHaveTextContent('did not open');

        network.reply = pageAnswer();
        act(() => router.reload({ only: ['rows'] }));
        await waitFor(() => expect(alert).not.toBeInTheDocument());
    });
});
