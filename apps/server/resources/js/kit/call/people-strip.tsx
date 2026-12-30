// Who is in the call, in words: the same list on every side, so nobody listens without the others knowing (plan-WP-16 decision 6).
import { Users } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { CallState } from '@/types/calls-pages';
import { useNames } from './stage';

export function PeopleStrip({ state }: { state: CallState }) {
    const { t } = useI18n();
    const nameOf = useNames();

    return (
        <section
            aria-label={t('call.people')}
            className="flex min-w-0 flex-wrap items-center gap-2 text-body"
        >
            <span className="inline-flex items-center gap-2 text-text-secondary">
                <Icon icon={Users} size="sm" />
                {t('call.people')}
            </span>
            {state.people.length === 0 ? (
                <span className="text-text-secondary">{t('call.nobody')}</span>
            ) : (
                <ul className="flex min-w-0 flex-wrap gap-2">
                    {state.people.map((person) => (
                        <li
                            key={person.place}
                            className="max-w-full min-w-0 rounded-md bg-surface-sunken px-3 py-1 break-words text-text-primary"
                        >
                            {person.isMe ? t('call.you') : nameOf(person)}{' '}
                            <span className="text-caption text-text-secondary">
                                {t(`call.role.${person.role}`)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
