// "Saved at 14:05", "Not saved since 14:02" (plan-WP-17 decisions 2 and 3). It stays in sight: a doctor who writes for ten minutes
// without a line must see it before the window is closed.
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import type { RxInput, RxSaved, RxSaveState } from './use-rx-draft';

export function SaveBar({
    state,
    saved,
    input,
    onTry,
    onLoadAgain,
}: {
    state: RxSaveState;
    saved: RxSaved | null;
    input: RxInput;
    onTry: () => void;
    onLoadAgain: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();

    if (state.is === 'saved' || state.is === 'waiting') {
        return (
            <p role="status" className="text-label text-text-secondary">
                {state.is === 'waiting'
                    ? t('rx_page.save.waiting')
                    : saved === null
                      ? t('rx_page.save.nothing')
                      : t('rx_page.save.saved', {
                            time: format.moment(saved.savedAt),
                        })}
            </p>
        );
    }

    if (state.is === 'unsaved') {
        return (
            <Alert
                tone="warning"
                announce
                title={t('rx_page.save.unsaved', {
                    time: format.moment(state.since),
                })}
            >
                <div className="flex flex-col items-start gap-3">
                    <p>{t('rx_page.save.unsaved_hint')}</p>
                    <Button variant="secondary" onClick={onTry}>
                        {t('rx_page.save.try')}
                    </Button>
                </div>
            </Alert>
        );
    }

    if (state.is === 'wrong') {
        return (
            <Alert tone="danger" announce title={t('rx_page.save.wrong')}>
                <ul className="flex list-disc flex-col gap-1 pl-5">
                    {Object.entries(state.errors).map(([field, words]) => (
                        <li key={field}>
                            {placeOf(field, t)}
                            {words}
                        </li>
                    ))}
                </ul>
            </Alert>
        );
    }

    return (
        <Alert
            tone="danger"
            announce
            title={
                state.is === 'stale'
                    ? t('rx_page.save.stale')
                    : (state.words ?? t('rx_page.save.refused'))
            }
        >
            <div className="flex flex-col items-start gap-3">
                <p>{t('rx_page.save.copy')}</p>
                <TypedWords input={input} />
                <Button variant="secondary" onClick={onLoadAgain}>
                    {t('rx_page.save.load')}
                </Button>
            </div>
        </Alert>
    );
}

/** "Medicine 2: ", for a field of a line. */
function placeOf(field: string, t: ReturnType<typeof useI18n>['t']): string {
    const [, index] = /^lines\.(\d+)\./.exec(field) ?? [];

    return index === undefined
        ? ''
        : `${t('rx_page.lines.number', { n: Number(index) + 1 })}: `;
}

/** What was typed here, as text that can be copied. */
function TypedWords({ input }: { input: RxInput }) {
    const { locale } = useI18n();
    const words = [
        input.diagnosis,
        ...input.lines.map((line) =>
            [line.name, line.strength, line.sentence?.[locale], line.ownWords]
                .filter(Boolean)
                .join(', '),
        ),
        ...input.tests.map((test) =>
            [test.name, test.note].filter(Boolean).join(', '),
        ),
        input.adviceBn,
        input.adviceEn,
    ].filter((line) => line.trim() !== '');

    return (
        <pre className="max-h-60 w-full overflow-auto rounded-md bg-surface-card p-3 text-body wrap-anywhere whitespace-pre-wrap text-text-primary select-all">
            {words.join('\n')}
        </pre>
    );
}
