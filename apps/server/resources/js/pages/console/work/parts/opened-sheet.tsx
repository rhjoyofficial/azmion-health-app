// One opened paper beside the call: the server writes the opening down and gives links that live a few minutes. A page whose link ran
// out asks for the paper again.
import { useRef } from 'react';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { WordsView } from '@/kit/rx/words-view';
import { PagesPane } from '@/pages/console/shared-records/parts/viewer';
import type {
    WorkOpenedPaper,
    WorkOpenedPrescription,
} from '@/types/work-pages';
import { useAsked } from './use-asked';

export type Opened = {
    is: 'prescription' | 'paper';
    title: string;
    url: string;
};

export function OpenedSheet({
    opened,
    onClose,
}: {
    opened: Opened | null;
    onClose: () => void;
}) {
    return (
        <Sheet
            open={opened !== null}
            onOpenChange={(isOpen) => (isOpen ? undefined : onClose())}
            title={opened?.title ?? ''}
            className="md:w-[min(48rem,90vw)]"
        >
            <div className="px-4">
                {opened === null ? null : (
                    <Paper key={opened.url} opened={opened} />
                )}
            </div>
        </Sheet>
    );
}

function Paper({ opened }: { opened: Opened }) {
    const { t } = useI18n();
    const {
        answer: paper,
        hasFailed,
        isBusy,
        again,
    } = useAsked<WorkOpenedPaper | WorkOpenedPrescription>(opened.url);
    const frames = useRef(new Map<number, HTMLElement>());

    if (paper === null) {
        return hasFailed ? (
            <StateBlock
                kind="error"
                title={t('work_page.patient.paper_failed')}
                onRetry={again}
                retrying={isBusy}
            />
        ) : (
            <StateBlock kind="loading" title={t('work_page.patient.opening')} />
        );
    }

    return 'words' in paper ? (
        <WordsView words={paper.words} />
    ) : paper.pages.length === 0 ? (
        <p className="text-body text-text-secondary">
            {t('work_page.patient.no_pages')}
        </p>
    ) : (
        <PagesPane
            title={paper.title}
            pages={paper.pages}
            size={100}
            frames={frames}
            failed={hasFailed}
            busy={isBusy}
            onAsk={again}
        />
    );
}
