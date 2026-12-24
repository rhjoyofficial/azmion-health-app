// The id of a person on a staff page (plan-WP-08, the ids that staff forms ask for): plain text that
// one click marks whole, and a button that copies it and says so. An id is no health data and opens
// nothing by itself; every page that takes one checks the right of the staff member again.
import { Check, Copy } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';

const SAID_MS = 2000;

export function PersonId({ id, name }: { id: string; name: string }) {
    const { t } = useI18n();
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (!copied) {
            return;
        }

        const timer = window.setTimeout(() => setCopied(false), SAID_MS);

        return () => window.clearTimeout(timer);
    }, [copied]);

    return (
        <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-1">
            <span className="text-mono break-all text-text-primary select-all">
                {id}
            </span>
            <Button
                variant="ghost"
                size="sm"
                icon={copied ? Check : Copy}
                aria-label={t('accounts.admin.person_id.copy_of', { name })}
                onClick={() => {
                    void navigator.clipboard?.writeText(id).then(
                        () => setCopied(true),
                        // Copying can be switched off in the browser: the text can be marked.
                        () => undefined,
                    );
                }}
            >
                {copied ? t('auth.copied') : t('accounts.admin.person_id.copy')}
            </Button>
            <span role="status" className="sr-only">
                {copied ? t('auth.copied') : ''}
            </span>
        </span>
    );
}
