// One opened paper beside the call: the server writes the opening down and gives links that live a few minutes. A page whose link ran
// out asks for the paper again.
import { useCallback, useEffect, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { WordsView } from '@/kit/rx/words-view';
import { PagesPane } from '@/pages/console/shared-records/parts/viewer';
import type {
    WorkOpenedPaper,
    WorkOpenedPrescription,
} from '@/types/work-pages';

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
            {opened === null ? null : (
                <Paper key={opened.url} opened={opened} />
            )}
        </Sheet>
    );
}

function Paper({ opened }: { opened: Opened }) {
    const { t } = useI18n();
    const [paper, setPaper] = useState<
        WorkOpenedPaper | WorkOpenedPrescription | null
    >(null);
    const [hasFailed, setFailed] = useState(false);
    const [isBusy, setBusy] = useState(true);
    const frames = useRef(new Map<number, HTMLElement>());
    const isGone = useRef(false);

    const load = useCallback(async () => {
        const answer = await requestJson<
            WorkOpenedPaper | WorkOpenedPrescription
        >(opened.url, { method: 'GET' });

        if (isGone.current) {
            return;
        }

        setBusy(false);
        setFailed(!answer.ok);

        if (answer.ok) {
            setPaper(answer.data);
        } else if (answer.status === 404 || answer.status === 403) {
            // It is hidden or gone now: nothing of it stays.
            setPaper(null);
        }
    }, [opened.url]);

    useEffect(() => {
        isGone.current = false;
        void load();

        return () => {
            isGone.current = true;
        };
    }, [load]);

    const again = () => {
        setBusy(true);
        void load();
    };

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
