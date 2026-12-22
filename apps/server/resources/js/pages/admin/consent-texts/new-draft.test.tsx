// The form of a new draft on AD-36 after the review RW8E2: a refusal that belongs to no field of the
// form is said on top of it (M1: a draft is open already comes under `key`), a refusal of a field
// stands only at that field, and every key starts with an empty form (guard M30).
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { refuse } from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { ConsentTextsPageProps } from '@/types/admin-pages';
import ConsentTexts from './index';

type User = ReturnType<typeof userEvent.setup>;

const keyRow = (key: string): ConsentTextsPageProps['keys'][number] => ({
    key,
    audience: 'patient',
    signupTick: null,
    required: false,
    purposes: ['offers'],
    versions: [],
});

const props: ConsentTextsPageProps = {
    keys: [keyRow('offers_sms'), keyRow('offers_mail')],
    actions: { create: '/admin/consent-texts' },
};

const sheet = () => within(screen.getByRole('dialog'));
const open = (user: User, key: string) =>
    user.click(
        screen.getByRole('button', { name: `New draft version of ${key}` }),
    );

async function fillAndSend(user: User) {
    for (const name of [/^Title/, /^Text/, /^Reason for the change/]) {
        await user.type(sheet().getByRole('textbox', { name }), 'Some words');
    }

    await user.click(
        sheet().getByRole('button', { name: 'Create the drafts' }),
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/consent-texts', {
        permissions: ['accounts.consent_texts.publish'],
    });
});

describe('a refused new draft', () => {
    it('says on top of the form that a draft is open already, and keeps the words', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTexts {...props} />);

        await open(user, 'offers_sms');
        await fillAndSend(user);
        refuse('post', { key: 'This text has an open draft already.' });

        expect(sheet().getByRole('alert')).toHaveTextContent(
            'This text has an open draft already.',
        );
        expect(sheet().getByRole('textbox', { name: /^Text/ })).toHaveValue(
            'Some words',
        );
    });

    it('says the refusal of a field only at the field', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTexts {...props} />);

        await open(user, 'offers_sms');
        await fillAndSend(user);
        refuse('post', { body: 'This text is too long.' });

        expect(sheet().getAllByText('This text is too long.')).toHaveLength(1);
        expect(
            sheet().getByRole('textbox', { name: /^Text/ }),
        ).toHaveAccessibleDescription(/This text is too long\./);
    });
});

it('a new draft of another key starts empty', async () => {
    const user = userEvent.setup();
    renderKit(<ConsentTexts {...props} />);

    await open(user, 'offers_sms');
    await user.type(
        sheet().getByRole('textbox', { name: /^Title/ }),
        'Words of the first key',
    );
    await user.keyboard('{Escape}');
    await open(user, 'offers_mail');

    for (const name of [/^Title/, /^Text/, /^Reason for the change/]) {
        expect(sheet().getByRole('textbox', { name })).toHaveValue('');
    }
});
