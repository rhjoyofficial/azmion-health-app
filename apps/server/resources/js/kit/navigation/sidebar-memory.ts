// Folded and open groups of the sidebar, per user per browser (plan-WP-06 decision 23): localStorage
// `dorodi.sidebar.groups.<user id>` holds only the choices the user made ({ key: open }); a group
// the user never touched opens when the page is inside it. Across devices needs a column (WP-08).
// The expanded / rail choice is the `dorodi_sidebar` cookie, written by components/ui/sidebar.
import { useCallback, useState } from 'react';

export type GroupChoices = Record<string, boolean>;

export function groupsStorageKey(userId: string | null | undefined): string {
    return `dorodi.sidebar.groups.${userId ?? 'guest'}`;
}

function read(key: string): GroupChoices {
    try {
        const parsed: unknown = JSON.parse(
            window.localStorage.getItem(key) ?? '{}',
        );

        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
            return {};
        }

        return Object.fromEntries(
            Object.entries(parsed).filter(
                (entry): entry is [string, boolean] =>
                    typeof entry[1] === 'boolean',
            ),
        );
    } catch {
        // Private mode, a full store or a broken value: start fresh, never break the page.
        return {};
    }
}

export function useGroupChoices(userId: string | null | undefined) {
    const key = groupsStorageKey(userId);
    const [choices, setChoices] = useState<GroupChoices>(() => read(key));

    const choose = useCallback(
        (group: string, open: boolean) => {
            setChoices((current) => {
                const next = { ...current, [group]: open };

                try {
                    window.localStorage.setItem(key, JSON.stringify(next));
                } catch {
                    // Not stored: the choice still holds for this page view.
                }

                return next;
            });
        },
        [key],
    );

    return [choices, choose] as const;
}
