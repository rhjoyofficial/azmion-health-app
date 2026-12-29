// What the pages of complaints share: a state in words with a colour, a labelled value, and what a frame of the desk takes.
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import type { ComplaintState, OwnComplaintState } from '@/types/complaint-pages';

const OWN_TONES: Record<OwnComplaintState, BadgeTone> = {
    received: 'warning',
    in_review: 'info',
    closed: 'success',
};

const TONES: Record<ComplaintState, BadgeTone> = {
    open: 'warning',
    acknowledged: 'info',
    investigating: 'info',
    escalated: 'danger',
    resolved: 'success',
    closed: 'neutral',
};

export function OwnState({ state }: { state: OwnComplaintState }) {
    const { t } = useI18n();

    return (
        <Badge tone={OWN_TONES[state]}>{t(`complaints.state.${state}`)}</Badge>
    );
}

export function DeskState({ state }: { state: ComplaintState }) {
    const { t } = useI18n();

    return (
        <Badge tone={TONES[state]}>{t(`complaints_desk.state.${state}`)}</Badge>
    );
}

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
