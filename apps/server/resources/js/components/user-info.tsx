import { UserRound } from 'lucide-react';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { useI18n } from '@/kit/i18n/i18n';
import type { User } from '@/types';

export function UserInfo({
    user,
    showEmail = false,
}: {
    user: User;
    showEmail?: boolean;
}) {
    const getInitials = useInitials();
    const { t } = useI18n();
    // Name and email are both nullable (a patient who signed up with a phone only): show the name,
    // else the email, else a placeholder. The phone is never shared with the browser (R2).
    // A blank name or email counts as missing (verifier round 3).
    const shown = [user.name, user.email]
        .map((value) => value?.trim() ?? '')
        .find((value) => value !== '');
    const initials = shown ? getInitials(shown) : '';

    return (
        <>
            <Avatar className="h-8 w-8 overflow-hidden rounded-full">
                <AvatarFallback className="rounded-lg bg-neutral-200 text-black dark:bg-neutral-700 dark:text-white">
                    {initials || (
                        <UserRound aria-hidden="true" className="size-4" />
                    )}
                </AvatarFallback>
            </Avatar>
            <div className="grid flex-1 text-left text-sm leading-tight">
                <span className="truncate font-medium">
                    {shown ?? t('nav.account.no_name')}
                </span>
                {showEmail && user.email?.trim() && user.name?.trim() ? (
                    <span className="truncate text-xs text-muted-foreground">
                        {user.email}
                    </span>
                ) : null}
            </div>
        </>
    );
}
