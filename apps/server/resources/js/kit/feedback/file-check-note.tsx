// A file that somebody sent is handed out only after the virus scanner found it clean (plan-WP-25 decision 25). Until then this stands
// where its link would be: it is being checked, it was refused, or it could not be checked to the end. Plain words and no fright, and what to do. It never asks
// the server by itself on a clock (every request counts as activity, see vault/parts/fresh-links): the person presses "Look again".
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { Alert } from './alert';

export type FileCheck = 'waiting' | 'refused' | 'unchecked';

export type FileCheckNoteProps = {
    check: FileCheck;
    /** Who reads it: whoever sent the file can send it again, a reader can only ask for it. */
    reader?: boolean;
    /** A recording is made again, a paper is photographed again. */
    recording?: boolean;
    /** Asks the server how the file stands now; over when the answer is there. */
    onAgain: () => Promise<unknown>;
};

export function FileCheckNote({
    check,
    reader = false,
    recording = false,
    onAgain,
}: FileCheckNoteProps) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [looked, setLooked] = useState(false);

    if (check !== 'waiting') {
        const what = reader
            ? 'reader'
            : recording
              ? 'own_recording'
              : 'own_file';

        return (
            <Alert
                tone="warning"
                title={t(`common.file_check.${check}`)}
                className="w-full"
            >
                {t(`common.file_check.${check}.${what}`)}
            </Alert>
        );
    }

    const again = async () => {
        setBusy(true);
        setLooked(false);

        try {
            await onAgain();
        } finally {
            setBusy(false);
            setLooked(true);
        }
    };

    return (
        <div className="flex w-full flex-col items-start gap-3">
            <Alert
                tone="info"
                title={t('common.file_check.waiting')}
                className="w-full"
            >
                {t('common.file_check.waiting.hint')}
            </Alert>
            <Button
                variant="secondary"
                loading={busy}
                onClick={() => void again()}
            >
                {t('common.file_check.again')}
            </Button>
            <p role="status" className="text-body text-text-secondary">
                {looked ? t('common.file_check.still') : null}
            </p>
        </div>
    );
}
