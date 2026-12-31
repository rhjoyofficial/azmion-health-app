// A short list of names with their values.
import type { ReactNode } from 'react';

export function Facts({ children }: { children: ReactNode }) {
    return <dl className="grid gap-3 sm:grid-cols-2">{children}</dl>;
}

export function Fact({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div>
            <dt className="text-caption text-text-secondary">{label}</dt>
            <dd className="text-body wrap-anywhere text-text-primary">
                {children}
            </dd>
        </div>
    );
}
