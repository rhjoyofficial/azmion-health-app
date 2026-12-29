// Small shared parts of the review forms (plan-WP-11, group B).
import { usePage } from '@inertiajs/react';
import type { ActionMethod } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

/** The messages of a refused save that belong to no field on the page. */
export function RestOfErrors({
    errors,
    shown = [],
    title,
}: {
    errors: Record<string, string>;
    /** The fields that show their own message. */
    shown?: readonly string[];
    title?: string;
}) {
    const { t } = useI18n();
    const rest = Object.entries(errors).filter(
        ([field, message]) =>
            message !== '' && field !== 'stale_write' && !shown.includes(field),
    );

    return rest.length === 0 ? null : (
        <Alert
            tone="danger"
            title={title ?? t('doctors_admin.status.failed')}
            announce
        >
            {[...new Set(rest.map(([, message]) => message))].map((message) => (
                <p key={message}>{message}</p>
            ))}
        </Alert>
    );
}

/**
 * A save refused because the record changed while it was open: the page is already the new one. Nothing was saved, and what
 * was judged before must be looked at again.
 */
export function ChangedMeanwhile() {
    const { t } = useI18n();
    const { errors } = usePage().props as { errors?: Record<string, string> };

    return errors?.stale_write === undefined ? null : (
        <Alert tone="danger" title={t('doctors_admin.stale.title')} announce>
            {t('doctors_admin.stale.body')}
        </Alert>
    );
}

/**
 * PATCH through `useAdminRun`: `sendAction` hands the method to Inertia as it is, only its type leaves this one out.
 * The type is the shared kit's; once it names PATCH this constant is a plain string.
 */
export const PATCH = 'patch' as ActionMethod;
