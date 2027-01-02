// The documents of a doctor as the OWNER sees them (plan-WP-11 decisions 14, 15, 16; DC-02, DC-03,
// DC-26): what was sent, what a reviewer decided, and the files behind their signed links. A PDF opens
// for a short time after the upload; after that the page says that only reviewers can open it.
import { router } from '@inertiajs/react';
import { ExternalLink, FileText, Image, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { StatusBadge } from '@/kit/display/status-badge';
import type { StatusStyle } from '@/kit/display/status-badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FileCheckNote } from '@/kit/feedback/file-check-note';
import { formatBytes } from '@/kit/forms/parse';
import { formatDate, formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type {
    CredentialStatus,
    OwnCredential,
    OwnDocumentFile,
} from '@/types/doctors-pages';
import { useName } from './own-parts';

const tones: Record<CredentialStatus, StatusStyle['tone']> = {
    pending: 'warning',
    verified: 'success',
    rejected: 'danger',
    expired: 'danger',
    superseded: 'neutral',
};

function OwnFile({ file, index }: { file: OwnDocumentFile; index: number }) {
    const { t, digits, grouping } = useI18n();
    const isPdf = file.kind === 'pdf';
    const name = isPdf
        ? (file.name ?? t('doctors.document.pdf'))
        : t('doctors.document.picture', { n: index + 1 });
    const facts = [
        file.pageCount === null
            ? null
            : t('doctors.document.pages', { count: file.pageCount }),
        formatBytes(file.sizeBytes, digits),
    ].filter(Boolean);

    return (
        <li className="flex items-start gap-3 py-2">
            <Icon icon={isPdf ? FileText : Image} tone="primary" />
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                {file.link ? (
                    <a
                        href={file.link}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex min-h-touch items-center gap-1.5 text-body text-text-link underline sm:min-h-0"
                    >
                        <span className="min-w-0 break-words">{name}</span>
                        <Icon icon={ExternalLink} size="sm" />
                        <span className="sr-only">
                            {t('doctors.document.new_tab')}
                        </span>
                    </a>
                ) : (
                    <span className="text-body break-words text-text-primary">
                        {name}
                    </span>
                )}
                <span className="text-caption-regular text-text-secondary">
                    {facts.join(' · ')}
                </span>
                {file.check === undefined ? null : (
                    <FileCheckNote
                        check={file.check}
                        onAgain={() =>
                            new Promise<void>((over) => {
                                router.reload({ onFinish: () => over() });
                            })
                        }
                    />
                )}
                {isPdf && file.check === undefined ? (
                    <span className="text-caption-regular text-text-secondary">
                        {file.link && file.openUntil
                            ? t('doctors.document.open_until', {
                                  time: formatDateTime(file.openUntil, {
                                      digits,
                                      grouping,
                                  }),
                              })
                            : t('doctors.document.closed')}
                    </span>
                ) : null}
            </div>
        </li>
    );
}

export function OwnCredentials<T extends OwnCredential>({
    credentials,
    isOver = false,
    children,
}: {
    credentials: T[];
    /** The application is over: what nobody checked does not wait for a review any more. */
    isOver?: boolean;
    /** What a page adds below one document: the next photo, a renewal. */
    children?: (credential: T) => ReactNode;
}) {
    const { t, digits, grouping } = useI18n();
    const nameOf = useName();
    const [removing, setRemoving] = useState<T | null>(null);
    const [busy, setBusy] = useState(false);
    const day = (iso: string) => formatDate(iso, { digits, grouping });
    const statusMap = Object.fromEntries(
        (Object.keys(tones) as CredentialStatus[]).map((status) => [
            status,
            {
                tone: tones[status],
                label: t(`doctors.document.status.${status}`),
            },
        ]),
    );

    if (isOver) {
        statusMap.pending = {
            tone: 'neutral',
            label: t('doctors.document.status.not_checked'),
        };
    }

    if (credentials.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('doctors.document.none')}
            </p>
        );
    }

    return (
        <>
            <ul className="flex flex-col gap-4">
                {credentials.map((credential) => {
                    const facts = [
                        credential.number
                            ? t('doctors.document.number_is', {
                                  number: credential.number,
                              })
                            : null,
                        credential.issuedOn
                            ? t('doctors.document.issued', {
                                  date: day(credential.issuedOn),
                              })
                            : null,
                        credential.expiresOn
                            ? t('doctors.document.expires', {
                                  date: day(credential.expiresOn),
                              })
                            : null,
                    ].filter(Boolean);

                    return (
                        <li
                            key={credential.id}
                            className="flex flex-col gap-3 rounded-md border border-border-default p-4"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <h3 className="text-body-strong text-text-primary">
                                    {nameOf(credential.typeName)}
                                </h3>
                                <StatusBadge
                                    status={credential.status}
                                    map={statusMap}
                                />
                            </div>
                            {facts.length > 0 ? (
                                <p className="text-caption-regular text-text-secondary">
                                    {facts.join(' · ')}
                                </p>
                            ) : null}
                            {credential.refusedReason ? (
                                <Alert
                                    tone="danger"
                                    title={t('doctors.document.refused')}
                                >
                                    {credential.refusedReason}
                                </Alert>
                            ) : null}
                            <ul className="flex flex-col divide-y divide-border-default">
                                {credential.files.map((file, index) => (
                                    <OwnFile
                                        key={index}
                                        file={file}
                                        index={index}
                                    />
                                ))}
                            </ul>
                            {children?.(credential)}
                            {credential.removeUrl ? (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    icon={Trash2}
                                    className="self-start"
                                    aria-label={t(
                                        'doctors.document.remove_named',
                                        { name: nameOf(credential.typeName) },
                                    )}
                                    onClick={() => setRemoving(credential)}
                                >
                                    {t('doctors.document.remove')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setRemoving(null);
                    }
                }}
                tone="danger"
                title={t('doctors.document.remove_title')}
                description={
                    removing
                        ? t('doctors.document.remove_text', {
                              name: nameOf(removing.typeName),
                          })
                        : undefined
                }
                confirmLabel={t('doctors.document.remove')}
                busy={busy}
                onConfirm={() => {
                    if (removing?.removeUrl) {
                        router.delete(removing.removeUrl, {
                            preserveScroll: true,
                            preserveState: true,
                            onStart: () => setBusy(true),
                            // Not when it finishes: without an answer nobody knows whether it is gone.
                            onSuccess: () => setRemoving(null),
                            onError: () => setRemoving(null),
                            onFinish: () => setBusy(false),
                        });
                    }
                }}
            />
        </>
    );
}

/** A document of photos that still waits and has room for one more. */
export function takesNextPicture(
    credential: OwnCredential,
    maxPictures: number,
): boolean {
    return (
        credential.status === 'pending' &&
        credential.files.length < maxPictures &&
        credential.files.every((file) => file.kind === 'picture')
    );
}
