// What the pages of complaints share: a labelled value, the way back, and what a frame of the desk takes. No words stand here: a patient
// does not load those of the desk.
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';

export function Fact({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col">
            <dt className="text-caption-regular text-text-secondary">
                {label}
            </dt>
            <dd className="break-words">{children}</dd>
        </div>
    );
}

/** The same desk stands in two frames: desk-frame-admin.tsx, and desk-frame-console.tsx for a supervisor, whose login is the one of a doctor. */
export type DeskFrame = ComponentType<{
    title: string;
    description?: string;
    actions?: ReactNode;
    back?: { href: string; label: string };
    dialog?: ReactNode;
    children: ReactNode;
}>;

export function BackLink({ href, label }: { href: string; label: string }) {
    return (
        <Link
            href={href}
            className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
        >
            <Icon icon={ArrowLeft} size="sm" />
            {label}
        </Link>
    );
}
