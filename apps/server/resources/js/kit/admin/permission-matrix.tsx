// PermissionMatrix (AD-07, plan-WP-09 decisions 29 to 31, 55): one tick per permission key of a
// role, grouped by module (M01 to M16, the spec/03 tables). A tick is never enabled when the key
// is protected for the role (decision 31), when adding it would go beyond the role's ceiling
// (decision 55), or when it touches health data and the role is a no-health role (decision 30);
// each says why. The server refuses all of these anyway: the matrix only shows the rules.
// Beside each tick, the permission matrix letter of the role for that key (WP-09 step 4 F-A3,
// Figma AD-07): a chip with the letter and its words, one legend line above the groups.
import { HeartPulse } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Checkbox } from '@/kit/forms/checkbox';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { RolePermissionRow } from '@/types/admin-pages';

export type PermissionMatrixProps = {
    /** The role's name, for the group's accessible label. */
    label: string;
    permissions: RolePermissionRow[];
    /** The keys ticked now (the granted ones plus the person's changes). */
    checked: ReadonlySet<string>;
    onChange: (key: string, on: boolean) => void;
    /** The admin role (decision 29): every tick shown, none enabled. */
    readOnly?: boolean;
    noHealthData?: boolean;
    className?: string;
};

type MatrixLetter = NonNullable<RolePermissionRow['letter']>;

/** AD-07 chips: Allow green, Scoped blue, Reason amber, Own record primary, Never grey. */
const LETTER_TONE: Record<MatrixLetter, BadgeTone> = {
    A: 'success',
    S: 'info',
    R: 'warning',
    O: 'primary',
    N: 'neutral',
};

/** Why a tick cannot change, or null when it can. */
export function lockedReason(
    row: RolePermissionRow,
    noHealthData: boolean,
): 'protected' | 'never_health' | 'ceiling' | null {
    if (row.protected) {
        return 'protected';
    }

    if (noHealthData && row.touchesHealthData && !row.granted) {
        return 'never_health';
    }

    if (row.outsideCeiling && !row.granted) {
        return 'ceiling';
    }

    return null;
}

export function PermissionMatrix({
    label,
    permissions,
    checked,
    onChange,
    readOnly = false,
    noHealthData = false,
    className,
}: PermissionMatrixProps) {
    const { t, locale } = useI18n();
    const modules = [...new Set(permissions.map((row) => row.module))].sort(
        (a, b) => a.localeCompare(b, 'en', { numeric: true }),
    );
    const reasons = {
        protected: t('admin_roles.matrix.protected'),
        never_health: t('admin_roles.matrix.never_health'),
        ceiling: t('admin_roles.matrix.ceiling'),
    } as const;
    const hasLetters = permissions.some((row) => row.letter !== null);

    return (
        <div
            role="group"
            aria-label={label}
            className={cn('flex flex-col gap-6', className)}
        >
            {hasLetters ? (
                <p className="text-small text-text-secondary">
                    {t('admin_roles.letter.legend')}
                </p>
            ) : null}
            {modules.map((module) => (
                <section key={module} className="flex flex-col gap-2">
                    <h3 className="text-overline text-text-secondary uppercase">
                        {t(`admin_roles.module.${module}`)}
                    </h3>
                    <ul className="flex flex-col divide-y divide-border-default">
                        {permissions
                            .filter((row) => row.module === module)
                            .map((row) => {
                                const reason = lockedReason(row, noHealthData);

                                return (
                                    <li
                                        key={row.key}
                                        className="flex flex-wrap items-start justify-between gap-3 py-3"
                                    >
                                        <Checkbox
                                            className="min-w-0 flex-1"
                                            label={
                                                locale === 'bn'
                                                    ? row.label.bn
                                                    : row.label.en
                                            }
                                            hint={
                                                reason
                                                    ? reasons[reason]
                                                    : undefined
                                            }
                                            checked={checked.has(row.key)}
                                            disabled={
                                                readOnly || reason !== null
                                            }
                                            onCheckedChange={(next) =>
                                                onChange(row.key, next === true)
                                            }
                                        />
                                        <span className="flex flex-wrap items-center gap-2">
                                            {row.touchesHealthData ? (
                                                <Badge
                                                    tone="info"
                                                    icon={HeartPulse}
                                                >
                                                    {t(
                                                        'admin_roles.matrix.health',
                                                    )}
                                                </Badge>
                                            ) : null}
                                            {row.letter !== null ? (
                                                <Badge
                                                    tone={
                                                        LETTER_TONE[row.letter]
                                                    }
                                                    className="text-mono"
                                                >
                                                    <span aria-hidden="true">
                                                        {row.letter}
                                                    </span>
                                                    <span className="sr-only">
                                                        {t(
                                                            `admin_roles.letter.${row.letter}`,
                                                        )}
                                                    </span>
                                                </Badge>
                                            ) : null}
                                        </span>
                                    </li>
                                );
                            })}
                    </ul>
                </section>
            ))}
        </div>
    );
}
