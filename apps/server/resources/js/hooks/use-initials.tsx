import { useCallback } from 'react';

export type GetInitialsFn = (fullName: string) => string;

function getInitial(name: string): string {
    return Array.from(name)[0] ?? '';
}

export function useInitials(): GetInitialsFn {
    return useCallback((fullName: string): string => {
        const names = fullName.trim().split(/\s+/u).filter(Boolean);

        if (names.length === 0) {
            return '';
        }

        if (names.length === 1) {
            return getInitial(names[0]).toUpperCase();
        }

        const firstInitial = getInitial(names[0]);
        const lastInitial = getInitial(names[names.length - 1]);

        return `${firstInitial}${lastInitial}`.toUpperCase();
    }, []);
}

/**
 * The shared display name is a person's name, or a masked phone (`*******678`) until a name exists
 * (plan-WP-07 decision 34). A masked phone gives no initials: the avatar shows the person icon and
 * never a digit or a star.
 */
export function nameForInitials(name: string | null | undefined): string {
    const trimmed = name?.trim() ?? '';

    return /\p{L}/u.test(trimmed) ? trimmed : '';
}
