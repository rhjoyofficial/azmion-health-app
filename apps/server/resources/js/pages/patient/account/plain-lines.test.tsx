// Two places where the server sends less than usual (review of WP-08 groups B and D1), and the page
// must say so in words instead of leaving a gap:
// - an opening of the record without the name of who opened it (`viewerLabel` null): the role alone
//   read as if "Staff" were a name;
// - a request our support team opened and only they can end (`cancelUrl` null while it is open): a
//   person looked for the cancel button that every other open request has.
// And two words that no page uses any more are gone.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import {
    accessLogProps,
    cursorPage,
    dataRequest,
    dataRightsProps,
    opening,
} from '@/kit/test/account-pages';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DataRequestRow } from '@/types/accounts-pages';
import AccessLog from './access-log';
import DataRights from './data-rights';

const log = (viewerLabel: string | null) => (
    <AccessLog
        {...accessLogProps}
        entries={cursorPage([opening({ viewerLabel })], null)}
    />
);
const requests = (row: Partial<DataRequestRow>) => (
    <DataRights
        {...dataRightsProps}
        requests={{
            data: [dataRequest(row)],
            meta: { page: 1, limit: 20, total: 1, last_page: 1 },
            links: {},
        }}
    />
);
const noName = {
    en: 'The name of the person who opened it cannot be shown here.',
    bn: 'যিনি খুলেছেন তাঁর নাম এখানে দেখানো যাচ্ছে না।',
};
const noCancel = {
    en: 'You cannot cancel this request here. If you have a question, contact support.',
    bn: 'এই অনুরোধ এখান থেকে বাতিল করা যাবে না। কোনো প্রশ্ন থাকলে সাপোর্টে যোগাযোগ করুন।',
};

useLooks();

beforeEach(() => {
    signedIn();
});

describe.each(looks)('the plain lines, %s, %s', (locale, theme) => {
    it('have no axe violation', async () => {
        wear(theme);

        const first = renderKit(log(null), { locale });

        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(requests({ origin: 'operations' }), {
            locale,
        });

        await expectNoAxeViolations(second.container);
    });
});

describe('an opening without a name', () => {
    it.each(['en', 'bn'] as const)('says so in plain words, %s', (locale) => {
        renderKit(log(null), { locale });

        const item = within(screen.getAllByRole('listitem').at(-1)!);

        expect(item.getByText(noName[locale])).toBeVisible();
        // Who it was as far as the server says: the role, once.
        expect(
            item.getAllByText(
                messagesFor(locale)['accounts.access_log.role.DOC'],
            ),
        ).toHaveLength(1);
    });

    it('says nothing of the kind when the name is there', () => {
        renderKit(log('Dr. Anwar Hossain'));

        expect(screen.queryByText(noName.en)).toBeNull();
    });
});

describe('a request our support team opened', () => {
    it.each(['en', 'bn'] as const)(
        'says why there is no cancel button, and whom to ask, %s',
        (locale) => {
            renderKit(requests({ origin: 'operations' }), { locale });

            expect(screen.getByText(noCancel[locale])).toBeVisible();
            expect(
                screen.queryByRole('button', {
                    name: messagesFor(locale)['accounts.data_rights.cancel'],
                }),
            ).toBeNull();
        },
    );

    it.each<[string, Partial<DataRequestRow>]>([
        [
            'can be cancelled here',
            { origin: 'operations', cancelUrl: '/app/data-requests/r1/cancel' },
        ],
        [
            'is closed',
            {
                origin: 'operations',
                status: 'done',
                closedAt: '2026-12-12T04:00:00Z',
            },
        ],
    ])('not when it %s', (_, row) => {
        renderKit(requests(row));

        expect(screen.queryByText(noCancel.en)).toBeNull();
    });
});

describe('words that no page uses', () => {
    it.each(['en', 'bn'] as const)('are gone, %s', (locale) => {
        const words = Object.keys(messagesFor(locale));

        expect(words).not.toContain('accounts.title');
        expect(words).not.toContain('accounts.family.sent_on');
    });
});
