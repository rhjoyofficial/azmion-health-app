// What stands in a report after a consult, the same for both sides (plan-WP-17 decision 39): the papers and the notes.
import { Link } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxReport } from '@/types/prescriptions-report';

export function ReportPapers({ papers }: { papers: RxReport['papers'] }) {
    const { t } = useI18n();

    return papers.length === 0 ? (
        <p className="text-body text-text-secondary">
            {t('rx_report.sent_papers_none')}
        </p>
    ) : (
        <ul className="flex flex-col gap-2">
            {papers.map((paper) => (
                <li key={paper.url}>
                    <Link
                        href={paper.url}
                        className="inline-flex min-h-11 items-center gap-2 text-body-strong wrap-anywhere text-text-link underline"
                    >
                        <FileText
                            aria-hidden="true"
                            className="size-5 shrink-0"
                        />
                        {paper.title}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

export function ReportNotes({ notes }: { notes: RxReport['notes'] }) {
    return (
        <ul className="flex flex-col gap-3">
            {notes.map((note, index) => (
                <li
                    key={index}
                    className="text-body wrap-anywhere whitespace-pre-line text-text-primary"
                >
                    {note.text}
                </li>
            ))}
        </ul>
    );
}
