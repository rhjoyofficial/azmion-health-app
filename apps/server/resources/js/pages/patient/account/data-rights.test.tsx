// PA-97 My data rights (WB-27, plan-WP-08 decisions 29, 30, 46 and 49): ask for a copy of the data,
// a correction or the deletion of the account, for the own person and each dependant managed (a
// removed dependant: a copy only); see every request with its status in words, download a ready
// copy, and cancel an open request. Export, deletion and download need the second step.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    looks,
    signedIn,
    stepUp,
    tabs,
    useLooks,
    wear,
} from '@/kit/accounts/test-support';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    DataRequestRow,
    DataRightsPageProps,
} from '@/types/accounts-pages';
import DataRights from './data-rights';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onFinish?: () => void;
};

function pageWith(problem: { code: string } | null): Page {
    return { props: { errors: {}, problem } } as unknown as Page;
}

const rahima = { personId: 'p1', name: 'Rahima Begum' };
const nusrat = { personId: 'p3', name: 'Nusrat Jahan' };
const sumaiya = { personId: 'p9', name: 'Sumaiya Akter' };

function request(over: Partial<DataRequestRow>): DataRequestRow {
    return {
        requestId: 'r1',
        person: rahima,
        type: 'export',
        status: 'done',
        origin: 'request',
        createdAt: '2026-12-10T04:00:00Z',
        dueAt: '2027-01-09T04:00:00Z',
        closedAt: null,
        outcome: null,
        export: null,
        cancelUrl: null,
        downloadUrl: null,
        ...over,
    };
}

const ready = request({
    closedAt: '2026-12-11T04:00:00Z',
    export: {
        status: 'ready',
        expiresAt: '2026-12-12T04:00:00Z',
        downloadsLeft: 2,
    },
    downloadUrl: '/app/data-requests/r1/download',
});

const deletion = request({
    requestId: 'r2',
    type: 'deletion',
    status: 'in_progress',
    origin: 'consent_withdrawal',
    cancelUrl: '/app/data-requests/r2/cancel',
});

const refused = request({
    requestId: 'r3',
    type: 'correction',
    status: 'refused',
    closedAt: '2026-12-15T04:00:00Z',
    outcome: 'The birth date already matches your papers.',
});

const queued = request({
    requestId: 'r4',
    person: nusrat,
    status: 'received',
    export: { status: 'queued', expiresAt: null, downloadsLeft: 3 },
    cancelUrl: '/app/data-requests/r4/cancel',
});

const props: DataRightsPageProps = {
    tabs,
    people: [
        {
            ...rahima,
            removed: false,
            requestUrl: '/app/people/p1/data-requests',
        },
        {
            ...nusrat,
            removed: false,
            requestUrl: '/app/people/p3/data-requests',
        },
        {
            ...sumaiya,
            removed: true,
            requestUrl: '/app/people/p9/data-requests',
        },
    ],
    requests: {
        data: [ready, deletion, refused, queued],
        meta: { page: 1, limit: 20, total: 4, last_page: 1 },
        links: {},
    },
    exportLinkHours: 24,
    exportMaxDownloads: 3,
    stepUp,
    problem: null,
};

const alone: DataRightsPageProps = {
    ...props,
    people: [props.people[0]],
    requests: {
        data: [],
        meta: { page: 1, limit: 20, total: 0, last_page: 1 },
        links: {},
    },
};

/** The list row of a request, found by words only it has. */
function rowOf(text: string | RegExp): HTMLElement {
    const row = screen.getByText(text).closest('li');

    if (!row) {
        throw new Error(`No request row holds "${String(text)}".`);
    }

    return row;
}

const card = (name: string) => screen.getByRole('region', { name });

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/account/data-rights');
});

describe.each(looks)('my data rights, %s, %s', (locale, theme) => {
    it('has no axe violation with requests', async () => {
        wear(theme);

        const { container } = renderKit(<DataRights {...props} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'My data rights' : 'আমার ডেটা অধিকার',
        );
        await expectNoAxeViolations(container);
    });

    it('has no axe violation without requests', async () => {
        wear(theme);

        const { container } = renderKit(<DataRights {...alone} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation in the deletion dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        renderKit(<DataRights {...alone} />, { locale });

        await user.click(
            screen.getByRole('button', {
                name:
                    locale === 'en'
                        ? 'Ask to delete my account and data'
                        : 'আমার অ্যাকাউন্ট ও ডেটা মুছে ফেলার অনুরোধ করুন',
            }),
        );

        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('my data rights: asking', () => {
    it('marks the data rights tab', () => {
        renderKit(<DataRights {...props} />);

        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('My data rights');
    });

    it('asks for a copy only after a confirm that says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.click(
            within(card('Download my data')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Prepare a copy of the data of Rahima Begum?',
        });

        expect(dialog).toHaveTextContent(
            'We put the profile, family, consents and requests in one file.',
        );
        expect(dialog).toHaveTextContent(
            'When it is ready you download it on this page. The link works for 24 hours and 3 downloads.',
        );
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Prepare my data' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p1/data-requests');
        expect(post.mock.calls[0]?.[1]).toEqual({
            type: 'export',
            details: null,
        });
    });

    it('asks for the second step when the server wants it, then sends the same again', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.click(
            within(card('Download my data')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );

        const first = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            first.onSuccess?.(pageWith({ code: 'step_up_required' }));
            first.onFinish?.();
        });

        const stepUpDialog = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });

        await user.type(
            stepUpDialog.querySelector('input') as HTMLInputElement,
            '482913',
        );
        expect(post.mock.calls[1]?.[0]).toBe('/app/step-up');

        const second = post.mock.calls[1]?.[2] as Callbacks;

        act(() => {
            second.onSuccess?.(pageWith(null));
            second.onFinish?.();
        });

        expect(post.mock.calls[2]?.[0]).toBe('/app/people/p1/data-requests');
        expect(post.mock.calls[2]?.[1]).toEqual({
            type: 'export',
            details: null,
        });
    });

    it('says "Request received" when the request went in', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...alone} />);

        expect(screen.queryByRole('status')).toBeNull();

        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );

        const callbacks = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            callbacks.onSuccess?.(pageWith(null));
            callbacks.onFinish?.();
        });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByRole('status')).toHaveTextContent(
            'Request received',
        );
    });

    it('shows the ask as busy and sends it once', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...alone} />);

        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );

        // Kept from before the press: a busy button is named "Loading Prepare my data".
        const confirm = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Prepare my data' },
        );

        await user.click(confirm);
        expect(confirm).toHaveAttribute('aria-busy', 'true');
        await user.click(confirm);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('does not send a correction without words, then sends what was written', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        const correction = card('Ask for a correction');

        await user.click(
            within(correction).getByRole('button', {
                name: 'Ask for a correction',
            }),
        );
        expect(post).not.toHaveBeenCalled();
        expect(
            within(correction).getByText('This field is needed to continue.'),
        ).toBeVisible();

        await user.type(
            within(correction).getByRole('textbox', {
                name: /What is wrong, and what is right\?/,
            }),
            'My blood group is B+, not O+.',
        );
        await user.click(
            within(correction).getByRole('button', {
                name: 'Ask for a correction',
            }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p1/data-requests');
        expect(post.mock.calls[0]?.[1]).toEqual({
            type: 'correction',
            details: 'My blood group is B+, not O+.',
        });
    });

    it('lets at most 1,000 characters into the correction', () => {
        renderKit(<DataRights {...props} />);

        expect(
            screen.getByRole('textbox', {
                name: /What is wrong, and what is right\?/,
            }),
        ).toHaveAttribute('maxlength', '1000');
    });

    it('shows the refusal of the correction words from the server', () => {
        signedIn(
            { errors: { details: 'Write at most 1,000 characters.' } },
            '/app/account/data-rights',
        );
        renderKit(<DataRights {...props} />);

        const field = screen.getByRole('textbox', {
            name: /What is wrong, and what is right\?/,
        });

        expect(field).toHaveAttribute('aria-invalid', 'true');
        expect(field).toHaveAccessibleDescription(
            /Write at most 1,000 characters\./,
        );
    });

    it('asks for the deletion only after a confirm that says what is deleted and what is kept', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.click(
            screen.getByRole('button', {
                name: 'Ask to delete my account and data',
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Ask to delete the account and data of Rahima Begum?',
        });

        expect(dialog).toHaveTextContent(
            'We delete or anonymise your profile and health data; payment and consent records the law needs are kept under an anonymous id, never with your name or phone.',
        );
        expect(dialog).toHaveTextContent(
            'You can cancel the request on this page until we have done it. After that it cannot be undone.',
        );
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Ask to delete' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p1/data-requests');
        expect(post.mock.calls[0]?.[1]).toEqual({
            type: 'deletion',
            details: null,
        });
    });

    it('asks for the person chosen', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'For whom' }),
            'p3',
        );
        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Prepare a copy of the data of Nusrat Jahan?',
        });

        await user.click(
            within(dialog).getByRole('button', { name: 'Prepare my data' }),
        );

        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p3/data-requests');
    });

    it('offers only a copy for a removed dependant', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'For whom' }),
            'p9',
        );

        expect(
            screen.getByText(
                'Sumaiya Akter was removed from the family. You can ask only for a copy of the data.',
            ),
        ).toBeVisible();
        expect(
            screen.getByRole('button', { name: 'Prepare my data' }),
        ).toBeVisible();
        expect(
            screen.queryByRole('region', { name: 'Ask for a correction' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', {
                name: 'Ask to delete my account and data',
            }),
        ).toBeNull();
    });

    it('shows no person choice when the viewer may ask only for themselves', () => {
        renderKit(<DataRights {...alone} />);

        expect(screen.queryByRole('combobox', { name: 'For whom' })).toBeNull();
    });

    it('shows a refusal of the whole request and the cool-off', () => {
        signedIn(
            { errors: { form: 'A request of this kind is already open.' } },
            '/app/account/data-rights',
        );
        renderKit(
            <DataRights
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain('A request of this kind is already open.');
        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });
});

describe('my data rights: the requests', () => {
    it('says so when there is no request yet', () => {
        renderKit(<DataRights {...alone} />);

        expect(screen.getByText('No request yet')).toBeVisible();
    });

    it('shows every request with its kind, person, status in words and dates', () => {
        renderKit(<DataRights {...props} />);

        const row = rowOf('For Nusrat Jahan');

        expect(within(row).getByText('Copy of the data')).toBeVisible();
        expect(within(row).getByText('Request received')).toBeVisible();
        expect(within(row).getByText(/10\/12\/2026/)).toBeVisible();
        expect(within(row).getByText(/09\/01\/2027/)).toBeVisible();
        expect(
            within(row).getByText('We are preparing the file.'),
        ).toBeVisible();

        const closed = rowOf('The birth date already matches your papers.');

        expect(within(closed).getByText('Correction')).toBeVisible();
        expect(within(closed).getByText('Refused')).toBeVisible();
        expect(within(closed).getByText(/15\/12\/2026/)).toBeVisible();
    });

    it('says a copy is ready, for how long and how often, and how many downloads are left', () => {
        renderKit(<DataRights {...props} />);

        const row = rowOf(
            'Your data is ready. The link works for 24 hours and 3 downloads.',
        );

        expect(within(row).getByText('Done')).toBeVisible();
        expect(within(row).getByText('Downloads left: 2')).toBeVisible();
        expect(within(row).getByText(/12\/12\/2026/)).toBeVisible();
        expect(
            within(row).getByRole('button', { name: /Download the file/ }),
        ).toBeVisible();
    });

    it('downloads through the URL of the request', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.click(
            screen.getByRole('button', { name: /Download the file/ }),
        );

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]?.[0]).toBe('/app/data-requests/r1/download');
    });

    it('asks for the second step before a download when the server wants it, then downloads', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.click(
            screen.getByRole('button', { name: /Download the file/ }),
        );

        const first = get.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            first.onSuccess?.(pageWith({ code: 'step_up_required' }));
            first.onFinish?.();
        });

        const stepUpDialog = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });

        await user.type(
            stepUpDialog.querySelector('input') as HTMLInputElement,
            '482913',
        );
        expect(post.mock.calls[0]?.[0]).toBe('/app/step-up');

        const second = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            second.onSuccess?.(pageWith(null));
            second.onFinish?.();
        });

        expect(get).toHaveBeenCalledTimes(2);
        expect(get.mock.calls[1]?.[0]).toBe('/app/data-requests/r1/download');
    });

    it('offers no download for a copy that is not ready', () => {
        renderKit(
            <DataRights
                {...props}
                requests={{ ...props.requests, data: [queued] }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: /Download the file/ }),
        ).toBeNull();
    });

    it('says in words when a copy failed or its link ended', () => {
        renderKit(
            <DataRights
                {...props}
                requests={{
                    ...props.requests,
                    data: [
                        request({
                            export: {
                                status: 'failed',
                                expiresAt: null,
                                downloadsLeft: 3,
                            },
                        }),
                        request({
                            requestId: 'r6',
                            export: {
                                status: 'expired',
                                expiresAt: '2026-12-12T04:00:00Z',
                                downloadsLeft: 0,
                            },
                        }),
                    ],
                }}
            />,
        );

        expect(
            screen.getByText(
                'The file could not be made. Our team has been told.',
            ),
        ).toBeVisible();
        expect(
            screen.getByText(
                'The link has ended. Ask again to get a new file.',
            ),
        ).toBeVisible();
    });

    it('says that work on a deletion has started and that it can still be cancelled', () => {
        renderKit(<DataRights {...props} />);

        const row = rowOf('Deletion of the account and data');

        expect(within(row).getByText('In progress')).toBeVisible();
        expect(
            within(row).getByText(
                'We have started work on your deletion request. You can still cancel it.',
            ),
        ).toBeVisible();
        expect(
            within(row).getByText(
                'Opened because the required consent was withdrawn.',
            ),
        ).toBeVisible();
    });

    it('cancels a request only after a confirm that says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...props} />);

        await user.click(
            within(rowOf('Deletion of the account and data')).getByRole(
                'button',
                { name: /Cancel request/ },
            ),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Cancel this request?',
        });

        expect(dialog).toHaveTextContent(
            'We stop working on it and nothing is deleted.',
        );
        expect(dialog).toHaveTextContent('You can ask again at any time.');
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Cancel request' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/data-requests/r2/cancel');
    });

    it('a closed request has no cancel button', () => {
        renderKit(<DataRights {...props} />);

        expect(
            within(
                rowOf('The birth date already matches your papers.'),
            ).queryByRole('button', { name: /Cancel request/ }),
        ).toBeNull();
    });

    it('shows page links only when there is more than one page, and asks the server for the page', async () => {
        const user = userEvent.setup();
        const view = renderKit(<DataRights {...props} />);

        expect(screen.queryByRole('button', { name: 'Next page' })).toBeNull();

        view.rerender(
            <DataRights
                {...props}
                requests={{
                    ...props.requests,
                    meta: { page: 1, limit: 20, total: 45, last_page: 3 },
                }}
            />,
        );
        await user.click(screen.getByRole('button', { name: 'Next page' }));

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]?.[0]).toBe('/app/account/data-rights');
        expect(get.mock.calls[0]?.[1]).toEqual({ page: 2 });
        expect(get.mock.calls[0]?.[2]).toMatchObject({ only: ['requests'] });
    });
});

// The correct form of two cases above (they stay as they were committed):
// - "marks the data rights tab" expected the page title on the tab; the tab word is the lead's
//   `accounts.tabs.data_rights` ("My data"), so the open tab is told by its link.
// - 'says "Request received" when the request went in' asked that no status region exists before
//   the request; the patient frame always has an empty live region (kit/feedback/banner), so the
//   words are looked for, and the region that reads them out is the one around them.
describe('my data rights: corrected cases', () => {
    it('marks the data rights tab by its link', () => {
        renderKit(<DataRights {...props} />);

        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveAttribute('href', '/app/tab/data_rights');
    });

    it('says "Request received", read out, only after the request went in', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...alone} />);

        expect(screen.queryByText('Request received')).toBeNull();

        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );

        const callbacks = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            callbacks.onSuccess?.(pageWith(null));
            callbacks.onFinish?.();
        });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByText('Request received').closest('[role="status"]'),
        ).not.toBeNull();
    });
});
