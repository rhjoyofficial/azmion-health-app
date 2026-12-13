import { UserRound } from 'lucide-react';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { nameForInitials, useInitials } from '@/hooks/use-initials';
import { useI18n } from '@/kit/i18n/i18n';
import type { User } from '@/types';

export function UserInfo({ user }: { user: User }) {
    const getInitials = useInitials();
    const { t } = useI18n();
    // The shared name is the person's name or a masked phone (`*******678`, plan-WP-07 decision
    // 34); a blank one shows a placeholder. A masked phone never becomes initials.
    const shown = user.name.trim();
    const initials = getInitials(nameForInitials(shown));

    return (
        <>
            <Avatar className="h-8 w-8 overflow-hidden rounded-full">
                <AvatarFallback className="rounded-lg bg-surface-sunken text-text-primary">
                    {initials || (
                        <UserRound aria-hidden="true" className="size-4" />
                    )}
                </AvatarFallback>
            </Avatar>
            <div className="grid flex-1 text-left text-sm leading-tight">
                <span className="truncate font-medium">
                    {shown === '' ? t('nav.account.no_name') : shown}
                </span>
            </div>
        </>
    );
}
