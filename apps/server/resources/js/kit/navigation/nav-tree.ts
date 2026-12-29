// The typed menu tree of the sidebar (plan-WP-06 decision 23, CR-15): group > item > sub-item.
// Hiding a node the user may not open is display only; the server authorises every route.
import type { LucideIcon } from 'lucide-react';

export type NavNode = {
    /** Unique in the whole tree; also the key of the folded-groups memory. */
    key: string;
    /** A translation key (`nav.*`), never literal words. */
    labelKey: string;
    /** Level 1 only (group or top link); shown in the rail. */
    icon?: LucideIcon;
    /** A leaf opens a page; a node with children folds and opens instead. */
    href?: string;
    /** Shown only when `auth.permissions` holds this name (AD-03 role filter). */
    permission?: string;
    /**
     * Shown only when `auth.permissions` holds ANY ONE of these names (the admin registry,
     * `admin-nav.ts`). An empty list shows to nobody: no key never means everyone.
     */
    permissions?: readonly string[];
    /** A small number pill (waiting items). */
    count?: number;
    children?: NavNode[];
};

/** How much waits behind a node: the number of an item, or the sum of what a group holds. */
export function waitingIn(
    node: NavNode,
    counts: Readonly<Record<string, number>>,
): number {
    return node.children
        ? node.children.reduce(
              (sum, child) => sum + waitingIn(child, counts),
              0,
          )
        : (node.count ?? counts[node.key] ?? 0);
}

/** Nodes the user may open: a node without the permission goes, so does a parent left empty. */
export function visibleNodes(
    nodes: readonly NavNode[],
    permissions: readonly string[],
): NavNode[] {
    return nodes.flatMap((node) => {
        if (node.permission && !permissions.includes(node.permission)) {
            return [];
        }

        if (
            node.permissions &&
            !node.permissions.some((name) => permissions.includes(name))
        ) {
            return [];
        }

        if (!node.children) {
            return [node];
        }

        const children = visibleNodes(node.children, permissions);

        if (children.length === 0) {
            return node.href ? [{ ...node, children: undefined }] : [];
        }

        return [{ ...node, children }];
    });
}

function pathOf(href: string): string {
    const path = new URL(href, 'http://dorodi.local').pathname;

    return path.length > 1 ? path.replace(/\/$/, '') : path;
}

function findPath(
    nodes: readonly NavNode[],
    matches: (node: NavNode) => boolean,
): string[] {
    for (const node of nodes) {
        if (matches(node)) {
            return [node.key];
        }

        const below = node.children ? findPath(node.children, matches) : [];

        if (below.length > 0) {
            return [node.key, ...below];
        }
    }

    return [];
}

function leaves(nodes: readonly NavNode[]): NavNode[] {
    return nodes.flatMap((node) =>
        node.children ? leaves(node.children) : node.href ? [node] : [],
    );
}

/**
 * Keys from the group down to the active item. `activeKey` wins (`null`: no item is active);
 * otherwise the item whose link equals the page path, else the longest link the path starts with
 * (a detail page under a list).
 */
export function activePath(
    nodes: readonly NavNode[],
    url: string,
    activeKey?: string | null,
): string[] {
    if (activeKey === null) {
        return [];
    }

    if (activeKey) {
        return findPath(nodes, (node) => node.key === activeKey);
    }

    const current = pathOf(url);
    const exact = findPath(
        nodes,
        (node) =>
            !node.children && !!node.href && pathOf(node.href) === current,
    );

    if (exact.length > 0) {
        return exact;
    }

    const parent = leaves(nodes)
        .filter((node) => {
            const path = pathOf(node.href ?? '');

            return path !== '/' && current.startsWith(`${path}/`);
        })
        .sort(
            (a, b) => pathOf(b.href ?? '').length - pathOf(a.href ?? '').length,
        )[0];

    return parent ? findPath(nodes, (node) => node.key === parent.key) : [];
}
