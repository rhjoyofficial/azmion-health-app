// WB-13, writing to us without a login (plan-WP-15 decision 32). Everybody gets the same answer, a number. What was typed stays on the page
// until it has arrived. A danger word brings 999 and the hospitals in the same answer.
import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Button, buttonVariants } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { ContentPage } from '@/site/content-page';
import { EmergencyStrip } from '@/site/emergency-strip';
import { Band, PageHeader } from '@/site/section';
import { sendJson } from '@/site/send-json';
import type { SiteContactPageProps } from '@/types/site-pages';

/** The limit of ContactRequest. */
const MOST_LETTERS = 2000;
const FIELDS = ['topic', 'name', 'phone', 'email', 'body'];

type Sent = { number: string; isDanger: boolean; token: string };

export default function Contact(props: SiteContactPageProps) {
    const { t } = useI18n();
    const { site, seo } = props;
    const [token, setToken] = useState(props.token);
    const [sent, setSent] = useState<Sent | null>(null);

    return (
        <ContentPage site={site} seo={seo}>
            {sent?.isDanger ? (
                <EmergencyStrip hospitalsHref={props.emergencyUrl} />
            ) : null}
            <Band className="flex flex-col gap-8 pt-12 max-md:gap-6 max-md:pt-6">
                <PageHeader
                    title={t('site.contact.title')}
                    summary={t('site.contact.lead')}
                />
                <div className="grid items-start gap-10 lg:grid-cols-[minmax(0,40rem)_minmax(0,1fr)]">
                    {sent === null ? (
                        <ContactForm
                            page={props}
                            token={token}
                            onToken={setToken}
                            onSent={(answer) => {
                                setToken(answer.token);
                                setSent(answer);
                            }}
                        />
                    ) : (
                        <Received sent={sent} onAgain={() => setSent(null)} />
                    )}
                    <Company page={props} />
                </div>
            </Band>
        </ContentPage>
    );
}

function Received({ sent, onAgain }: { sent: Sent; onAgain: () => void }) {
    const { t } = useI18n();
    const heading = useRef<HTMLHeadingElement>(null);

    // The form is gone: whoever reads with the ears begins here.
    useEffect(() => heading.current?.focus(), []);

    return (
        <section className="flex flex-col items-start gap-4 rounded-xl border border-border-default bg-surface-card p-6">
            <h2
                ref={heading}
                tabIndex={-1}
                className="text-h1 text-text-primary outline-none"
            >
                {t('site.contact.sent_title')}
            </h2>
            <p className="text-body-strong text-text-primary">
                {t('site.contact.sent_number', { number: sent.number })}
            </p>
            <p className="text-body text-text-secondary">
                {t('site.contact.sent_body')}
            </p>
            <Button variant="secondary" onClick={onAgain}>
                {t('site.contact.again')}
            </Button>
        </section>
    );
}

function ContactForm({
    page,
    token,
    onToken,
    onSent,
}: {
    page: SiteContactPageProps;
    token: string;
    onToken: (token: string) => void;
    onSent: (sent: Sent) => void;
}) {
    const { t } = useI18n();
    const [topic, setTopic] = useState<string>(page.topic ?? '');
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [email, setEmail] = useState('');
    const [body, setBody] = useState('');
    const [trap, setTrap] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failure, setFailure] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const form = useRef<HTMLFormElement>(null);

    const send = async () => {
        if (busy) {
            return;
        }

        setBusy(true);
        setErrors({});
        setFailure(null);
        const answer = await sendJson<Sent>(page.sendUrl, {
            token,
            website: trap,
            topic,
            name,
            phone,
            email,
            body,
            video: page.video?.id ?? null,
        });
        setBusy(false);

        if (answer.ok) {
            onSent(answer.data);

            return;
        }

        if (answer.token !== null) {
            onToken(answer.token);
        }

        // A browser that fills in forms may have filled this one.
        setTrap('');
        setErrors(answer.errors);
        const hasField = FIELDS.some((field) => field in answer.errors);
        setFailure(
            hasField
                ? null
                : (answer.message ?? t('site.contact.failed')),
        );
        requestAnimationFrame(() =>
            form.current
                ?.querySelector<HTMLElement>('[aria-invalid="true"]')
                ?.focus(),
        );
    };

    return (
        <form
            ref={form}
            noValidate
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                void send();
            }}
        >
            <p className="text-body-strong text-text-danger">
                {t('site.contact.danger')}
            </p>
            <FormField
                label={t('site.contact.topic')}
                error={errors.topic}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        value={topic}
                        options={page.topics.map((value) => ({
                            value,
                            label: t(`site.contact.topic.${value}`),
                        }))}
                        onChange={(event) => setTopic(event.target.value)}
                    />
                )}
            </FormField>
            {topic === 'complaint' && page.complaintsUrl !== null ? (
                <Alert tone="info" title={t('site.contact.complaint_hint')}>
                    {/* The website has no login: this leads into the patient web. */}
                    <a
                        href={page.complaintsUrl}
                        className={buttonVariants({ variant: 'secondary' })}
                    >
                        {t('site.contact.complaint_link')}
                    </a>
                </Alert>
            ) : null}
            {topic === 'my_data' ? (
                <p className="text-body text-text-secondary">
                    {t('site.contact.my_data_hint')}
                </p>
            ) : null}
            {topic === 'shown_in_video' ? (
                <p className="text-body text-text-secondary">
                    {page.video === null
                        ? t('site.contact.video_hint')
                        : t('site.contact.video', { title: page.video.title })}
                </p>
            ) : null}
            <FormField
                label={t('site.contact.name')}
                error={errors.name}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        value={name}
                        maxLength={100}
                        autoComplete="name"
                        onChange={(event) => setName(event.target.value)}
                    />
                )}
            </FormField>
            <FormField
                label={t('site.contact.phone')}
                hint={t('site.contact.way_back')}
                error={errors.phone}
            >
                {(control) => (
                    <PhoneInput
                        {...control}
                        onValueChange={(result) =>
                            setPhone(result.value ?? result.text)
                        }
                    />
                )}
            </FormField>
            <FormField label={t('site.contact.email')} error={errors.email}>
                {(control) => (
                    <TextInput
                        {...control}
                        type="email"
                        value={email}
                        maxLength={200}
                        autoComplete="email"
                        onChange={(event) => setEmail(event.target.value)}
                    />
                )}
            </FormField>
            <FormField
                label={t('site.contact.body')}
                error={errors.body}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={6}
                        maxLength={MOST_LETTERS}
                        value={body}
                        onChange={(event) => setBody(event.target.value)}
                    />
                )}
            </FormField>
            {/* Nobody sees or hears this field; machines fill in what is called "website". */}
            <div aria-hidden className="hidden">
                <label>
                    {t('site.contact.trap')}
                    <input
                        name="website"
                        value={trap}
                        tabIndex={-1}
                        autoComplete="off"
                        onChange={(event) => setTrap(event.target.value)}
                    />
                </label>
            </div>
            {failure === null ? null : (
                <Alert tone="danger" announce title={failure} />
            )}
            <Button type="submit" loading={busy} className="self-start">
                {t('site.contact.send')}
            </Button>
        </form>
    );
}

function Company({
    page: { company, phone, emergencyUrl },
}: {
    page: SiteContactPageProps;
}) {
    const { t } = useI18n();

    return (
        <aside className="flex min-w-0 flex-col items-start gap-2 text-body text-text-primary">
            <h2 className="text-h2">{t('site.contact.company')}</h2>
            <address className="flex flex-col not-italic">
                {company.name === null ? null : (
                    <span className="text-body-strong break-words">
                        {company.name}
                    </span>
                )}
                {company.address === null ? null : (
                    <span className="break-words">{company.address}</span>
                )}
                {company.email === null ? null : (
                    <a
                        href={`mailto:${company.email}`}
                        className="inline-flex min-h-touch items-center break-all text-text-link underline underline-offset-4"
                    >
                        {company.email}
                    </a>
                )}
                {phone === null ? null : (
                    <a
                        href={`tel:${phone.replace(/[^\d+]/g, '')}`}
                        className="inline-flex min-h-touch items-center text-text-link underline underline-offset-4"
                    >
                        {phone}
                    </a>
                )}
            </address>
            <Link
                href={emergencyUrl}
                className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
            >
                {t('nav.footer.hospitals')}
            </Link>
        </aside>
    );
}
