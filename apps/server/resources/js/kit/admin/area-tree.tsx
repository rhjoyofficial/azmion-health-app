// One level of the coverage tree of AD-34 (plan-WP-09 decisions 22 to 24): each area with its
// name in the page language, its code, Covered / Partly covered / Not covered, a link down to its
// children and a coverage switch. "Partly covered" is worked out here from the children counts
// the server sends; the stored flag is the truth only on an upazila (decision 22). The switches
// change nothing by themselves: the page collects them into one coverage save with a reason.
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Switch } from '@/kit/forms/switch';
import { useI18n } from '@/kit/i18n/i18n';
import type { AreaNodeProp } from '@/types/admin-pages';

export type Coverage = 'covered' | 'partly' | 'none';

export function coverageOf(node: AreaNodeProp): Coverage {
    if (node.childCount === 0) {
        return node.inCoverage ? 'covered' : 'none';
    }

    if (node.coveredChildCount === 0) {
        return 'none';
    }

    return node.coveredChildCount >= node.childCount ? 'covered' : 'partly';
}

const tones: Record<Coverage, BadgeTone> = {
    covered: 'success',
    partly: 'warning',
    none: 'neutral',
};

export function CoverageBadge({ coverage }: { coverage: Coverage }) {
    const { t } = useI18n();

    return (
        <Badge tone={tones[coverage]}>
            {t(`admin_areas.coverage.${coverage}`)}
        </Badge>
    );
}

export function AreaTree({
    nodes,
    pending,
    onToggle,
    actions,
    disabled = false,
}: {
    nodes: AreaNodeProp[];
    /** Switches changed on the page and not saved yet: area id -> new flag. */
    pending: Record<string, boolean>;
    onToggle: (node: AreaNodeProp, inCoverage: boolean) => void;
    /** Row buttons (edit, delete, history). */
    actions?: (node: AreaNodeProp) => ReactNode;
    disabled?: boolean;
}) {
    const { t, locale } = useI18n();
    const nameOf = (node: AreaNodeProp) =>
        locale === 'bn' ? node.nameBn : node.nameEn;

    return (
        <div className="overflow-x-auto rounded-lg border border-border-default bg-surface-card">
            <table className="w-full border-collapse text-left">
                <caption className="sr-only">{t('admin_areas.title')}</caption>
                <thead>
                    <tr className="border-b border-border-default text-label text-text-secondary">
                        <th scope="col" className="p-3">
                            {t('admin_areas.column.name')}
                        </th>
                        <th scope="col" className="p-3">
                            {t('admin_areas.column.code')}
                        </th>
                        <th scope="col" className="p-3">
                            {t('admin_areas.column.coverage')}
                        </th>
                        <th scope="col" className="p-3">
                            {t('admin_areas.column.switch')}
                        </th>
                        {actions ? (
                            <th scope="col" className="p-3">
                                <span className="sr-only">
                                    {t('admin_areas.column.actions')}
                                </span>
                            </th>
                        ) : null}
                    </tr>
                </thead>
                <tbody>
                    {nodes.map((node) => {
                        const name = nameOf(node);
                        const changed = node.id in pending;
                        const checked = pending[node.id] ?? node.inCoverage;

                        return (
                            <tr
                                key={node.id}
                                className="border-b border-border-default last:border-b-0"
                            >
                                <th
                                    scope="row"
                                    className="p-3 text-left font-normal"
                                >
                                    <span className="flex flex-col">
                                        {node.childrenUrl ? (
                                            <Link
                                                href={node.childrenUrl}
                                                aria-label={t(
                                                    'admin_areas.open',
                                                    { name },
                                                )}
                                                className="text-body-strong text-text-link underline-offset-4 hover:underline"
                                            >
                                                {name}
                                            </Link>
                                        ) : (
                                            <span className="text-body-strong text-text-primary">
                                                {name}
                                            </span>
                                        )}
                                        {node.childCount > 0 ? (
                                            <span className="text-small text-text-secondary">
                                                {t(
                                                    'admin_areas.covered_count',
                                                    {
                                                        covered:
                                                            node.coveredChildCount,
                                                        total: node.childCount,
                                                    },
                                                )}
                                            </span>
                                        ) : null}
                                    </span>
                                </th>
                                <td className="p-3 text-mono text-text-secondary">
                                    {node.code}
                                </td>
                                <td className="p-3">
                                    <CoverageBadge
                                        coverage={coverageOf(node)}
                                    />
                                </td>
                                <td className="p-3">
                                    <div className="flex flex-col gap-1">
                                        <Switch
                                            label={
                                                <span className="sr-only">
                                                    {name}
                                                </span>
                                            }
                                            checked={checked}
                                            disabled={disabled}
                                            onCheckedChange={(next) =>
                                                onToggle(node, next)
                                            }
                                        />
                                        {changed ? (
                                            <span className="text-small text-text-warning">
                                                {t('admin_areas.not_saved')}
                                            </span>
                                        ) : null}
                                    </div>
                                </td>
                                {actions ? (
                                    <td className="p-3">
                                        <div className="flex flex-wrap justify-end gap-2">
                                            {actions(node)}
                                        </div>
                                    </td>
                                ) : null}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
