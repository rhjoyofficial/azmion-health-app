// The mark over every text an AI wrote (plan-WP-20 decision 5): violet, with the word, and with the practice
// AI the sentence that its text is made up. Nobody may take a practice line for something a patient said.
import { Sparkles } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';

export function AiMark({ isPractice }: { isPractice: boolean }) {
    const { t } = useI18n();

    return (
        <span className="flex flex-wrap items-center gap-2">
            <Badge tone="ai" icon={Sparkles}>
                {t('ai.label')}
            </Badge>
            {isPractice ? (
                <Badge tone="sample">{t('ai.practice')}</Badge>
            ) : null}
        </span>
    );
}
