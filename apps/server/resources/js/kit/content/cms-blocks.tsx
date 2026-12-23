// The CMS renderer as the admin shows it (plan-WP-09 decision 39): content-blocks.tsx with the admin's
// words for a picture that was taken back. The public website uses content-blocks.tsx with its own.
import { useI18n } from '@/kit/i18n/i18n';
import type { CmsBlock } from '@/types/admin-pages';
import { ContentBlocks } from './content-blocks';

export function CmsBlocks({
    blocks,
    className,
}: {
    blocks: CmsBlock[];
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <ContentBlocks
            blocks={blocks}
            goneText={t('admin_cms.image.gone')}
            className={className}
        />
    );
}
