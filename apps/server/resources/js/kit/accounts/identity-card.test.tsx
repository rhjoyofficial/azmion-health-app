// NID and address of a person (plan-WP-08 decision 7): the NID is shown masked to its last 4 digits
// until "Show", which asks the server once (GET JSON `{ nid }`) and keeps the number only on the
// screen. Saving needs a fresh step-up and is refused in the cool-off; the NID box never starts
// filled, and an empty box leaves the saved NID as it is.
import { router } from '@inertiajs/react';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { usePlainRun } from './account-page';
import { IdentityCard } from './identity-card';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

function Card({
    nidMasked = '*********4321' as string | null,
    address = 'House 12, Amtali' as string | null,
    showUrl = '/app/people/p1/identity' as string | null,
    saveUrl = '/app/people/p1/identity' as string | null,
    personName = null as string | null,
}) {
    const run = usePlainRun();

    return (
        <main>
            <IdentityCard
                nidMasked={nidMasked}
                address={address}
                showUrl={showUrl}
                saveUrl={saveUrl}
                personName={personName}
                run={run}
            />
        </main>
    );
}

function answer(body: unknown, ok = true, status = ok ? 200 : 403) {
    const fetchMock = vi.fn<(url: string) => Promise<unknown>>(async () => ({
        ok,
        status,
        json: async () => body,
    }));
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(looks)('IdentityCard, %s, %s', (locale, theme) => {
    it('has no axe violation, closed and with the form open', async () => {
        wear(theme);

        const user = userEvent.setup();
        const { container } = renderKit(<Card />, { locale });

        await expectNoAxeViolations(container);
        await user.click(container.querySelector('[data-edit]') as Element);
        expect(container.querySelector('form')).not.toBeNull();
        await expectNoAxeViolations(container);
    });
});

describe('IdentityCard', () => {
    it('shows the NID masked and the address', () => {
        renderKit(<Card />);

        expect(screen.getByText('*********4321')).toBeVisible();
        expect(screen.getByText('House 12, Amtali')).toBeVisible();
    });

    it('says "Not added" for what is not saved, and offers no "Show" without a NID', () => {
        renderKit(<Card nidMasked={null} address={null} showUrl={null} />);

        expect(screen.getAllByText('Not added')).toHaveLength(2);
        expect(screen.queryByRole('button', { name: 'Show NID' })).toBeNull();
    });

    it('"Show" asks the server once and shows the whole number, "Hide" masks it again', async () => {
        const user = userEvent.setup();
        const fetchMock = answer({ nid: '1234567894321' });
        renderKit(<Card />);

        await user.click(screen.getByRole('button', { name: 'Show NID' }));

        expect(await screen.findByText('1234567894321')).toBeVisible();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/app/people/p1/identity');
        expect(screen.queryByText('*********4321')).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Hide NID' }));

        expect(screen.getByText('*********4321')).toBeVisible();
        expect(screen.queryByText('1234567894321')).toBeNull();
    });

    it('keeps the whole number out of the title, the URL and every store', async () => {
        const user = userEvent.setup();
        answer({ nid: '1234567894321' });
        renderKit(<Card />);

        await user.click(screen.getByRole('button', { name: 'Show NID' }));
        await screen.findByText('1234567894321');

        expect(document.title).not.toContain('1234567894321');
        expect(window.location.href).not.toContain('1234567894321');
        expect(
            JSON.stringify(Object.entries(window.localStorage)),
        ).not.toContain('1234567894321');
        expect(
            JSON.stringify(Object.entries(window.sessionStorage)),
        ).not.toContain('1234567894321');
    });

    it('says so when the number cannot be shown', async () => {
        const user = userEvent.setup();
        answer({ message: 'No.' }, false);
        renderKit(<Card />);

        await user.click(screen.getByRole('button', { name: 'Show NID' }));

        expect(
            await screen.findByText(
                'The NID could not be shown. Try again in a moment.',
            ),
        ).toBeVisible();
        expect(screen.getByText('*********4321')).toBeVisible();
    });

    it('the form starts with an empty NID box and the saved address', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );

        expect(screen.getByLabelText(/NID number/)).toHaveValue('');
        expect(screen.getByLabelText(/Address/)).toHaveValue(
            'House 12, Amtali',
        );
        expect(
            screen.getByText('Leave this empty to keep the saved NID.'),
        ).toBeVisible();
    });

    it('saves a typed NID alone: the address nobody changed is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );
        await user.type(screen.getByLabelText(/NID number/), '1234567890');
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p1/identity');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'put' });
        expect((visit.mock.calls[0]?.[1] as { data: object }).data).toEqual({
            nid: '1234567890',
        });
    });

    it('saves both when both were typed, and an emptied address as none', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );
        await user.type(screen.getByLabelText(/NID number/), '1234567890');
        await user.clear(screen.getByLabelText(/Address/));
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect((visit.mock.calls[0]?.[1] as { data: object }).data).toEqual({
            nid: '1234567890',
            address: null,
        });
    });

    it('sends nothing when nothing was typed, and closes', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );
        await user.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit).not.toHaveBeenCalled();
        expect(screen.queryByLabelText(/NID number/)).toBeNull();
    });

    it('hides the whole number when another NID was saved meanwhile', async () => {
        const user = userEvent.setup();
        answer({ nid: '1234567894321' });

        const view = renderKit(<Card />);

        await user.click(screen.getByRole('button', { name: 'Show NID' }));
        expect(await screen.findByText('1234567894321')).toBeVisible();

        view.rerender(<Card nidMasked="*********7788" />);

        expect(screen.queryByText('1234567894321')).toBeNull();
        expect(screen.getByText('*********7788')).toBeVisible();
        expect(screen.getByRole('button', { name: 'Show NID' })).toBeVisible();
    });

    it('names the person in the confirm that removes the NID, when it is not the viewer', async () => {
        const user = userEvent.setup();
        renderKit(<Card personName="Nusrat Jahan" />);

        await user.click(screen.getByRole('button', { name: 'Remove NID' }));

        expect(
            screen.getByRole('alertdialog', {
                name: 'Remove the saved NID of Nusrat Jahan?',
            }),
        ).toBeVisible();
    });

    it('sends no NID when the box stays empty', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );
        await user.clear(screen.getByLabelText(/Address/));
        await user.type(screen.getByLabelText(/Address/), 'House 9');
        await user.click(screen.getByRole('button', { name: 'Save' }));

        const sent = visit.mock.calls[0]?.[1] as { data: object };

        expect(sent.data).toEqual({ address: 'House 9' });
    });

    it('shows the server refusal under the NID box', async () => {
        signedIn({
            errors: {
                nid: 'This NID cannot be saved here. Contact support if it is yours.',
            },
        });

        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(
            screen.getByRole('button', { name: 'Change NID or address' }),
        );

        await waitFor(() =>
            expect(
                screen.getByText(
                    'This NID cannot be saved here. Contact support if it is yours.',
                ),
            ).toBeVisible(),
        );
    });

    it('is read-only without a save URL', () => {
        renderKit(<Card saveUrl={null} />);

        expect(
            screen.queryByRole('button', { name: 'Change NID or address' }),
        ).toBeNull();
    });
});
