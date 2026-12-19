// The problems of a refused import (plan-WP-09 decision 20): the summary under `file`, then one
// line per refused file line, "Line {n}: {problem}", in line order (group C keys them
// `line.<n>`, departure C-11). Nothing was written; the page shows this above the entries.
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

const LINE = /^line\.(\d+)$/;

export function ImportErrors({ errors }: { errors: Record<string, string> }) {
    const { t } = useI18n();
    const lines = Object.entries(errors)
        .flatMap(([key, problem]) => {
            const match = LINE.exec(key);

            return match ? [{ n: Number(match[1]), problem }] : [];
        })
        .sort((a, b) => a.n - b.n);
    const summary = errors.file;

    if (!summary && lines.length === 0) {
        return null;
    }

    return (
        <Alert
            tone="danger"
            title={t('admin_rules.import.errors_title')}
            announce
        >
            {summary ? <p>{summary}</p> : null}
            {lines.length > 0 ? (
                <ul className="flex list-disc flex-col gap-1 pl-5">
                    {lines.map((line) => (
                        <li key={line.n}>
                            {t('admin_rules.import.line', {
                                n: line.n,
                                problem: line.problem,
                            })}
                        </li>
                    ))}
                </ul>
            ) : null}
        </Alert>
    );
}
