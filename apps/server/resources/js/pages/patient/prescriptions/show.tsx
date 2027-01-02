// One signed prescription for the patient's side (plan-WP-17 decision 36). HEALTH DATA: the words are the signed ones, and the diagnosis
// stands folded below, because a family shares the phone. A paper that does not count any more says so before anything else.
import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Disclosure } from '@/kit/display/disclosure';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { DoseRow } from '@/kit/rx/dose-row';
import { Bells, FirstDay, PrivateNotes } from '@/kit/rx/own-medicine';
import type {
    RxPatientLine,
    RxPatientPaper,
    RxTodayLine,
} from '@/types/prescriptions-patient';

export default function PrescriptionOfPatient(props: RxPatientPaper) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { words, person } = props;
    const title = t('rx_my.title');
    const ended = props.endedOn === null ? '' : format.date(props.endedOn);
    const doctor =
        locale === 'bn'
            ? (words.doctor.nameBn ?? words.doctor.nameEn)
            : words.doctor.nameEn;
    const advice =
        locale === 'bn'
            ? (words.adviceBn ?? words.adviceEn)
            : (words.adviceEn ?? words.adviceBn);
    const now = props.today.filter((one) => one.state !== 'over');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="prescriptions"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <Link
                    href={props.listUrl}
                    className="self-start text-body-strong text-text-link underline"
                >
                    {t('rx_my.back')}
                </Link>
                {props.state === 'valid' ? null : (
                    <Alert
                        tone="danger"
                        title={t(`rx_my.state.${props.state}`, { date: ended })}
                    >
                        {props.cancelReason === null
                            ? null
                            : t('rx_my.state.reason', {
                                  reason: props.cancelReason,
                              })}
                        {props.newestUrl === null ? null : (
                            <Link href={props.newestUrl} className="underline">
                                {t('rx_my.state.newest')}
                            </Link>
                        )}
                    </Alert>
                )}
                {props.changeReason === null ? null : (
                    <Section title={t('rx_my.change.title')}>
                        <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                            {t('rx_my.change.reason', {
                                reason: props.changeReason,
                            })}
                        </p>
                    </Section>
                )}
                <PrivateNotes
                    notes={props.notes}
                    phone={
                        <CallOffice
                            phone={props.officePhone}
                            label={t('rx_my.note.call')}
                        />
                    }
                />
                {props.isOwn ? null : (
                    <p
                        data-first-dose=""
                        className="rounded-md border-[1.5px] border-border-strong p-4 text-body-strong text-text-primary"
                    >
                        {t(
                            person.hasLogin
                                ? 'rx_my.first_dose.own'
                                : 'rx_my.first_dose.for',
                            { person: person.name },
                        )}
                    </p>
                )}

                {props.state !== 'valid' ? null : (
                    <Section title={t('rx_my.today.title')}>
                        {now.length === 0 ? (
                            <p className="text-body text-text-primary">
                                {t('rx_my.today.nothing')}
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-5">
                                {now.map((one) => (
                                    <li key={one.index}>
                                        <TodayLine
                                            line={words.lines[one.index]}
                                            today={one}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>
                )}

                {props.startUrl === null || words.lines.length === 0 ? null : (
                    <Section title={t('rx_my.start.title')}>
                        <FirstDay
                            // Said by somebody else in the meantime: begin from that day.
                            key={props.firstDay}
                            url={props.startUrl}
                            from={props.firstDayFrom}
                            day={props.firstDay}
                        />
                    </Section>
                )}

                <Section title={t('rx_my.medicines.title')}>
                    {words.lines.length === 0 ? (
                        <p className="text-body text-text-primary">
                            {t('rx_my.medicines.none')}
                        </p>
                    ) : (
                        <ol className="flex list-decimal flex-col gap-5 pl-5">
                            {words.lines.map((line, index) => (
                                <li key={index}>
                                    <Medicine
                                        line={line}
                                        today={props.today.find(
                                            (one) => one.index === index,
                                        )}
                                    />
                                </li>
                            ))}
                        </ol>
                    )}
                </Section>

                <Section title={t('rx_my.missed.title')}>
                    <p className="text-body text-text-primary">
                        {t('rx_my.missed.text')}
                    </p>
                    <CallOffice
                        phone={props.officePhone}
                        label={t('rx_my.missed.call')}
                    />
                </Section>

                {props.reminders.length === 0 ? null : (
                    <Section title={t('rx_my.bells.title')}>
                        <Bells
                            key={props.reminders
                                .map((one) => one.times.join())
                                .join(';')}
                            bells={props.reminders}
                            names={words.lines.map(nameOf)}
                        />
                    </Section>
                )}

                {words.tests.length === 0 ? null : (
                    <Section title={t('rx_my.tests')}>
                        <ul className="list-disc pl-5 text-body wrap-anywhere text-text-primary">
                            {words.tests.map((test, index) => (
                                <li key={index}>
                                    {[test.name, test.note]
                                        .filter(Boolean)
                                        .join(': ')}
                                </li>
                            ))}
                        </ul>
                    </Section>
                )}
                {advice === null ? null : (
                    <Section title={t('rx_my.advice')}>
                        <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                            {advice}
                        </p>
                    </Section>
                )}
                {words.followUpOn === null ? null : (
                    <Section title={t('rx_my.next_visit')}>
                        <p className="text-body-strong text-text-primary">
                            {format.date(words.followUpOn)}
                        </p>
                        {props.bookUrl === null ? null : (
                            <Button asChild className={wrapButton}>
                                <Link href={props.bookUrl}>
                                    {t('rx_report.book')}
                                </Link>
                            </Button>
                        )}
                    </Section>
                )}

                {props.reportUrl === null ? null : (
                    <Section title={t('rx_report.title')}>
                        <p className="text-body text-text-primary">
                            {t('rx_report.intro', { person: person.name })}
                        </p>
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={props.reportUrl}>
                                {t('rx_report.title')}
                            </Link>
                        </Button>
                    </Section>
                )}

                {props.pharmacyUrl === null ? null : (
                    <Section title={t('rx_my.pharmacy.title')}>
                        <p className="text-body text-text-primary">
                            {t('rx_my.pharmacy.hint')}
                        </p>
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={props.pharmacyUrl}>
                                {t('rx_my.pharmacy.title')}
                            </Link>
                        </Button>
                    </Section>
                )}

                <Section title={t('rx_my.file.title')}>
                    {props.pdf.url === null ? null : (
                        <>
                            <Button
                                asChild
                                variant="secondary"
                                className={`${wrapButton} self-start`}
                            >
                                {/* A file, so a plain link: Inertia would ask for a page. */}
                                <a href={props.pdf.url} download>
                                    {t('rx_my.file.save')}
                                </a>
                            </Button>
                            <p className="text-body text-text-secondary">
                                {t('rx_my.file.warning')}
                            </p>
                        </>
                    )}
                    {props.pdf.isReady ? null : (
                        <p className="text-body text-text-primary">
                            {t('rx_my.file.wait')}
                        </p>
                    )}
                    <p className="text-body wrap-anywhere text-text-secondary">
                        {t('rx_my.details.number', {
                            number: words.number,
                            n: format.number(words.version),
                            date: format.date(words.date),
                        })}
                    </p>
                </Section>

                <Disclosure title={t('rx_my.details.title')} headingLevel={2}>
                    <dl className="flex flex-col gap-3 text-body wrap-anywhere text-text-primary">
                        <div>
                            <dt className="text-label text-text-secondary">
                                {t('rx_my.details.diagnosis')}
                            </dt>
                            <dd>{words.diagnosis}</dd>
                        </div>
                        <div>
                            <dt className="text-label text-text-secondary">
                                {t('rx_my.details.doctor')}
                            </dt>
                            <dd>
                                {[doctor, words.doctor.degrees]
                                    .filter(Boolean)
                                    .join(', ')}
                                <br />
                                {t('rx_my.details.bmdc', {
                                    number: words.doctor.bmdcNumber,
                                })}
                            </dd>
                        </div>
                    </dl>
                </Disclosure>

                {props.versions.length < 2 ? null : (
                    <Section title={t('rx_my.versions.title')}>
                        <ul className="flex flex-col gap-2 text-body text-text-primary">
                            {props.versions.map((one) => {
                                const name = t('rx_my.versions.one', {
                                    n: format.number(one.version),
                                    date: format.date(one.date),
                                });

                                return (
                                    <li key={one.version}>
                                        {one.isShown ? (
                                            <span aria-current="page">
                                                {name},{' '}
                                                {t('rx_my.versions.shown')}
                                            </span>
                                        ) : (
                                            <Link
                                                href={one.url}
                                                className="text-text-link underline"
                                            >
                                                {name}
                                            </Link>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </Section>
                )}
            </div>
        </AuthWorkArea>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <AccountCard>
            <h2 className="text-h3 text-text-primary">{title}</h2>
            {children}
        </AccountCard>
    );
}

function CallOffice({ phone, label }: { phone: string; label: string }) {
    return phone === '' ? null : (
        <Button
            asChild
            variant="secondary"
            className={`${wrapButton} self-start`}
        >
            <a href={`tel:${phone.replace(/[^\d+]/g, '')}`}>{label}</a>
        </Button>
    );
}

function nameOf(line: RxPatientLine): string {
    return [line.name, line.strength].filter(Boolean).join(' ');
}

function TodayLine({
    line,
    today,
}: {
    line: RxPatientLine;
    today: RxTodayLine;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const isTaken = today.state === 'on' || today.state === 'when_needed';

    return (
        <div className="flex min-w-0 flex-col gap-2">
            <h3 className="text-body-strong wrap-anywhere text-text-primary">
                {nameOf(line)}
            </h3>
            {isTaken ? (
                <DoseRow cells={line.cells} />
            ) : (
                <p className="text-body text-text-primary">
                    {today.state === 'visit_due'
                        ? t('rx_my.today.visit_due')
                        : today.state === 'later'
                          ? today.begins === null
                              ? t('rx_my.today.later_unknown')
                              : t('rx_my.today.later', {
                                    date: format.date(today.begins),
                                })
                          : today.next === null
                            ? t('rx_my.today.not_today_last')
                            : t('rx_my.today.not_today', {
                                  date: format.date(today.next),
                              })}
                </p>
            )}
            {today.state === 'when_needed' ? (
                <p className="text-body text-text-primary">
                    {t('rx_my.today.when_needed')}
                </p>
            ) : null}
        </div>
    );
}

function Medicine({
    line,
    today,
}: {
    line: RxPatientLine;
    today: RxTodayLine | undefined;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const last = today?.last ?? null;

    return (
        <div className="flex min-w-0 flex-col gap-2">
            <h3 className="text-body-strong wrap-anywhere text-text-primary">
                {nameOf(line)}
            </h3>
            <p className="text-body wrap-anywhere text-text-secondary">
                {[
                    line.contents
                        .map((one) =>
                            [one.name, one.strength].filter(Boolean).join(' '),
                        )
                        .join(' + '),
                    line.routeText,
                    line.typed ? t('rx_my.medicines.typed') : null,
                ]
                    .filter(Boolean)
                    .join(', ')}
            </p>
            <DoseRow cells={line.cells} />
            <p className="text-body text-text-primary">
                {locale === 'bn' ? line.sentenceBn : line.sentenceEn}
            </p>
            {line.ownWords === null ? null : (
                <p className="text-body wrap-anywhere text-text-primary">
                    {line.ownWords}
                </p>
            )}
            {last === null ? null : (
                <p className="text-body text-text-primary">
                    {t(
                        today?.state === 'over'
                            ? 'rx_my.medicines.over'
                            : 'rx_my.medicines.until',
                        { date: format.date(last) },
                    )}
                </p>
            )}
        </div>
    );
}
