// The form "open a request for a removed dependant" of AD-23 after the review RW8E2: it never opens
// with the person before (M8), one press opens one request (L1), a refusal of the whole request is
// said (M1, the same fault as in AD-36), and its hint names the page that really shows the id (H1).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { TUNI, answer, refuse } from '@/kit/test/accounts-admin';
import { pageOf, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { DataRequestsPageProps } from '@/types/admin-pages';
import DataRequests from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

type User = ReturnType<typeof userEvent.setup>;

const props: DataRequestsPageProps = {
    requests: pageOf([]),
    filters: { status: null, type: null, overdue: false, mine: false },
    actions: { openForRemoved: '/admin/data-requests' },
};

const openButton = () =>
    screen.getByRole('button', {
        name: 'Open a request for a removed dependant',
    });
const sheet = () => within(screen.getByRole('dialog'));
const idBox = () => sheet().getByRole('textbox', { name: /^Person ID/ });

async function fillAndSend(user: User) {
    await user.type(idBox(), TUNI);
    await user.selectOptions(
        sheet().getByRole('combobox', { name: /^Kind/ }),
        'export',
    );
    await user.type(
        sheet().getByRole('textbox', { name: /^Reason for opening/ }),
        'The mother asked by phone for the old records',
    );
    await user.click(sheet().getByRole('button', { name: 'Open the request' }));
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/data-requests', {
        permissions: ['accounts.data_rights.process'],
    });
});

describe('the form for a removed dependant', () => {
    it('says that the id stands on the page Patient accounts', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);
        await user.click(openButton());

        expect(idBox()).toHaveAccessibleDescription(
            /Find the parent on Patient accounts/,
        );
    });

    it('closed for one person, it opens empty', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.click(openButton());
        await user.click(
            sheet().getByRole('button', { name: 'Open the request' }),
        );
        await user.type(idBox(), 'person-one');
        await user.keyboard('{Escape}');
        await user.click(openButton());

        expect(idBox()).toHaveValue('');
        expect(sheet().queryByText('Choose the kind of request.')).toBeNull();
    });

    it('after a request was opened, it opens empty', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.click(openButton());
        await fillAndSend(user);
        answer('post');
        await user.click(openButton());

        expect(idBox()).toHaveValue('');
    });

    it('Enter while the first one is on its way sends nothing more', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.click(openButton());
        await fillAndSend(user);
        await user.type(idBox(), '{Enter}');

        expect(post).toHaveBeenCalledTimes(1);
    });

    it('a refusal of the whole request is shown in the form', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...props} />);

        await user.click(openButton());
        await fillAndSend(user);
        refuse('post', { form: 'The person has an open request already.' });

        expect(sheet().getByRole('alert')).toHaveTextContent(
            'The person has an open request already.',
        );
    });

    it('its button may wrap on a narrow screen (L15)', () => {
        renderKit(<DataRequests {...props} />);

        expect(openButton()).toHaveClass('max-w-full', 'whitespace-normal');
    });
});
