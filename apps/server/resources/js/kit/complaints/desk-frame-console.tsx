// The desk of the complaints, and of the incidents, in the console, for a supervisor. A file of its own: a page of the admin panel must not carry the menu of the console.
import { Head } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BackLink } from './parts';
import type { DeskFrame } from './parts';

export function ConsoleDesk({
    title,
    description,
    actions,
    back,
    dialog,
    children,
    activeKey = 'shift-complaints',
}: ComponentProps<DeskFrame> & {
    activeKey?: 'shift-complaints' | 'incidents';
}) {
    return (
        <AuthWorkArea surface="console" title={title} activeKey={activeKey}>
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-6">
                {back === undefined ? null : <BackLink {...back} />}
                {description === undefined ? null : (
                    <p className="max-w-3xl text-body text-text-secondary">
                        {description}
                    </p>
                )}
                {actions}
                {children}
            </div>
            {dialog}
        </AuthWorkArea>
    );
}
