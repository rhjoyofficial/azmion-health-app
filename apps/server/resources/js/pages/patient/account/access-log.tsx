// PA-91 tab "Who opened my record" (plan-WP-08 decision 20): every opening of the viewer's record,
// or of a dependant they manage, by someone else, newest first: who (the display label of decision
// 45), in what role, on what basis, when in Dhaka time. Emergency openings are marked and say
// whether they were reviewed. The server filters and pages; the page only asks.
import { ShieldAlert } from 'lucide-react';
import { useAccountList } from '@/kit/accounts/account-list';
import { AccountCard, AccountPage } from '@/kit/accounts/account-page';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { AccessLogPageProps, AccessLogRow } from '@/types/accounts-pages';

/**
 * The roles a patient meets, in plain words. Roles are data (an admin can add one), so any other
 * code is shown as "Staff": a code such as OPS2 tells a patient nothing.
 */
const knownRoles = ['PAT', 'FAD', 'CG', 'DOC', 'DUT', 'HW'];

export default function AccessLog(props: AccessLogPageProps) {
    const { t, digits } = useI18n();
    const list = useAccountList<AccessLogRow>('entries', props.entries, {
        filters: ['person'],
    });
    const several = props.people.length > 1;
    const title = t('accounts.access_log.title');

    return (
        <AccountPage
            title={title}
            intro={t('accounts.access_log.intro')}
            tabs={props.tabs}
            activeTab="access_log"
        >
            <AccountCard title={t('accounts.access_log.card')}>
                {several ? (
                    <FormField label={t('accounts.access_log.person')}>
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={list.state.filters.person ?? ''}
                                onChange={(event) =>
                                    list.visit({
                                        filters: {
                                            person: event.target.value || null,
                                        },
                                    })
                                }
                                options={[
                                    {
                                        value: '',
                                        label: t(
                                            'accounts.access_log.everyone',
                                        ),
                                    },
                                    ...props.people.map((person) => ({
                                        value: person.personId,
                                        label: person.name,
                                    })),
                                ]}
                            />
                        )}
                    </FormField>
                ) : null}
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('accounts.access_log.empty')}
                        message={t('accounts.access_log.empty_hint')}
                    />
                ) : (
                    <ul
                        aria-label={title}
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-4"
                    >
                        {list.rows.map((entry) => {
                            const role = t(
                                `accounts.access_log.role.${knownRoles.includes(entry.viewerRole) ? entry.viewerRole : 'staff'}`,
                            );
                            // A row may come without a name: then the role says who it was, and a
                            // line says that the name is missing.
                            const name = entry.viewerLabel?.trim() || null;

                            return (
                                <li
                                    key={entry.id}
                                    className="flex min-w-0 flex-col gap-2 border-t border-border-default pt-4 first:border-t-0 first:pt-0"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <h3 className="min-w-0 text-body-strong break-words text-text-primary">
                                            {name ?? role}
                                        </h3>
                                        {name === null ? null : (
                                            <Badge tone="neutral">{role}</Badge>
                                        )}
                                    </div>
                                    {name === null ? (
                                        <p className="text-body text-text-secondary">
                                            {t('accounts.access_log.no_name')}
                                        </p>
                                    ) : null}
                                    {entry.basis === 'emergency' ? (
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Badge
                                                tone="danger"
                                                icon={ShieldAlert}
                                            >
                                                {t(
                                                    'accounts.access_log.emergency',
                                                )}
                                            </Badge>
                                            <span className="text-body text-text-primary">
                                                {entry.reviewedAt === null
                                                    ? t(
                                                          'accounts.access_log.not_reviewed',
                                                      )
                                                    : t(
                                                          'accounts.access_log.reviewed',
                                                          {
                                                              date: formatDate(
                                                                  entry.reviewedAt,
                                                                  { digits },
                                                              ),
                                                          },
                                                      )}
                                            </span>
                                        </div>
                                    ) : (
                                        <p className="text-body text-text-primary">
                                            {t(
                                                `accounts.access_log.basis.${entry.basis}`,
                                            )}
                                        </p>
                                    )}
                                    {several ? (
                                        <p className="text-body text-text-secondary">
                                            {t(
                                                'accounts.access_log.record_of',
                                                {
                                                    name: entry.person.name,
                                                },
                                            )}
                                        </p>
                                    ) : null}
                                    <DateText
                                        value={entry.occurredAt}
                                        mode="datetime"
                                        className="text-small text-text-secondary"
                                    />
                                </li>
                            );
                        })}
                    </ul>
                )}
                {list.footer}
            </AccountCard>
        </AccountPage>
    );
}
