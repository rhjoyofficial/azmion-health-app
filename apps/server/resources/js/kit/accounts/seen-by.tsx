// Who sees a grown-up dependant (Accounts\Support\FamilySight): every adult of a family sees and manages the record of each dependant. So
// the names stand beside the tick that says the person agreed, and go back with it; a tick belongs to the names it was put on.
import { useI18n } from '@/kit/i18n/i18n';
import type { FamilyName } from '@/types/accounts-pages';

/** For useConsentTicks: other names take the tick off again, as another version of the text does. */
export function besideNames<T extends object>(
    text: T,
    people: FamilyName[],
): T & { shown: string } {
    return { ...text, shown: people.map((one) => one.id).join() };
}

export function namesOf(people: FamilyName[]): string {
    return people.map((one) => one.name).join(', ');
}

export function SeenBy({
    name,
    people,
}: {
    /** The dependant. */
    name: string;
    people: FamilyName[];
}) {
    const { t } = useI18n();

    return (
        <div className="flex flex-col gap-1 text-body wrap-anywhere text-text-primary">
            {people.length === 0 ? null : (
                <p>
                    {t('accounts.declaration.seen_by', {
                        name,
                        names: namesOf(people),
                    })}
                </p>
            )}
            <p>{t('accounts.declaration.seen_later', { name })}</p>
        </div>
    );
}
