// The question before a share (plan-WP-18 decision 39, CR-29): who, which papers, until when. A paper that this
// doctor can read until later keeps the later end, so the question names the real end of every paper;
// when it is so for all of them, nothing is asked, and the way leads to where a share is stopped.
import { Link, router } from '@inertiajs/react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    DoctorReadsRow,
    ShareableDoctorRow,
    ShareableItemRow,
} from '@/types/vault-pages';
import { useMoment } from './moment';
import { usePaperLine } from './paper';

/** An end as it is printed: seconds are no later end to anybody who reads it. */
const minuteOf = (moment: string | Date) =>
    Math.floor(new Date(moment).getTime() / 60_000);

/** The chosen papers: those that get the new end, and those that keep a later one, by that end, the soonest first. */
function byRealEnd(
    papers: ShareableItemRow[],
    reads: DoctorReadsRow[],
    endsAt: Date,
) {
    const kept = new Map<number, ShareableItemRow[]>();
    const given = papers.filter((paper) => {
        const now = reads.find(({ itemId }) => itemId === paper.id);

        if (!now || minuteOf(now.endsAt) <= minuteOf(endsAt)) {
            return true;
        }

        const minute = minuteOf(now.endsAt);
        kept.set(minute, [...(kept.get(minute) ?? []), paper]);

        return false;
    });

    return { given, kept: [...kept].sort(([a], [b]) => a - b) };
}

function Papers({ papers }: { papers: ShareableItemRow[] }) {
    const { t } = useI18n();
    const paperLine = usePaperLine();

    return (
        <ul
            aria-label={t('vault_pages.shares.papers')}
            className="flex list-disc flex-col gap-1 pl-6 text-left text-body text-text-primary"
        >
            {papers.map((paper) => (
                <li key={paper.id} className="break-words">
                    {`${paper.title} (${paperLine(paper)})`}
                </li>
            ))}
        </ul>
    );
}

export function ShareQuestion({
    doctor,
    papers,
    reads,
    endsAt,
    sharesUrl,
    busy,
    onClose,
    onShare,
}: {
    doctor: ShareableDoctorRow;
    papers: ShareableItemRow[];
    /** What this doctor can read now, as the server has just said. */
    reads: DoctorReadsRow[];
    /** The end that was chosen. */
    endsAt: Date;
    /** My shares, where a share is stopped. */
    sharesUrl: string;
    busy: boolean;
    onClose: () => void;
    onShare: () => void;
}) {
    const { t } = useI18n();
    const moment = useMoment();
    const { given, kept } = byRealEnd(papers, reads, endsAt);
    const isNew = given.length > 0;

    return (
        <ConfirmDialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            title={t(
                isNew
                    ? 'vault_pages.share.confirm_title'
                    : 'vault_pages.share.nothing_title',
            )}
            description={
                isNew
                    ? t('vault_pages.share.confirm_body', {
                          doctor: doctor.name,
                          number: doctor.bmdcNumber,
                          date: moment(endsAt),
                      })
                    : t('vault_pages.share.nothing_body')
            }
            confirmLabel={t(
                isNew
                    ? 'vault_pages.share.confirm'
                    : 'vault_pages.share.open_shares',
            )}
            cancelLabel={t('vault_pages.share.cancel')}
            busy={busy}
            onConfirm={isNew ? onShare : () => router.visit(sharesUrl)}
        >
            {isNew ? <Papers papers={given} /> : null}
            {kept.map(([minute, same]) => (
                <div key={minute} className="flex flex-col gap-1">
                    <p>
                        {t('vault_pages.share.reads', {
                            doctor: doctor.name,
                            count: same.length,
                            date: moment(new Date(minute * 60_000)),
                        })}
                    </p>
                    <Papers papers={same} />
                </div>
            ))}
            {kept.length > 0 ? (
                <p>
                    {t('vault_pages.share.reads_stays')}{' '}
                    {isNew ? (
                        <Link
                            href={sharesUrl}
                            className="inline-flex min-h-touch items-center text-body-strong text-text-link underline underline-offset-4"
                        >
                            {t('vault_pages.share.open_shares')}
                        </Link>
                    ) : null}
                </p>
            ) : null}
            <LimitLine sending={busy} />
        </ConfirmDialog>
    );
}
