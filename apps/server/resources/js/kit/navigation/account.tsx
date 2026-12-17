// AccountSwitcher 50:1254 (the person picker of the patient web: whose consults, vault and
// prescriptions the page shows) and the avatar menu of the console and admin top bars.
// Radix dropdown menu underneath: Enter, Space or arrow keys open it, arrows move, Escape closes.
import * as Menu from '@radix-ui/react-dropdown-menu';
import { Link } from '@inertiajs/react';
import { Check, ChevronDown, ChevronUp, LogOut, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { PersonInitials } from './brand-logo';

export type AccountPerson = {
    id: string;
    name: string;
    /** Second line: relation and login kind ("Father · own login"). */
    detail?: string;
    initials?: string;
    /** The signed-in account holder ("Rahima (you)"). */
    self?: boolean;
};

const panel =
    'z-50 min-w-72 rounded-md border border-border-default bg-surface-card p-2 shadow-raised';
const row =
    'flex w-full cursor-default items-center gap-3 rounded-sm px-2 py-2 text-left outline-none data-[highlighted]:bg-surface-sunken';

export function AccountSwitcher({
    people,
    currentId,
    onSelect,
    onAdd,
    className,
}: {
    people: AccountPerson[];
    currentId: string;
    onSelect: (id: string) => void;
    /** Shows "Add family member" at the end when given. */
    onAdd?: () => void;
    className?: string;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const nameOf = (person: AccountPerson) =>
        person.self ? t('nav.account.you', { name: person.name }) : person.name;
    const current =
        people.find((person) => person.id === currentId) ?? people[0];

    if (!current) {
        return null;
    }

    return (
        <Menu.Root open={open} onOpenChange={setOpen}>
            <Menu.Trigger
                aria-label={t('nav.account.trigger', { name: nameOf(current) })}
                className={cn(
                    'inline-flex min-h-touch min-w-0 items-center gap-2 rounded-full bg-surface-sunken py-1 pr-3 pl-1 text-body-strong text-text-primary',
                    className,
                )}
            >
                <PersonInitials
                    name={current.name}
                    initials={current.initials}
                />
                {/* Under 640 px only the initials show (the button's name keeps the person). */}
                <span className="max-w-44 min-w-0 truncate max-sm:hidden">
                    {nameOf(current)}
                </span>
                <Icon
                    icon={open ? ChevronUp : ChevronDown}
                    size="sm"
                    tone="default"
                />
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Content align="end" sideOffset={8} className={panel}>
                    <Menu.Label className="sr-only">
                        {t('nav.account.label')}
                    </Menu.Label>
                    <Menu.RadioGroup
                        value={current.id}
                        onValueChange={onSelect}
                    >
                        {people.map((person) => (
                            <Menu.RadioItem
                                key={person.id}
                                value={person.id}
                                className={cn(
                                    row,
                                    person.id === current.id &&
                                        'bg-surface-primary-subtle data-[highlighted]:bg-surface-primary-subtle',
                                )}
                            >
                                <PersonInitials
                                    name={person.name}
                                    initials={person.initials}
                                    size="md"
                                />
                                <span className="flex min-w-0 flex-1 flex-col">
                                    <span className="truncate text-body-strong text-text-primary">
                                        {nameOf(person)}
                                    </span>
                                    {person.detail ? (
                                        <span className="truncate text-small text-text-secondary">
                                            {person.detail}
                                        </span>
                                    ) : null}
                                </span>
                                <Menu.ItemIndicator>
                                    <Icon
                                        icon={Check}
                                        size="sm"
                                        tone="primary"
                                    />
                                </Menu.ItemIndicator>
                            </Menu.RadioItem>
                        ))}
                    </Menu.RadioGroup>
                    {onAdd ? (
                        <Menu.Item
                            onSelect={onAdd}
                            className={cn(
                                row,
                                'text-body-strong text-text-link',
                            )}
                        >
                            <Icon icon={UserPlus} tone="primary" />
                            {t('nav.account.add_member')}
                        </Menu.Item>
                    ) : null}
                </Menu.Content>
            </Menu.Portal>
        </Menu.Root>
    );
}

/** The avatar of the console and admin top bars: who is signed in, and sign out. */
export function UserMenu({
    name,
    roleName,
    initials,
    signOutHref,
}: {
    name: string;
    roleName?: string;
    initials?: string;
    signOutHref?: string;
}) {
    const { t } = useI18n();

    return (
        <Menu.Root>
            <Menu.Trigger
                aria-label={t('nav.user_menu', { name })}
                className="inline-flex size-touch shrink-0 items-center justify-center rounded-full"
            >
                <PersonInitials name={name} initials={initials} size="md" />
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Content align="end" sideOffset={8} className={panel}>
                    <Menu.Label className="flex flex-col px-2 py-1.5">
                        <span className="text-label text-text-primary">
                            {name}
                        </span>
                        {roleName ? (
                            <span className="text-small text-text-muted">
                                {roleName}
                            </span>
                        ) : null}
                    </Menu.Label>
                    {signOutHref ? (
                        <Menu.Item
                            asChild
                            className={cn(row, 'text-body text-text-primary')}
                        >
                            <Link href={signOutHref} method="post" as="button">
                                <Icon icon={LogOut} size="sm" tone="default" />
                                {t('nav.sign_out')}
                            </Link>
                        </Menu.Item>
                    ) : null}
                </Menu.Content>
            </Menu.Portal>
        </Menu.Root>
    );
}
