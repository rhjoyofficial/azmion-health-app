// What the AI proposes beside the note and the prescription (plan-WP-20 decisions 17 to 20). A closed line says how many there are and the
// doctor opens them: nothing moves by itself while they write. Each line names what was said, and only the doctor takes it. There is no
// "take all". HEALTH DATA.
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AiMark } from '@/kit/ai/ai-mark';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    WorkAi,
    WorkAiDraft,
    WorkAiItem,
    WorkTalk,
} from '@/types/work-pages';

export type ProposalActions = {
    /** Null: this line can not be taken, the doctor writes it by hand. `words`: as the doctor wants them. */
    take: (item: WorkAiItem) => ((words: string) => void) | null;
    decide: (item: WorkAiItem, decision: WorkAiItem['decision']) => void;
    again: () => void;
};

/** Stands in a text for a value that was not heard clearly. It never goes into a field: advice is read by the patient. */
const GAP = '[?]';

const idsOf = (draft: WorkAiDraft) => draft.items.map((item) => item.id).join();

export function Proposals({
    ai,
    draft,
    title,
    actions,
    isBusy,
}: {
    ai: WorkAi;
    draft: WorkAiDraft;
    title: string;
    actions: ProposalActions;
    isBusy: boolean;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const id = useId();
    const [isOpen, setOpen] = useState(false);
    // What the doctor is reading stays until they ask for the newer one.
    const [read, setRead] = useState('');
    const newest = idsOf(draft);
    const isNewer = isOpen && read !== newest;
    const open = () => {
        setRead(newest);
        setOpen(true);
    };
    const waiting = draft.items.filter((item) => item.decision === null).length;
    const mayAsk = ai.mayDecide && draft.againLeft > 0;

    return (
        <section aria-label={title} className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-3">
                <AiMark isPractice={ai.practice && draft.items.length > 0} />
                <p role="status" className="text-body text-text-primary">
                    {draft.state === 'writing'
                        ? t('ai.work.writing')
                        : draft.state === 'failed'
                          ? t('ai.work.failed')
                          : draft.state === 'unavailable'
                            ? t('ai.work.unavailable')
                            : draft.items.length === 0
                              ? t('ai.work.nothing')
                              : waiting === 0
                                ? t('ai.work.all_decided')
                                : t('ai.work.ready', {
                                      n: format.number(waiting),
                                  })}
                </p>
                {draft.items.length > 0 ? (
                    <Button
                        variant="secondary"
                        aria-expanded={isOpen}
                        aria-controls={id}
                        onClick={() => (isOpen ? setOpen(false) : open())}
                    >
                        {t(isOpen ? 'ai.work.close' : 'ai.work.open')}
                    </Button>
                ) : null}
                {mayAsk &&
                (draft.state === 'ready' || draft.state === 'failed') ? (
                    <Button
                        variant="ghost"
                        disabled={isBusy}
                        onClick={actions.again}
                    >
                        {t('ai.work.again', {
                            n: format.number(draft.againLeft),
                        })}
                    </Button>
                ) : null}
            </div>
            <div id={id} hidden={!isOpen} className="flex flex-col gap-4">
                {isNewer ? (
                    <Alert tone="info" announce title={t('ai.work.newer')}>
                        <Button variant="secondary" onClick={open}>
                            {t('ai.work.show_newer')}
                        </Button>
                    </Alert>
                ) : isOpen ? (
                    <>
                        <p className="text-body text-text-secondary">
                            {t('ai.work.help')}
                        </p>
                        {ai.missingMinutes === null ? null : (
                            <Alert
                                tone="warning"
                                title={t('ai.work.missing', {
                                    n: format.number(ai.missingMinutes),
                                })}
                            />
                        )}
                        <ul className="flex flex-col gap-5">
                            {draft.items.map((item) => (
                                <Line
                                    key={item.id}
                                    item={item}
                                    mayDecide={ai.mayDecide}
                                    actions={actions}
                                    isBusy={isBusy}
                                />
                            ))}
                        </ul>
                    </>
                ) : null}
            </div>
        </section>
    );
}

function Line({
    item,
    mayDecide,
    actions,
    isBusy,
}: {
    item: WorkAiItem;
    mayDecide: boolean;
    actions: ProposalActions;
    isBusy: boolean;
}) {
    const { t } = useI18n();
    const take = mayDecide ? actions.take(item) : null;
    const isForbidden = item.section === 'not_to_take';
    const hasGap = item.medicine === null && item.text.includes(GAP);
    const [own, setOwn] = useState<string | null>(null);

    return (
        <li className="flex flex-col gap-2 border-t border-border-default pt-4">
            <span className="flex flex-wrap items-center gap-2 text-label text-text-secondary">
                {t(`ai.work.section.${item.section}`)}
                {isForbidden ? null : (
                    <Badge tone={item.sure === 'low' ? 'warning' : 'neutral'}>
                        {t(`ai.sure.${item.sure}`)}
                    </Badge>
                )}
                {item.decision === null ? null : (
                    <Badge tone="neutral">
                        {t(`ai.work.decision.${item.decision}`)}
                    </Badge>
                )}
            </span>
            {isForbidden ? (
                <Alert tone="danger" title={t('ai.work.not_to_take')} />
            ) : null}
            <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                {item.text}
            </p>
            {item.medicine === null ? null : (
                <Medicine medicine={item.medicine} />
            )}
            <Marks item={item} />
            <Said lines={item.lines} />
            {take !== null && own !== null && item.decision === null ? (
                <FormField
                    label={t('ai.work.change_label')}
                    hint={hasGap ? t('ai.work.gap_open') : undefined}
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={2000}
                            value={own}
                            onChange={(event) => setOwn(event.target.value)}
                        />
                    )}
                </FormField>
            ) : null}
            {mayDecide ? (
                <span className="flex flex-wrap gap-2">
                    {item.decision === null ? (
                        <>
                            {take === null || own === null ? null : (
                                <>
                                    <Button
                                        variant="secondary"
                                        disabled={
                                            isBusy ||
                                            own.trim() === '' ||
                                            own.includes(GAP)
                                        }
                                        onClick={() => take(own.trim())}
                                    >
                                        {t('ai.work.take_changed')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        onClick={() => setOwn(null)}
                                    >
                                        {t('ai.work.not_now')}
                                    </Button>
                                </>
                            )}
                            {take === null || own !== null || hasGap ? null : (
                                <Button
                                    variant="secondary"
                                    disabled={isBusy}
                                    onClick={() => take(item.text)}
                                >
                                    {t(
                                        item.medicine === null
                                            ? 'ai.work.take'
                                            : 'ai.work.take_medicine',
                                    )}
                                </Button>
                            )}
                            {take === null ||
                            own !== null ||
                            item.medicine !== null ? null : (
                                <Button
                                    variant={hasGap ? 'secondary' : 'ghost'}
                                    onClick={() => setOwn(item.text)}
                                >
                                    {t('ai.work.change')}
                                </Button>
                            )}
                            <Button
                                variant="ghost"
                                disabled={isBusy}
                                onClick={() => actions.decide(item, 'removed')}
                            >
                                {t('ai.work.drop')}
                            </Button>
                        </>
                    ) : (
                        <Button
                            variant="ghost"
                            disabled={isBusy}
                            onClick={() => actions.decide(item, null)}
                        >
                            {t('ai.work.undo')}
                        </Button>
                    )}
                </span>
            ) : null}
        </li>
    );
}

function Medicine({
    medicine,
}: {
    medicine: NonNullable<WorkAiItem['medicine']>;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const values = {
        strength: medicine.strength,
        dose: medicine.dose,
        times: medicine.times,
        days: medicine.days === null ? null : format.number(medicine.days),
    };

    return (
        <>
            {medicine.hit === null ? null : (
                <p className="text-body wrap-anywhere text-text-primary">
                    {t('ai.work.on_list', {
                        name: [medicine.hit.name, medicine.hit.strength]
                            .filter(Boolean)
                            .join(' '),
                    })}
                </p>
            )}
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-body text-text-primary">
                {(['strength', 'dose', 'times', 'days'] as const).map(
                    (name) => (
                        <div key={name} className="contents">
                            <dt className="text-text-secondary">
                                {t(`ai.work.medicine.${name}`)}
                            </dt>
                            <dd className="wrap-anywhere">
                                {values[name] ??
                                    t(
                                        medicine.unclear.includes(name)
                                            ? 'ai.work.not_clear'
                                            : 'ai.work.not_said',
                                    )}
                            </dd>
                        </div>
                    ),
                )}
            </dl>
            {medicine.says.map((one) => (
                <p
                    key={one.en}
                    className="text-body wrap-anywhere text-text-danger"
                >
                    {locale === 'bn' ? one.bn : one.en}
                </p>
            ))}
            {medicine.byDoctor ? null : (
                <p className="text-body text-text-danger">
                    {t('ai.work.not_by_doctor')}
                </p>
            )}
        </>
    );
}

/** Why the doctor looks twice, each in a sentence. */
function Marks({ item }: { item: WorkAiItem }) {
    const { t } = useI18n();
    const words = [
        item.text.includes(GAP) ? 'ai.work.gap' : null,
        item.flags.includes('no_source') ? 'ai.source.none' : null,
        item.flags.includes('not_in_list') ? 'ai.work.not_in_list' : null,
        item.flags.includes('not_allowed') ? 'ai.work.not_allowed' : null,
        item.flags.includes('warning') && item.section !== 'not_to_take'
            ? 'ai.work.look_twice'
            : null,
    ].filter((key) => key !== null);

    return words.length === 0 ? null : (
        <ul className="flex flex-col gap-1 text-body text-text-danger">
            {words.map((key) => (
                <li key={key}>{t(key)}</li>
            ))}
        </ul>
    );
}

function Said({ lines }: { lines: WorkAiItem['lines'] }) {
    const { t } = useI18n();

    return lines.length === 0 ? null : (
        <div className="flex flex-col gap-1">
            <h4 className="text-label text-text-secondary">
                {t('ai.work.said')}
            </h4>
            <ul className="flex flex-col gap-1">
                {lines.map((line) => (
                    <li
                        key={`${line.speaker}-${line.atMs}`}
                        className="text-body wrap-anywhere text-text-primary"
                    >
                        <strong>{t(`ai.work.speaker.${line.speaker}`)}</strong>{' '}
                        <span className="text-text-secondary">
                            {clock(line.atMs)}
                        </span>{' '}
                        {line.text}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Who said what, and when in the call. */
export function TalkLines({ talk }: { talk: WorkTalk }) {
    const { t } = useI18n();

    return (
        <>
            <AiMark isPractice={talk.practice} />
            <ol className="flex flex-col gap-3">
                {talk.data.map((line) => (
                    <li
                        key={line.id}
                        className="text-body wrap-anywhere text-text-primary"
                    >
                        <strong>{t(`ai.work.speaker.${line.speaker}`)}</strong>{' '}
                        <span className="text-text-secondary">
                            {clock(line.atMs)}
                        </span>{' '}
                        {line.text}
                    </li>
                ))}
            </ol>
        </>
    );
}

/** 754,000 ms is 12:34 in the call. */
function clock(ms: number): string {
    const seconds = Math.floor(ms / 1000);

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
