// The words exactly as they will be signed (plan-WP-17 decisions 19 to 22). They come from the preview of the server and from nowhere
// else: what the doctor reads here is what the seal covers.
import { useI18n } from '@/kit/i18n/i18n';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import type { ReactNode } from 'react';
import type { RxPreview, RxWordsLine } from '@/types/prescriptions-pages';

export function WordsView({ words }: { words: RxPreview['words'] }) {
    const { t } = useI18n();
    const format = useFormat();
    const { patient, doctor } = words;

    return (
        <div className="flex flex-col gap-5 rounded-md border border-border-strong p-4">
            <p className="text-label text-text-secondary">
                {t('rx_page.words.number', {
                    number: words.number,
                    n: words.version,
                    date: format.date(words.date),
                })}
            </p>
            <dl className="grid gap-4 sm:grid-cols-2">
                <Part name={t('rx_page.words.patient')}>
                    {[
                        patient.name,
                        // As it is signed and printed: "34 years", "8 months".
                        patient.age,
                        patient.sex === null
                            ? null
                            : t(`booking_office.own.sex.${patient.sex}`),
                        patient.weightKg === null
                            ? null
                            : t('rx_page.words.weight', {
                                  kg: patient.weightKg,
                              }),
                    ]
                        .filter(Boolean)
                        .join(', ')}
                </Part>
                <Part name={t('rx_page.words.doctor')}>
                    {[doctor.nameEn, doctor.degrees, doctor.bmdcNumber]
                        .filter(Boolean)
                        .join(', ')}
                </Part>
                <Part name={t('rx_page.diagnosis')}>{words.diagnosis}</Part>
                {words.followUpOn === null ? null : (
                    <Part name={t('rx_page.follow_up.on')}>
                        {format.date(words.followUpOn)}
                    </Part>
                )}
            </dl>
            <ol className="flex flex-col gap-4">
                {words.lines.map((line, index) => (
                    <WordsOfLine key={index} line={line} n={index + 1} />
                ))}
            </ol>
            <p className="text-body-strong text-text-primary">
                {t('rx_page.words.count', { n: words.lines.length })}
            </p>
            {words.tests.length === 0 ? null : (
                <dl>
                    <Part name={t('rx_page.tests.title')}>
                        <ul className="list-disc pl-5">
                            {words.tests.map((test, index) => (
                                <li key={index}>
                                    {[test.name, test.note]
                                        .filter(Boolean)
                                        .join(': ')}
                                </li>
                            ))}
                        </ul>
                    </Part>
                </dl>
            )}
            {words.adviceBn === null && words.adviceEn === null ? null : (
                <dl>
                    <Part name={t('rx_page.advice.title')}>
                        <span lang="bn" className="block whitespace-pre-line">
                            {words.adviceBn}
                        </span>
                        <span lang="en" className="block whitespace-pre-line">
                            {words.adviceEn}
                        </span>
                    </Part>
                </dl>
            )}
        </div>
    );
}

function Part({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-1">
            <dt className="text-label text-text-secondary">{name}</dt>
            <dd className="text-body wrap-anywhere text-text-primary">
                {children}
            </dd>
        </div>
    );
}

function WordsOfLine({ line, n }: { line: RxWordsLine; n: number }) {
    const { t, digits } = useI18n();

    return (
        <li className="flex gap-3 border-t border-border-default pt-4">
            <span className="text-body-strong text-text-primary">
                {applyDigits(String(n), digits)}.
            </span>
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {[line.name, line.strength].filter(Boolean).join(' ')}
                </p>
                <p className="text-body wrap-anywhere text-text-secondary">
                    {[
                        line.contents
                            .map((one) =>
                                [one.name, one.strength]
                                    .filter(Boolean)
                                    .join(' '),
                            )
                            .join(' + '),
                        t(`rx_page.route.${line.route}`),
                        line.typed ? t('rx_page.words.typed') : null,
                    ]
                        .filter(Boolean)
                        .join(', ')}
                </p>
                <p lang="bn" className="text-body text-text-primary">
                    {line.sentenceBn}
                </p>
                <p lang="en" className="text-body text-text-primary">
                    {line.sentenceEn}
                </p>
                {line.ownWords === null ? null : (
                    <p className="text-body wrap-anywhere text-text-primary">
                        {line.ownWords}
                    </p>
                )}
            </div>
        </li>
    );
}
