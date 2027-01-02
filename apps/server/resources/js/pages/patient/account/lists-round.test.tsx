// The lists of the Account pages against what the server really sends (review of group E1: H3, M5,
// M6, B1): a partial reload brings the rows and not the filters, a cursor list has more rows than
// the first page, a request may wait for the person, and a download changes the row it stands on.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, useBroughtIntoView } from '@/kit/test/accounts';
import {
    accessLogProps,
    cursorPage,
    dataRequest,
    dataRightsProps,
    noRows,
    opening,
} from '@/kit/test/account-pages';
import { renderKit } from '@/kit/test/render';
import AccessLog from './access-log';
import DataRights from './data-rights';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('access log: the person shown is the person of the rows', () => {
    it('keeps the person picked when only the rows come back', async () => {
        const user = userEvent.setup();
        signedIn({}, '/app/account/access-log');

        const view = renderKit(
            <AccessLog
                {...accessLogProps}
                entries={{ ...noRows, data: [opening({})] }}
            />,
        );

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Whose record' }),
            'p2',
        );

        // `only: ['entries']`: new rows and a new address, the OLD `filters`.
        signedIn({}, '/app/account/access-log?filter[person]=p2');
        view.rerender(<AccessLog {...accessLogProps} entries={noRows} />);

        expect(
            screen.getByRole('combobox', { name: 'Whose record' }),
        ).toHaveValue('p2');

        // "Everyone" is a real choice again.
        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Whose record' }),
            '',
        );
        expect(get).toHaveBeenCalledTimes(2);
        expect(get.mock.calls[1]?.[1]).toEqual({});
    });
});

describe('data rights: the older requests', () => {
    it('can be loaded when the server sends a cursor list', async () => {
        const user = userEvent.setup();
        signedIn({}, '/app/account/data-rights');
        renderKit(
            <DataRights
                {...dataRightsProps}
                requests={cursorPage([dataRequest({})], 'older')}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Load more' }));

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]?.[0]).toBe('/app/account/data-rights');
        expect(get.mock.calls[0]?.[1]).toEqual({ cursor: 'older' });
        expect(get.mock.calls[0]?.[2]).toMatchObject({ only: ['requests'] });
    });
});

describe('data rights: a request that waits for the person', () => {
    const show = (outcome: string | null) =>
        renderKit(
            <DataRights
                {...dataRightsProps}
                requests={{
                    ...noRows,
                    data: [
                        dataRequest({
                            type: 'correction',
                            status: 'waiting_patient',
                            outcome,
                        }),
                    ],
                }}
            />,
        );
    const requests = () => screen.getByRole('region', { name: 'My requests' });

    it('says what we need and how we ask, not "Our answer"', () => {
        show('Which of the two dates is right?');

        const list = within(requests());

        expect(list.getByText('What we need from you')).toBeVisible();
        expect(
            list.getByText('Which of the two dates is right?'),
        ).toBeVisible();
        expect(list.getByText('Our support team contacts you.')).toBeVisible();
        expect(list.queryByText('Our answer')).toBeNull();
    });

    it('without words (another manager asked) says whom support contacts', () => {
        show(null);

        const list = within(requests());

        expect(
            list.getByText(
                'Our support team contacts the person who made this request.',
            ),
        ).toBeVisible();
        expect(list.queryByText('What we need from you')).toBeNull();
        expect(list.queryByText('Our support team contacts you.')).toBeNull();
    });
});

describe('data rights: after a download', () => {
    const ready = {
        ...noRows,
        data: [
            dataRequest({
                status: 'done',
                export: {
                    status: 'ready',
                    expiresAt: '2026-12-12T04:00:00Z',
                    downloadsLeft: 3,
                },
                downloadUrl: '/app/data-requests/r1/download',
            }),
        ],
    };

    async function download(end: 'file' | 'page') {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} requests={ready} />);

        await user.click(
            screen.getByRole('button', { name: /Download the file/ }),
        );

        const visit = get.mock.calls[0]?.[2] as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };

        act(() => {
            if (end === 'page') {
                visit.onSuccess({ props: { errors: {}, problem: null } });
            }

            visit.onFinish();
        });
    }

    it('reads the requests again once, when the window is back in front', async () => {
        await download('file');
        expect(reload).not.toHaveBeenCalled();

        fireEvent.focus(window);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(reload.mock.calls[0]?.[0]).toMatchObject({
            only: ['requests'],
        });

        fireEvent.focus(window);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('does not when no file came', async () => {
        await download('page');
        fireEvent.focus(window);

        expect(reload).not.toHaveBeenCalled();
    });
});

describe('data rights: cancelling a request', () => {
    const open = {
        ...noRows,
        data: [
            dataRequest({
                type: 'deletion',
                person: { personId: 'p2', name: 'Nusrat Jahan' },
                cancelUrl: '/app/data-requests/r1/cancel',
            }),
        ],
    };

    it('names the request and its person', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} requests={open} />);

        await user.click(
            screen.getByRole('button', { name: /Cancel request/ }),
        );

        expect(
            screen.getByRole('alertdialog', { name: 'Cancel this request?' }),
        ).toHaveTextContent(
            'Deletion of the account and data, for Nusrat Jahan',
        );
    });

    it('takes "Request received" away', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} requests={open} />);

        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );

        const sent = post.mock.calls[0]?.[2] as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };

        act(() => {
            sent.onSuccess({ props: { errors: {}, problem: null } });
            sent.onFinish();
        });
        // The green line, beside the badge of the open request.
        expect(screen.getByText('We have received your request')).toBeVisible();
        expect(screen.getByText('Received, not decided yet')).toBeVisible();

        await user.click(
            screen.getByRole('button', { name: /Cancel request/ }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Cancel request',
            }),
        );

        expect(screen.queryByText('We have received your request')).toBeNull();
        expect(screen.getByText('Received, not decided yet')).toBeVisible();
    });
});

describe('data rights: "Request received"', () => {
    const seen = useBroughtIntoView();

    it('comes into view: the button that asked stands far below it on a phone', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} />);

        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Prepare my data',
            }),
        );

        const sent = post.mock.calls[0]?.[2] as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };

        seen.length = 0;
        act(() => {
            sent.onSuccess({ props: { errors: {}, problem: null } });
            sent.onFinish();
        });

        expect(seen).toHaveLength(1);
        expect(seen[0]).toContain('We have received your request');
    });
});
