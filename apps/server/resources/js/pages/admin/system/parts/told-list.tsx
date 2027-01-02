// Who was told about one alarm, which way, and whether it went: a message that nobody took must not look like one that arrived.
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ToldPerson } from '../types';

export function ToldList({ told }: { told: ToldPerson[] }) {
    const { t } = useI18n();
    const format = useFormat();

    if (told.length === 0) {
        return (
            <span className="text-small text-text-secondary">
                {t('admin_system.told.nobody')}
            </span>
        );
    }

    return (
        <ul className="flex min-w-0 flex-col gap-1 text-small text-text-secondary">
            {told.map((one, at) => (
                <li key={`${one.way}-${one.who ?? at}`} className="break-words">
                    {t(
                        one.hasGone
                            ? 'admin_system.told.line.sent'
                            : 'admin_system.told.line.failed',
                        {
                            who: one.who ?? t('admin_system.told.gone'),
                            way: t(`admin_system.way.${one.way}`),
                            count: format.number(one.times),
                        },
                    )}
                </li>
            ))}
        </ul>
    );
}
