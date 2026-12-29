// What the pages of complaints share: a state in words with a colour, a labelled value, and the frame of our own people.
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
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

export type DeskFrame = 'admin' | 'console';

/** The same desk in two places: the admin panel, and the console for a supervisor, whose login is the one of a doctor. */
export function DeskPage({
    frame,
    title,
    description,
    actions,
    back,
    dialog,
    children,
}: {
    frame: DeskFrame;
    title: string;
    description?: string;
    actions?: ReactNode;
    back?: { href: string; label: string };
    dialog?: ReactNode;
    children: ReactNode;
}) {
    if (frame === 'admin') {
        return (
            <AdminPage
                title={title}
                description={description}
                actions={actions}
                back={back}
                dialog={dialog}
                activeKey="complaints"
            >
                {children}
            </AdminPage>
        );
    }

    return (
        <AuthWorkArea
            surface="console"
            title={title}
            activeKey="shift-complaints"
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-6">
                {back === undefined ? null : <BackLink {...back} />}
                {description === undefined ? null : (
                    <p className="max-w-3xl text-body text-text-secondary">
                        {description}
                    </p>
                )}
                {children}
            </div>
            {dialog}
        </AuthWorkArea>
    );
}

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
