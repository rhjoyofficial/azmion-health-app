// The own profile after the approval (plan-WP-11 decision 47): languages and the number the team
// calls change at once; the bio and the photo are public, so a change waits for a reviewer and the
// public page keeps the old ones. A new change takes the place of the one that waits; a photo that
// waits stays with it until the doctor chooses another one or removes it.
import { Head } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import {
    BioFields,
    ConsentDueBanner,
    LanguageChoice,
    OwnCard,
    useOwnForm,
} from '@/kit/doctors/own-parts';
import { Alert } from '@/kit/feedback/alert';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FilePicker } from '@/kit/forms/file-picker';
import { FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { DoctorProfilePageProps } from '@/types/doctors-pages';

function LiveCard({ own, languageChoices, actions }: DoctorProfilePageProps) {
    const { t } = useI18n();
    const { busy, submits, errors, send } = useOwnForm();
    const [languages, setLanguages] = useState(own.languages);
    const [phone, setPhone] = useState<FieldResult<string>>({
        value: own.contactPhone,
        text: own.contactPhone ?? '',
    });

    return (
        <OwnCard
            title={t('doctors.profile.live_title')}
            description={t('doctors.profile.live_text')}
        >
            <ErrorSummary errors={errors} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    send('put', actions.saveOwn, {
                        languages,
                        contact_phone: phone.value ?? phone.text,
                    });
                }}
            >
                <LanguageChoice
                    choices={languageChoices}
                    value={languages}
                    onChange={setLanguages}
                    error={errors.languages}
                />
                <FormField
                    id="contact_phone"
                    label={t('doctors.profile.phone')}
                    hint={t('doctors.profile.phone_hint')}
                    error={errors.contact_phone}
                    optional
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            defaultValue={own.contactPhone}
                            onValueChange={setPhone}
                        />
                    )}
                </FormField>
                <Button type="submit" loading={busy} className="self-start">
                    {t('doctors.profile.save')}
                </Button>
            </form>
        </OwnCard>
    );
}

function PublicCard({
    live,
    pending,
    limits,
    actions,
}: DoctorProfilePageProps) {
    const { t, digits, grouping } = useI18n();
    const { busy, submits, errors, send } = useOwnForm();
    const shown = pending ?? live;
    const [bios, setBios] = useState({
        bn: shown.bioBn ?? '',
        en: shown.bioEn ?? '',
    });
    const [photo, setPhoto] = useState<File | null>(null);
    const [picks, setPicks] = useState(0);
    const tooBig =
        photo && photo.size > limits.pictureMaxMb * 1024 * 1024
            ? t('doctors.problem.file_too_big')
            : undefined;
    const preview = useMemo(
        () =>
            photo && typeof URL.createObjectURL === 'function'
                ? URL.createObjectURL(photo)
                : null,
        [photo],
    );

    useEffect(
        () => () => {
            if (preview) {
                URL.revokeObjectURL(preview);
            }
        },
        [preview],
    );

    return (
        <OwnCard
            title={t('doctors.profile.public_title')}
            description={t('doctors.profile.public_text')}
        >
            {pending ? (
                <Alert
                    tone="info"
                    title={t('doctors.profile.pending_title')}
                    announce={submits > 0}
                >
                    <p>
                        {t('doctors.profile.pending_text', {
                            time: formatDateTime(pending.submittedAt, {
                                digits,
                                grouping,
                            }),
                        })}
                    </p>
                    {pending.photoUrl ? (
                        <p className="mt-2">
                            {t('doctors.profile.pending_photo')}
                        </p>
                    ) : null}
                </Alert>
            ) : null}
            <div className="flex flex-wrap gap-6">
                {live.photoUrl ? (
                    <figure className="flex flex-col gap-1.5">
                        <img
                            src={live.photoUrl}
                            alt={t('doctors.photo.alt')}
                            className="size-24 rounded-lg object-cover"
                        />
                        <figcaption className="text-caption-regular text-text-secondary">
                            {t('doctors.photo.live')}
                        </figcaption>
                    </figure>
                ) : null}
                {preview || pending?.photoUrl ? (
                    <figure className="flex flex-col gap-1.5">
                        <img
                            src={preview ?? pending?.photoUrl ?? ''}
                            alt={t('doctors.photo.alt_new')}
                            className="size-24 rounded-lg object-cover"
                        />
                        <figcaption className="text-caption-regular text-text-secondary">
                            {t(
                                preview
                                    ? 'doctors.photo.chosen'
                                    : 'doctors.photo.waiting',
                            )}
                        </figcaption>
                        {pending?.photoUrl && !preview ? (
                            // On its own: what stands in the fields below is not sent with it.
                            <Button
                                size="sm"
                                variant="ghost"
                                icon={Trash2}
                                disabled={busy}
                                onClick={() =>
                                    send('post', actions.submitChange, {
                                        remove_photo: true,
                                    })
                                }
                            >
                                {t('doctors.profile.remove_photo')}
                            </Button>
                        ) : null}
                    </figure>
                ) : null}
            </div>
            <ErrorSummary errors={errors} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (tooBig) {
                        return;
                    }

                    send(
                        'post',
                        actions.submitChange,
                        {
                            bio_bn: bios.bn.trim(),
                            bio_en: bios.en.trim(),
                            ...(photo ? { photo } : {}),
                        },
                        {
                            onSaved: () => {
                                setPhoto(null);
                                setPicks((count) => count + 1);
                            },
                        },
                    );
                }}
            >
                <FormField
                    id="photo"
                    label={t('doctors.photo.new')}
                    hint={t('doctors.photo.hint')}
                    error={errors.photo ?? tooBig}
                    optional
                >
                    {(control) => (
                        <FilePicker
                            // Empty again once the change is sent.
                            key={picks}
                            {...control}
                            accept="image/jpeg,image/png"
                            onChange={(event) =>
                                setPhoto(event.target.files?.[0] ?? null)
                            }
                        />
                    )}
                </FormField>
                <BioFields
                    value={bios}
                    onChange={setBios}
                    maxChars={limits.bioMaxChars}
                    errors={errors}
                />
                <Button type="submit" loading={busy} className="self-start">
                    {t('doctors.profile.send_change')}
                </Button>
            </form>
        </OwnCard>
    );
}

export default function EditProfile(page: DoctorProfilePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('doctors.profile.page_title')}
            activeKey="profile"
        >
            <Head title={t('doctors.profile.page_title')} />
            <div className="flex flex-col gap-5">
                <ConsentDueBanner url={page.consentDueUrl} />
                <PublicCard {...page} />
                <LiveCard {...page} />
            </div>
        </AuthWorkArea>
    );
}
