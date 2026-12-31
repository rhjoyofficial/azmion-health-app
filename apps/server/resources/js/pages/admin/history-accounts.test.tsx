// The record history of a data rights request and of a patient account (plan-WP-08 M12): the kind of
// the record and every action the server writes on it have words in both languages, never a code.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { recordHistory } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import type { RecordHistoryPageProps } from '@/types/admin-pages';
import RecordHistory from './history';

/** What the accounts module writes on these two records (its calls of AuditLogger::audit). */
const actions = {
    data_request: [
        'data_request.created',
        'data_request.assigned',
        'data_request.updated',
        'data_request.cancelled',
        'export.retried',
        'export.failed',
        'export.downloaded',
        'export.ended',
        'deletion.accepted',
        'deletion.accept_undone',
        'deletion.kept',
        'deletion.confirmed_by_person',
        'deletion.last_notice_sent',
        'deletion.last_notice_void',
        'deletion.stopped',
        'deletion.resumed',
        'deletion.restored',
        'deletion.erased',
    ],
    account: [
        'account.registered',
        'account.locked',
        'account.unlocked',
        'account.frozen_by_link',
        'account.signed_out_all',
        'identity.nid_limit_hit',
        'patient_lookup.searched',
        'patient_lookup.history_read',
        'consent_log.searched',
    ],
} as const;

const subjects = {
    data_request: ['Data rights request', 'ডেটা অধিকারের অনুরোধ'],
    account: ['Patient account', 'রোগীর অ্যাকাউন্ট'],
} as const;

type Kind = keyof typeof actions;

const cases = (Object.keys(actions) as Kind[]).flatMap((kind) =>
    (['en', 'bn'] as const).map((locale) => [kind, locale] as const),
);

function props(type: Kind, action?: string): RecordHistoryPageProps {
    const page = recordHistory();

    return {
        ...page,
        subject: { type, label: 'Sample record' },
        history:
            action === undefined
                ? page.history
                : {
                      ...page.history,
                      data: page.history.data
                          .slice(0, 1)
                          .map((entry) => ({ ...entry, action })),
                  },
    };
}

beforeEach(() => {
    setAdminPage('/admin/data-requests/r1/history', {
        permissions: ['accounts.data_rights.process'],
    });
});

describe('the history of the accounts records', () => {
    it.each(cases)('names the record: %s, %s', (kind, locale) => {
        renderKit(<RecordHistory {...props(kind)} />, { locale });

        expect(
            within(screen.getByRole('main')).getByText(
                subjects[kind][locale === 'en' ? 0 : 1],
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/history\.subject/)).toBeNull();
    });

    it.each(cases)('has words for every action: %s, %s', (kind, locale) => {
        for (const action of actions[kind]) {
            const { unmount } = renderKit(
                <RecordHistory {...props(kind, action)} />,
                { locale },
            );

            // Without words the page shows the code with spaces in place of the marks.
            expect(
                screen.queryByText(action.replace(/[._]+/g, ' ')),
                action,
            ).toBeNull();
            unmount();
        }
    });
});
