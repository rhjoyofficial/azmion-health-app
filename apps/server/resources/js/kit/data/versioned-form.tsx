// The words for a form that stands on an older version of its record; the rule itself is in use-versioned-form.ts,
// which a page of the patient takes alone: the words here belong to the staff (kit/i18n/surfaces.ts).
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export { useVersionedForm } from './use-versioned-form';
export type { Versioned, VersionedForm } from './use-versioned-form';

/** The words for an outdated form, with the way out. */
export function ChangedElsewhere({
    title,
    onReload,
    className,
}: {
    /** The first line; the general sentence when none is given. */
    title?: string;
    onReload: () => void;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <Alert
            tone="warning"
            title={title ?? t('admin_common.changed_elsewhere.title')}
            announce
            className={className}
        >
            <div className="flex flex-col items-start gap-2">
                {t('admin_common.changed_elsewhere.body')}
                <Button variant="secondary" size="sm" onClick={onReload}>
                    {t('admin_common.changed_elsewhere.reload')}
                </Button>
            </div>
        </Alert>
    );
}
