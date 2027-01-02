// CredentialRow (plan-WP-11 decisions 14 and 16, R9 H3, R13; group B; no Figma frame yet, built from the kit): one document
// of a doctor as a reviewer sees it, with its files.
//
// A file never opens by itself: the server writes down every opening with the name of the reader, so only a press opens
// one. It opens inside the page, a picture as a picture and a PDF in the PdfViewer. There is no link, no new tab and no
// download. When the review of the document is over the server gives no link, and the reader types a reason first.
import { ZoomIn, ZoomOut } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { requestJson } from '@/kit/admin/request-json';
import { PdfViewer } from '@/kit/content/pdf-viewer';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FileCheckNote } from '@/kit/feedback/file-check-note';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    CredentialStatus,
    ReviewCredential,
    ReviewFile,
    ReviewFileLinkAnswer,
} from '@/types/doctors-pages';

const TONE: Record<CredentialStatus, BadgeTone> = {
    pending: 'warning',
    verified: 'success',
    rejected: 'danger',
    expired: 'neutral',
    superseded: 'neutral',
};

/**
 * The most pages the setting `doctors.document_max_pages` can allow. The upload held the file to the value of that day;
 * a later, lower value must not hide a document that was taken in.
 */
const MAX_PAGES = 200;
const ZOOMS = [1, 1.5, 2, 3];

export function CredentialRow({
    credential,
    onRenew,
    children,
}: {
    credential: ReviewCredential;
    /** Asks the server for the page's documents again, once a link has lived its minutes or the scanner has looked; over with the answer. */
    onRenew: () => void | Promise<void>;
    /** What the reader can do with the document. */
    children?: ReactNode;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const name = credential.typeName[locale];
    // What was opened on this page: the server says it only with the next page.
    const [openedHere, setOpenedHere] = useState<number[]>([]);
    // A file the scanner stands in front of can be opened by nobody: `checks` says that, not the reminder to open it.
    const closed = credential.files.filter(
        (file, index) =>
            file.isOpened === false &&
            file.check === undefined &&
            !openedHere.includes(index),
    ).length;
    const checks = credential.files.flatMap((file) => file.check ?? []);
    const facts = [
        [t('doctors_admin.credential.number'), credential.number],
        [
            t('doctors_admin.credential.issued'),
            credential.issuedOn && format.date(credential.issuedOn),
        ],
        [
            t('doctors_admin.credential.expires'),
            credential.expiresOn && format.date(credential.expiresOn),
        ],
        [
            t('doctors_admin.credential.uploaded'),
            format.date(credential.uploadedAt),
        ],
    ].filter((fact): fact is [string, string] => Boolean(fact[1]));

    return (
        <article
            aria-label={name}
            className="flex flex-col gap-4 rounded-md border border-border-default p-4"
        >
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-body-strong text-text-primary">{name}</h3>
                <Badge tone={TONE[credential.status]}>
                    {t(`doctors_admin.credential.status.${credential.status}`)}
                </Badge>
                {credential.isRequired ? (
                    <Badge tone="neutral">
                        {t('doctors_admin.credential.required')}
                    </Badge>
                ) : null}
                {credential.isRenewal ? (
                    <Badge tone="info">
                        {t('doctors_admin.credential.renewal')}
                    </Badge>
                ) : null}
            </div>
            {credential.wasAccepted ? (
                <p className="text-body text-text-primary">
                    {t('doctors_admin.credential.again')}
                </p>
            ) : null}
            <dl className="flex flex-wrap gap-x-8 gap-y-3">
                {facts.map(([label, value]) => (
                    <div key={label} className="flex min-w-0 flex-col gap-1">
                        <dt className="text-small text-text-secondary">
                            {label}
                        </dt>
                        <dd className="text-body break-words text-text-primary">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
            {credential.numberMatch === null ? null : (
                <NumberMatch match={credential.numberMatch} />
            )}
            {credential.checkNote ? (
                <div className="flex flex-col gap-1">
                    <p className="text-small text-text-secondary">
                        {credential.status === 'rejected'
                            ? t('doctors_admin.credential.note.rejected')
                            : t('doctors_admin.credential.note.verified')}
                    </p>
                    <p className="text-body break-words whitespace-pre-line text-text-primary">
                        {credential.checkNote}
                    </p>
                </div>
            ) : null}
            {credential.files.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('doctors_admin.credential.no_file')}
                </p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {credential.files.map((file, index) => (
                        <li key={index}>
                            <FileOfDocument
                                file={file}
                                number={index + 1}
                                document={name}
                                onRenew={onRenew}
                                onOpened={() =>
                                    setOpenedHere((all) => [...all, index])
                                }
                            />
                        </li>
                    ))}
                </ul>
            )}
            {/* The server refuses to accept it too (DecideCredential). */}
            {children && checks.length > 0 ? (
                <p className="text-body-strong text-text-primary">
                    {checks.every((check) => check === 'waiting')
                        ? t('doctors_admin.file.not_yet_checked')
                        : t('doctors_admin.file.can_not_accept')}
                </p>
            ) : null}
            {/* A reminder beside the choice and no wall: a colleague may have looked at it together with the reader. */}
            {children && closed > 0 ? (
                <p className="text-body-strong text-text-primary">
                    {closed === credential.files.length
                        ? t('doctors_admin.file.not_opened')
                        : t('doctors_admin.file.not_all_opened')}
                </p>
            ) : null}
            {children}
        </article>
    );
}

/** How the number on the registration stands to the one the doctor claims, in words: colour alone says nothing. */
export function NumberMatch({
    match,
}: {
    match: NonNullable<ReviewCredential['numberMatch']>;
}) {
    const { t } = useI18n();

    return (
        <p
            className={
                match === 'other'
                    ? 'text-body-strong text-text-danger'
                    : 'text-body text-text-secondary'
            }
        >
            {t(`doctors_admin.match.${match}`)}
        </p>
    );
}

function FileOfDocument({
    file,
    number,
    document,
    onRenew,
    onOpened,
}: {
    file: ReviewFile;
    number: number;
    document: string;
    onRenew: () => void | Promise<void>;
    onOpened: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    // The address stays the one it was opened with: a page that comes back from a save brings a new link, and the open
    // document must not start again (and be written down again) for that.
    const [address, setAddress] = useState<string | null>(null);
    const [waitsForNew, setWaitsForNew] = useState(false);
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);

    if (waitsForNew && file.link !== null && file.link !== address) {
        setWaitsForNew(false);
        setAddress(file.link);
    }

    const kind =
        file.kind === 'picture'
            ? t('doctors_admin.file.picture', { number: format.number(number) })
            : file.pageCount === null
              ? t('doctors_admin.file.pdf')
              : t('doctors_admin.file.pdf.pages', {
                    count: file.pageCount,
                });
    const name = `${document}, ${kind}`;

    const open = () => {
        setRefusal(null);

        if (file.link !== null) {
            setAddress(file.link);
            onOpened();
        } else {
            setAsking(true);
        }
    };
    const again = () => {
        if (file.link === null) {
            setAsking(true);

            return;
        }

        setWaitsForNew(true);
        void onRenew();
    };
    const askWithReason = async (reason?: string) => {
        setBusy(true);
        const answer = await requestJson<ReviewFileLinkAnswer>(
            file.askLink ?? '',
            { body: { reason } },
        );
        setBusy(false);
        setAsking(false);

        if (answer.ok) {
            setAddress(answer.data.url);
            onOpened();
        } else {
            setRefusal(
                answer.errors.reason ??
                    answer.message ??
                    t('doctors_admin.file.refused'),
            );
        }
    };

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-3">
                <span className="text-body text-text-primary">{kind}</span>
                <span className="text-small text-text-secondary">
                    {t('doctors_admin.file.size', {
                        size: format.number(Math.ceil(file.sizeBytes / 1024)),
                    })}
                </span>
                {address === null ? (
                    file.link === null && file.askLink === null ? null : (
                        <Button
                            variant="secondary"
                            aria-label={t('doctors_admin.file.open.name', {
                                name,
                            })}
                            onClick={open}
                        >
                            {t('doctors_admin.file.open')}
                        </Button>
                    )
                ) : (
                    <Button
                        variant="secondary"
                        aria-label={t('doctors_admin.file.close.name', {
                            name,
                        })}
                        onClick={() => {
                            setAddress(null);
                            setWaitsForNew(false);
                        }}
                    >
                        {t('doctors_admin.file.close')}
                    </Button>
                )}
            </div>
            {file.check === undefined ? null : (
                <FileCheckNote
                    reader
                    check={file.check}
                    onAgain={async () => onRenew()}
                />
            )}
            {refusal === null ? null : (
                <p role="alert" className="text-body text-text-danger">
                    {refusal}
                </p>
            )}
            {address === null ? null : file.kind === 'pdf' ? (
                <PdfViewer
                    url={address}
                    label={document}
                    maxPages={MAX_PAGES}
                    onRenew={again}
                />
            ) : (
                <PictureOfDocument
                    key={address}
                    url={address}
                    name={name}
                    onRenew={again}
                />
            )}
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('doctors_admin.file.why.title')}
                description={t('doctors_admin.file.why.body')}
                confirmLabel={t('doctors_admin.file.open')}
                reasonRequired={{ minLength: 1, maxLength: 500 }}
                busy={busy}
                onConfirm={(reason) => void askWithReason(reason)}
            />
        </div>
    );
}

function PictureOfDocument({
    url,
    name,
    onRenew,
}: {
    url: string;
    name: string;
    onRenew: () => void;
}) {
    const { t } = useI18n();
    const [step, setStep] = useState(0);
    const [isLost, setIsLost] = useState(false);

    if (isLost) {
        return (
            <div className="flex flex-col items-center gap-4">
                <StateBlock
                    kind="error"
                    title={t('doctors_admin.file.failed.title')}
                    message={t('doctors_admin.file.failed.message')}
                />
                <Button variant="secondary" onClick={onRenew}>
                    {t('doctors_admin.file.again')}
                </Button>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-2">
            <div className="flex gap-1">
                <IconButton
                    icon={ZoomOut}
                    label={t('doctors_admin.file.smaller')}
                    disabled={step === 0}
                    onClick={() => setStep(step - 1)}
                />
                <IconButton
                    icon={ZoomIn}
                    label={t('doctors_admin.file.larger')}
                    disabled={step === ZOOMS.length - 1}
                    onClick={() => setStep(step + 1)}
                />
            </div>
            {/* It scrolls, so the keyboard must reach it (WCAG 2.1.1). */}
            <section
                aria-label={t('doctors_admin.file.region', { name })}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex
                tabIndex={0}
                className="max-h-[75vh] overflow-auto rounded-md border border-border-default bg-surface-sunken p-2"
            >
                <img
                    src={url}
                    alt={name}
                    referrerPolicy="no-referrer"
                    onError={() => setIsLost(true)}
                    className="mx-auto max-w-none"
                    style={{ width: `${ZOOMS[step]! * 100}%` }}
                />
            </section>
        </div>
    );
}
