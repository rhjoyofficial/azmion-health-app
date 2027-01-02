// PA-57, one paper (plan-WP-18 decisions 12, 14 and 18 to 21): the pictures with their short-lived
// links, what the own side can do, and that a caregiver and a family adult are told nothing of it.
import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import type { VaultItemPageProps } from '@/types/vault-pages';
import VaultItem from './item';
import { leaveAddedWord } from './parts/shared-word';

/* oxlint-disable typescript/unbound-method */
const reload = vi.mocked(router.reload);
const visit = vi.mocked(router.visit);
const post = vi.mocked(router.post);
/* oxlint-enable typescript/unbound-method */
const states = vaultPageStates['patient/vault/item'];
const full = states.full.props;
const vault = '/app/people/p1/vault';

type Callbacks = {
    only?: string[];
    onStart?: () => void;
    onFinish?: () => void;
    onSuccess?: (page: { props: unknown }) => void;
    onError?: (errors: Record<string, string>) => void;
    onHttpException: (response: { status: number }) => false;
    onNetworkError: () => false;
};

/** The same paper with new signatures, as the server answers a partial reload. */
function fresh(props: VaultItemPageProps): VaultItemPageProps {
    const renew = (url: string) => `${url}-new`;

    return {
        ...props,
        pages: props.pages.map((page) => ({ ...page, url: renew(page.url) })),
        ...(props.own?.original?.url
            ? {
                  own: {
                      ...props.own,
                      original: { url: renew(props.own.original.url) },
                  },
              }
            : {}),
    };
}

const picture = () => screen.getByRole<HTMLImageElement>('img');
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const later = (minutes: number) =>
    vi.setSystemTime(Date.now() + minutes * 60 * 1000);

/** The options of the last request for fresh links, and of the last write. */
const asked = () => reload.mock.lastCall![0] as unknown as Callbacks;
const sent = () => visit.mock.lastCall![1] as unknown as Callbacks;

let clicked: string[] = [];

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T06:00Z') });
    signedIn({}, `${vault}/items/i1`);
    clicked = [];
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
        this: HTMLAnchorElement,
    ) {
        clicked.push(this.getAttribute('href') ?? '');
    });
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe.each(looks)('a paper, %s, %s', (locale, theme) => {
    it.each([
        'full',
        'empty',
        'familyAdult',
        'hidden',
        'originalNotKept',
        'originalWaits',
        'originalRefused',
        'looksTheSame',
        'madeByDoctor',
    ] as const)('has no axe violation: %s', async (name) => {
        wear(theme);

        const { container } = renderKit(<VaultItem {...states[name].props} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });
});

describe('a paper that was just added', () => {
    const word = () =>
        screen.queryByRole('group', { name: 'The paper was added.' });

    it('says so once, at the top and with the focus on it', () => {
        leaveAddedWord();
        const { unmount } = renderKit(<VaultItem {...full} />);

        expect(word()).toHaveFocus();
        expect(
            word()!.compareDocumentPosition(picture()) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        unmount();

        renderKit(<VaultItem {...full} />);
        expect(word()).toBeNull();
    });

    it('says so also when the page stands before the answer is told', () => {
        renderKit(<VaultItem {...full} />);
        expect(word()).toBeNull();
        act(() => leaveAddedWord());

        expect(word()).toHaveFocus();
    });
});

describe('the pictures of a paper', () => {
    it('shows one page at a time and says which', async () => {
        renderKit(<VaultItem {...full} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Blood test' }),
        ).toBeInTheDocument();
        expect(picture()).toHaveAttribute('src', full.pages[0].url);
        expect(picture()).toHaveAccessibleName('Page 1 of Blood test');
        expect(screen.getByText('Page 1 of 3')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Previous page' }),
        ).toBeDisabled();

        fireEvent.load(picture());
        await press('Next page');
        expect(picture()).toHaveAttribute('src', full.pages[1].url);
        await press('Next page');
        expect(screen.getByText('Page 3 of 3')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Next page' }),
        ).toBeDisabled();
        expect(reload).not.toHaveBeenCalled();
    });

    it('asks for no picture that nobody opened', () => {
        const { container } = renderKit(<VaultItem {...full} />);

        expect(container.querySelectorAll('main img')).toHaveLength(1);
    });

    it('makes the picture bigger and smaller', async () => {
        renderKit(<VaultItem {...full} />);

        expect(
            screen.getByRole('group', { name: '100% of the width' }),
        ).toBeInTheDocument();
        await press('Bigger');
        expect(
            screen.getByRole('group', { name: '150% of the width' }),
        ).toBeInTheDocument();
        await press('Smaller');
        expect(screen.getByRole('button', { name: 'Smaller' })).toBeDisabled();
    });

    it('never asks for links by itself: a page left open must not keep a phone signed in', () => {
        renderKit(<VaultItem {...full} />);
        later(60);
        document.dispatchEvent(new Event('visibilitychange'));

        expect(reload).not.toHaveBeenCalled();
    });

    it('asks for fresh links before it opens a page with old ones, and keeps the open page', async () => {
        const { rerender, container } = renderKit(<VaultItem {...full} />);
        fireEvent.load(picture());
        later(4);
        await press('Next page');

        const options = asked();

        expect(options.only).toEqual(['pages']);
        // The old address of page 2 is not even tried.
        expect(screen.queryByRole('img')).not.toBeInTheDocument();

        const next = fresh(full);
        rerender(<VaultItem {...next} />);
        act(() => {
            options.onSuccess?.({ props: next });
            options.onFinish?.();
        });

        expect(picture()).toHaveAttribute('src', next.pages[1].url);
        // Page 1 was loaded: it is not loaded a second time.
        expect(container.querySelector('main img')).toHaveAttribute(
            'src',
            full.pages[0].url,
        );

        // The new links count from their arrival.
        later(2);
        fireEvent.load(picture());
        await press('Next page');
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('asks once by itself when a picture does not open, then says so and offers a retry', async () => {
        const { rerender } = renderKit(<VaultItem {...full} />);
        fireEvent.error(picture());
        expect(reload).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();

        const next = fresh(full);
        rerender(<VaultItem {...next} />);
        act(() => {
            const { onSuccess, onFinish } = asked();
            onSuccess?.({ props: next });
            onFinish?.();
        });
        fireEvent.error(picture());

        expect(reload).toHaveBeenCalledTimes(1);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'This page did not open',
        );
        await press('Try again');
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it.each([403, 404])(
        'takes the pictures away when the reader may not see the paper any more (%i)',
        async (status) => {
            renderKit(<VaultItem {...states.familyAdult.props} />);
            fireEvent.load(picture());
            later(5);
            await press('Next page');
            act(() => {
                asked().onHttpException({ status });
            });

            expect(screen.getByRole('alert')).toHaveTextContent(
                'This paper is no longer open to you',
            );
            expect(screen.queryByRole('img')).not.toBeInTheDocument();
        },
    );

    it('takes the buttons away with the pictures, and leads to the records', async () => {
        renderKit(<VaultItem {...full} />);
        fireEvent.load(picture());
        later(5);
        await press('Next page');
        expect(
            screen.getByRole('button', { name: 'Delete this upload' }),
        ).toBeInTheDocument();
        act(() => {
            asked().onHttpException({ status: 404 });
        });

        for (const name of [
            'Change name, kind or date',
            'Hide',
            'Delete this upload',
            'Download the original PDF',
        ]) {
            expect(screen.queryByRole('button', { name })).toBeNull();
        }

        expect(
            screen.queryByRole('link', { name: 'Share with a doctor' }),
        ).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Open the health records' }),
        ).toHaveAttribute('href', full.backUrl);
    });

    it('downloads the open page, with a fresh link when the old one is about to end', async () => {
        renderKit(<VaultItem {...full} />);
        fireEvent.load(picture());
        await press('Download this page');
        expect(clicked).toEqual([full.pages[0].url]);

        later(4);
        await press('Download this page');
        expect(clicked).toHaveLength(1);

        const next = fresh(full);
        act(() =>
            asked().onSuccess?.({
                props: next,
            }),
        );
        expect(clicked).toEqual([full.pages[0].url, next.pages[0].url]);
    });

    it('says when a download could not start, and leaves the picture open', async () => {
        renderKit(<VaultItem {...full} />);
        fireEvent.load(picture());
        later(4);
        await press('Download this page');
        act(() => {
            asked().onNetworkError();
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            'The download could not start',
        );
        expect(picture()).toBeInTheDocument();
    });

    it('opens page 2 after a dead line, with the links that a download brought', async () => {
        const { rerender } = renderKit(<VaultItem {...full} />);
        fireEvent.load(picture());
        later(4);
        await press('Next page');
        const lost = asked();
        act(() => {
            lost.onNetworkError();
            lost.onFinish?.();
        });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'This page did not open',
        );

        // Back on page 1 nothing is wrong: no download was asked for.
        await press('Previous page');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();

        await press('Download this page');
        const answered = asked();
        const next = fresh(full);
        rerender(<VaultItem {...next} />);
        act(() => {
            answered.onSuccess?.({ props: next });
            answered.onFinish?.();
        });
        await press('Next page');

        expect(reload).toHaveBeenCalledTimes(2);
        expect(picture()).toHaveAttribute('src', next.pages[1].url);
    });

    it('says when there is no picture', () => {
        renderKit(<VaultItem {...states.empty.props} />);

        expect(
            screen.getByText('This paper has no picture'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
    });
});

describe('what each reader is told', () => {
    it.each([
        ['caregiver', true],
        ['familyAdult', false],
    ] as const)(
        'a %s sees the paper and nothing of the own side',
        (name, download) => {
            renderKit(<VaultItem {...states[name].props} />);

            expect(picture()).toBeInTheDocument();
            expect(
                screen.queryAllByRole('button', { name: 'Download this page' }),
            ).toHaveLength(download ? 1 : 0);

            for (const words of [
                /original/i,
                /virus/i,
                /added by/i,
                /share/i,
                /hide/i,
                /hidden/i,
                /delete/i,
                /change/i,
                /same as/i,
            ]) {
                expect(screen.queryByText(words)).not.toBeInTheDocument();
            }
        },
    );

    it('offers the original PDF to the own side, and says nothing of viruses: it was checked', async () => {
        renderKit(<VaultItem {...full} />);

        const card = screen.getByRole('region', { name: 'Original PDF' });
        const button = within(card).getByRole('button', {
            name: 'Download the original PDF',
        });

        expect(within(card).queryByText(/virus|checked/i)).toBeNull();
        await userEvent.click(button);
        expect(clicked).toEqual([full.own?.original?.url]);

        later(4);
        await userEvent.click(button);
        expect(asked().only).toEqual(['own', 'title', 'kind', 'occurredOn']);
        const next = fresh(full);
        act(() =>
            asked().onSuccess?.({
                props: next,
            }),
        );
        expect(clicked.at(-1)).toBe(next.own?.original?.url);
    });

    it('asks for the paper again when somebody looks whether the original is checked by now', async () => {
        renderKit(<VaultItem {...states.originalWaits.props} />);
        const card = screen.getByRole('region', { name: 'Original PDF' });

        expect(
            within(card).queryByRole('button', { name: /Download/ }),
        ).not.toBeInTheDocument();
        await userEvent.click(
            within(card).getByRole('button', { name: 'Look again' }),
        );
        expect(asked().only).toEqual(['own', 'title', 'kind', 'occurredOn']);
        act(() => asked().onFinish?.());
        expect(
            await within(card).findByText(/It is still being checked/),
        ).toBeVisible();
    });

    it('says what to do about an original that was refused', () => {
        renderKit(<VaultItem {...states.originalRefused.props} />);

        expect(
            screen.getByText('This file could not be accepted'),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', { name: /original|Look again/ }),
        ).not.toBeInTheDocument();
    });

    it('says when the original was not kept, and nothing when there never was one', () => {
        const { unmount } = renderKit(
            <VaultItem {...states.originalNotKept.props} />,
        );

        expect(
            screen.getByText(/The original PDF was not kept/),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /original/ }),
        ).not.toBeInTheDocument();
        unmount();

        renderKit(<VaultItem {...states.madeByDoctor.props} />);
        expect(screen.queryByText(/original/i)).not.toBeInTheDocument();
    });

    it('names a paper that looks the same', () => {
        renderKit(<VaultItem {...states.looksTheSame.props} />);

        expect(
            screen.getByText('This looks the same as Blood test, first copy'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Open that paper' }),
        ).toHaveAttribute('href', `${vault}/items/i4`);
    });

    it('offers no change and no delete for a paper that a doctor made', () => {
        renderKit(<VaultItem {...states.madeByDoctor.props} />);

        expect(
            screen.queryByRole('button', { name: /Change name/ }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /Delete/ }),
        ).not.toBeInTheDocument();
        expect(screen.queryByText('Added by')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Hide' }),
        ).toBeInTheDocument();
    });
});

describe('what the own side can do', () => {
    // Another tab gave the paper a new name. The fresh link of the PDF brings a new version: with the old
    // name beside it, a save would write the old name over the new one, and the server could not refuse it.
    it('never sends an old name with a new version', async () => {
        const { rerender } = renderKit(<VaultItem {...full} />);
        later(4);
        await press('Download the original PDF');

        const now: VaultItemPageProps = {
            ...full,
            title: 'Blood test, March',
            occurredOn: '2026-12-02',
            own: {
                ...full.own!,
                change: { ...full.own!.change!, version: 'v-new' },
            },
        };
        const answer = Object.fromEntries(
            Object.entries(now).filter(([name]) =>
                asked().only!.includes(name),
            ),
        );
        rerender(<VaultItem {...full} {...answer} />);
        await press('Change name, kind or date');
        await press('Save');

        expect(visit.mock.lastCall![1]?.data).toEqual({
            title: 'Blood test, March',
            kind: full.kind,
            occurred_on: '2026-12-02',
            version: 'v-new',
        });
    });

    it('opens the share form with this paper', () => {
        renderKit(<VaultItem {...full} />);

        expect(
            screen.getByRole('link', { name: 'Share with a doctor' }),
        ).toHaveAttribute('href', `${vault}/shares/new?item=i1`);
    });

    it('sends a change with the version of the paper', async () => {
        renderKit(<VaultItem {...full} />);
        await press('Change name, kind or date');

        const sheet = screen.getByRole('dialog', { name: 'Change this paper' });
        const name = within(sheet).getByLabelText(/Name of the paper/);

        expect(name).toHaveValue('Blood test');
        expect(within(sheet).getByLabelText(/Date on the paper/)).toHaveValue(
            '01/12/2026',
        );
        await userEvent.clear(name);
        await userEvent.click(
            within(sheet).getByRole('button', { name: 'Save' }),
        );
        expect(
            within(sheet).getByText('Write a name for the paper.'),
        ).toBeInTheDocument();
        expect(visit).not.toHaveBeenCalled();

        await userEvent.type(name, ' Sugar test ');
        await userEvent.selectOptions(
            within(sheet).getByLabelText(/Kind of paper/),
            'Paper prescription',
        );
        await userEvent.click(
            within(sheet).getByRole('button', { name: 'Save' }),
        );

        const [url, options] = visit.mock.lastCall ?? [];

        expect(url).toBe(`${vault}/items/i1`);
        expect(options).toMatchObject({
            method: 'patch',
            data: {
                title: 'Sugar test',
                kind: 'prescription',
                occurred_on: '2026-12-01',
                version: '1',
            },
        });

        act(() => sent().onSuccess?.({ props: full }));
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        expect(screen.getByText('Your changes are saved.')).toBeInTheDocument();
    });

    it('shows a refused field in the form, and any other refusal at the top', async () => {
        const { rerender } = renderKit(<VaultItem {...full} />);
        await press('Change name, kind or date');
        await press('Save');
        act(() =>
            sent().onError?.({
                occurred_on: 'This day is after today.',
            }),
        );
        expect(
            within(screen.getByRole('dialog')).getByText(
                'This day is after today.',
            ),
        ).toBeInTheDocument();

        await press('Save');
        signedIn({ errors: { form: 'Not now.' } }, `${vault}/items/i1`);
        rerender(<VaultItem {...full} />);
        act(() =>
            sent().onError?.({
                form: 'Not now.',
            }),
        );
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        expect(screen.getByRole('alert')).toHaveTextContent('Not now.');
    });

    it('says that hiding ends the shares with doctors, then hides without a PIN', async () => {
        renderKit(<VaultItem {...full} />);
        await press('Hide');

        const question = screen.getByRole('alertdialog', {
            name: 'Hide this paper?',
        });

        expect(question).toHaveTextContent(
            'If it is shared with a doctor, that ends now.',
        );
        // A family manager may be the one who hides it: the words name the person, never "you".
        expect(question).toHaveTextContent(
            'Only Rahima Begum, and an adult who manages their health records, will see it.',
        );
        await userEvent.click(
            within(question).getByRole('button', { name: 'Hide' }),
        );
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/app/people/p1/hidden-items',
            {
                item_type: 'vault_item',
                item_id: 'i1',
                hidden_from_user_id: null,
            },
        ]);
    });

    it('marks a hidden paper, offers no share, and asks the PIN to show it again', async () => {
        renderKit(<VaultItem {...states.hidden.props} />);

        expect(
            screen.getByText('Hidden from everyone else'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Share with a doctor' }),
        ).not.toBeInTheDocument();
        await press('Show again');
        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'Everyone who may see this kind of record of Rahima Begum will be able to see it again.',
        );
        await userEvent.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Show again',
            }),
        );

        const [url, options] = visit.mock.lastCall ?? [];

        expect(url).toBe('/app/people/p1/hidden-items/r1');
        expect(options).toMatchObject({ method: 'delete' });
        act(() =>
            sent().onSuccess?.({
                // The page keeps its problem in the group of the own side.
                props: { own: { problem: { code: 'step_up_required' } } },
            }),
        );
        expect(
            await screen.findByRole('alertdialog', {
                name: 'Confirm it is you',
            }),
        ).toBeInTheDocument();
    });

    it('deletes with the version, after a question that names what is lost', async () => {
        renderKit(<VaultItem {...full} />);
        await press('Delete this upload');

        const question = screen.getByRole('alertdialog', {
            name: 'Delete this upload?',
        });

        expect(question).toHaveTextContent('This cannot be undone.');
        await userEvent.click(
            within(question).getByRole('button', { name: 'Delete' }),
        );
        expect(visit.mock.lastCall?.[0]).toBe(`${vault}/items/i1`);
        expect(visit.mock.lastCall?.[1]).toMatchObject({
            method: 'delete',
            data: { version: '1' },
        });
    });

    it('shows the cool-off after a PIN reset, and leaves the PIN question to its dialog', () => {
        const own = full.own!;
        const { rerender } = renderKit(
            <VaultItem
                {...full}
                own={{
                    ...own,
                    problem: { code: 'cooloff_active', minutes: 42 },
                }}
            />,
        );

        expect(screen.getByRole('alert')).toBeInTheDocument();
        rerender(
            <VaultItem
                {...full}
                own={{ ...own, problem: { code: 'step_up_required' } }}
            />,
        );
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});
