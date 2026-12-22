// The person picker of the patient web (PA-17, WB-17, plan-WP-08 decisions 2 and 50): whose records
// the pages show: me, a dependant I manage, a person I care for. It is the kit's AccountSwitcher
// with the Accounts words, plus one "Consent needed for {name}" link for each dependant whose
// consent is due. A pick is a POST to the URL the server gave for that person: the server keeps the
// pick for the picker and the bar only, and checks access again on every request (decision 2).
import { Link, router } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import { AccountSwitcher } from '@/kit/navigation/account';
import { cn } from '@/lib/utils';
import type { Relationship } from '@/types/accounts-pages';

/** One person the viewer may pick. Not in the page contract yet: see the hand-back of group E1. */
export type PickerPerson = {
    personId: string;
    name: string;
    /** The viewer, a dependant the viewer manages, or a person the viewer is caregiver for. */
    kind: 'self' | 'dependant' | 'cared_for';
    relationship: Relationship | null;
    /** A dependant whose consent is due (decision 50); false for everyone else. */
    consentNeeded: boolean;
    /** GET the consent page of that dependant; null unless consentNeeded. */
    consentUrl: string | null;
    /** POST: makes this person the picked one. */
    pickUrl: string;
};

export function PersonPicker({
    people,
    currentId,
    addHref,
    className,
}: {
    people: PickerPerson[];
    /** The picked person, or the viewer's own person while nobody is picked. */
    currentId: string;
    /** GET the family page: shows "Add family member" at the end of the list. */
    addHref?: string | null;
    className?: string;
}) {
    const { t } = useI18n();

    if (people.length === 0) {
        return null;
    }

    const detail = (person: PickerPerson): string | undefined => {
        if (person.kind === 'cared_for') {
            return t('accounts.picker.cared_for');
        }

        if (person.kind === 'dependant') {
            return [
                person.relationship
                    ? t(`accounts.relationship.${person.relationship}`)
                    : null,
                t('accounts.picker.dependant'),
            ]
                .filter(Boolean)
                .join(' · ');
        }

        return undefined;
    };
    const due = people.filter(
        (person) => person.consentNeeded && person.consentUrl,
    );

    return (
        <div
            className={cn('flex min-w-0 flex-col items-start gap-2', className)}
        >
            <AccountSwitcher
                people={people.map((person) => ({
                    id: person.personId,
                    name: person.name,
                    detail: detail(person),
                    self: person.kind === 'self',
                }))}
                currentId={currentId}
                onSelect={(id) => {
                    const picked = people.find(
                        (person) => person.personId === id,
                    );

                    if (picked && picked.personId !== currentId) {
                        router.post(
                            picked.pickUrl,
                            {},
                            { preserveScroll: true },
                        );
                    }
                }}
                onAdd={addHref ? () => router.visit(addHref) : undefined}
            />
            {due.length > 0 ? (
                <ul
                    aria-label={t('accounts.picker.consent_list')}
                    className="flex flex-col gap-1"
                >
                    {due.map((person) => (
                        <li key={person.personId}>
                            <Link
                                href={person.consentUrl ?? ''}
                                className="inline-flex min-h-touch items-center rounded-sm"
                            >
                                <Badge tone="warning" icon={TriangleAlert}>
                                    {t('accounts.picker.consent_needed', {
                                        name: person.name,
                                    })}
                                </Badge>
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}
