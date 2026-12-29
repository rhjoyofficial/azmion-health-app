// Under every health text (plan-WP-10 decision 22, Figma WB-08): the note of the setting
// `site.health_note_text` and the emergency line, in one red box.
import { Siren } from 'lucide-react';
import { EMERGENCY_TEL } from '@/kit/feedback/emergency-number';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';

export function HealthNote({ note }: { note: string }) {
    const { t } = useI18n();

    return (
        <aside
            aria-label={t('site.post.note_label')}
            className="flex items-start gap-3 rounded-md bg-surface-danger-subtle p-4 text-body text-text-danger"
        >
            <Icon icon={Siren} className="mt-2.5" />
            <div className="flex min-w-0 flex-wrap items-center gap-x-3">
                <p className="content-center break-words sm:min-h-touch">
                    {note}
                </p>
                <a
                    href={EMERGENCY_TEL}
                    className="inline-flex min-h-touch items-center text-body-strong underline underline-offset-4"
                >
                    {t('nav.footer.emergency')}
                </a>
            </div>
        </aside>
    );
}
