// The uploads of a doctor's own pages (plan-WP-11 decisions 13, 15, 16, 18): one PDF, or up to four
// photos of one document, sent one by one; the photo of the doctor. What a file is, and whether it is
// clean, is decided by the server; the words of a refusal come back on the field.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { DateInput } from '@/kit/forms/date-input';
import {
    DEFAULT_ACCEPT,
    FileUpload,
    UploadRefused,
} from '@/kit/forms/file-upload';
import type { UploadFn } from '@/kit/forms/file-upload';
import { FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { isBehindWrite } from '@/lib/who-asked';
import type { DocumentTypeChoice, UploadLimits } from '@/types/doctors-pages';
import { useName } from './own-parts';

const MB = 1024 * 1024;

/** A scan keeps more detail than a photo of a person: small print must stay readable. */
const SCAN_TARGET = 3 * MB;

const PICTURES = ['image/jpeg', 'image/png'];

type Extra = Record<string, string>;

/**
 * One visit per file. `errors` are the words of the last refusal; a new try clears them. The card is headed by the same words,
 * or says that nobody knows when no answer came.
 */
export function useFileSend(url: string) {
    const { t } = useI18n();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const sender =
        (field: 'photo' | 'files', extra: () => Extra | null): UploadFn =>
        (file, { onProgress, signal }) =>
            new Promise((resolve, reject) => {
                const values = extra();

                if (values === null) {
                    // The field says what is missing; the file itself is fine.
                    reject(new UploadRefused(t('forms.file.not_sent'), true));

                    return;
                }

                // The file can have arrived all the same. The card says it: not a second time at the top of
                // the page. Trying again is safe, the server knows the file (UploadCredential).
                const unanswered = () => {
                    reject(new UploadRefused(t('feedback.failed.file'), true));

                    return false as const;
                };

                setErrors({});
                router.post(
                    url,
                    {
                        ...values,
                        [field]: field === 'files' ? [file] : file,
                    },
                    {
                        forceFormData: true,
                        preserveScroll: true,
                        preserveState: true,
                        onStart: () => setBusy(true),
                        onCancelToken: (token) =>
                            signal.addEventListener('abort', () =>
                                token.cancel(),
                            ),
                        onProgress: (progress) => {
                            if (progress) {
                                onProgress(
                                    progress.loaded,
                                    progress.total ?? file.size,
                                );
                            }
                        },
                        onSuccess: () => resolve(),
                        onError: (found) => {
                            // The words of a list stand on `files` or on `files.0`.
                            const words = Object.fromEntries(
                                Object.entries(found).map(([name, text]) => [
                                    name.split('.')[0],
                                    text,
                                ]),
                            );
                            const aboutFile = words[field];
                            setErrors(words);
                            // Of the reasons about the file only this one passes by itself. With another field put right, the
                            // same file can go again.
                            reject(
                                new UploadRefused(
                                    // `||`: a page that was open too long gives no words.
                                    aboutFile ||
                                        Object.values(words)[0] ||
                                        t('forms.file.not_sent'),
                                    aboutFile === undefined ||
                                        aboutFile ===
                                            t('doctors.problem.upload_running'),
                                ),
                            );
                        },
                        onNetworkError: unanswered,
                        onHttpException: (response) => {
                            const { status } = response;

                            if (status >= 500 || isBehindWrite(response)) {
                                return unanswered();
                            }

                            // The limit has its own words, for the whole app (hooks/use-limit-toast.ts).
                            if (status === 429) {
                                return;
                            }

                            reject(
                                new UploadRefused(
                                    t('forms.file.not_sent'),
                                    true,
                                ),
                            );

                            return false;
                        },
                        onCancel: () => reject(new Error('cancelled')),
                        onFinish: () => {
                            setBusy(false);
                            // No answer of the ones above: too many tries.
                            reject(
                                new UploadRefused(
                                    t('forms.file.not_sent'),
                                    true,
                                ),
                            );
                        },
                    },
                );
            });

    return { errors, setErrors, busy, sender };
}

export function PhotoUpload({
    url,
    maxMb,
    label,
}: {
    url: string;
    maxMb: number;
    label: string;
}) {
    const { t } = useI18n();
    const { errors, sender } = useFileSend(url);

    return (
        <FileUpload
            label={label}
            hint={t('doctors.photo.hint')}
            accept={PICTURES}
            maxBytes={maxMb * MB}
            error={errors.photo}
            upload={sender('photo', () => ({}))}
        />
    );
}

/** The next photo of a document that already has one. */
export function NextPicture({
    url,
    credentialId,
    typeCode,
    limits,
}: {
    url: string;
    credentialId: string;
    typeCode: string;
    limits: UploadLimits;
}) {
    const { t } = useI18n();
    const { errors, sender } = useFileSend(url);

    return (
        <FileUpload
            label={t('doctors.document.next_picture')}
            hint={t('doctors.document.next_picture_hint', {
                max: limits.maxPictures,
            })}
            accept={PICTURES}
            maxBytes={limits.pictureMaxMb * MB}
            targetBytes={SCAN_TARGET}
            error={errors.files ?? errors.type}
            upload={sender('files', () => ({
                type: typeCode,
                credential_id: credentialId,
            }))}
        />
    );
}

/** A new document. With `renews` the type is fixed and the accepted document stays until the answer. */
export function DocumentUpload({
    url,
    types,
    limits,
    renews,
    idPrefix = 'document',
}: {
    url: string;
    types: DocumentTypeChoice[];
    limits: UploadLimits;
    renews?: { id: string; typeCode: string };
    idPrefix?: string;
}) {
    const { t } = useI18n();
    const nameOf = useName();
    const { errors, setErrors, busy, sender } = useFileSend(url);
    const [chosen, setChosen] = useState('');
    const [number, setNumber] = useState('');
    const [issued, setIssued] = useState<FieldResult<string>>({
        value: null,
        text: '',
    });
    // A new key empties the date box and the upload card after a document is saved.
    const [round, setRound] = useState(0);
    const code = renews?.typeCode ?? chosen;
    const type = types.find((one) => one.code === code);
    const accept = type?.accepts ?? DEFAULT_ACCEPT;
    const takesPdf = accept.includes('application/pdf');
    const formats = accept
        .map((mime) => ({ 'image/jpeg': 'JPG', 'image/png': 'PNG' })[mime])
        .filter(Boolean)
        .concat(takesPdf ? ['PDF'] : [])
        .join(', ');

    const values = (): Extra | null => {
        if (!type) {
            setErrors({ type: t('doctors.document.choose_type') });

            return null;
        }

        if (issued.error) {
            setErrors({ issued_on: issued.error });

            return null;
        }

        return {
            type: type.code,
            ...(type.hasNumber && number.trim() !== ''
                ? { number: number.trim() }
                : {}),
            ...(issued.value ? { issued_on: issued.value } : {}),
            ...(renews ? { replaces_id: renews.id } : {}),
        };
    };

    return (
        <div className="flex flex-col gap-4">
            {renews ? null : (
                <FormField
                    id={`${idPrefix}-type`}
                    label={t('doctors.document.type')}
                    error={errors.type}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={chosen}
                            disabled={busy}
                            placeholder={t('doctors.document.choose_type')}
                            onChange={(event) => {
                                setChosen(event.target.value);
                                setErrors({});
                            }}
                            options={types.map((one) => ({
                                value: one.code,
                                label: one.isRequired
                                    ? t('doctors.document.type_required', {
                                          name: nameOf(one.name),
                                      })
                                    : nameOf(one.name),
                            }))}
                        />
                    )}
                </FormField>
            )}
            {type?.hasNumber ? (
                <FormField
                    id={`${idPrefix}-number`}
                    label={t('doctors.document.number')}
                    error={errors.number}
                    optional
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={60}
                            autoComplete="off"
                            disabled={busy}
                            value={number}
                            onChange={(event) => setNumber(event.target.value)}
                        />
                    )}
                </FormField>
            ) : null}
            {type ? (
                <FormField
                    id={`${idPrefix}-issued`}
                    label={t('doctors.document.issued_on')}
                    error={errors.issued_on}
                    optional
                >
                    {(control) => (
                        <DateInput
                            key={round}
                            {...control}
                            min="1950-01-01"
                            disabled={busy}
                            onValueChange={setIssued}
                        />
                    )}
                </FormField>
            ) : null}
            <FileUpload
                key={`upload-${round}`}
                label={t('doctors.document.add')}
                hint={t(
                    takesPdf
                        ? 'doctors.document.hint_pdf'
                        : 'doctors.document.hint',
                    {
                        formats,
                        photos: limits.maxPictures,
                        mb: limits.pdfMaxMb,
                        pages: limits.pdfMaxPages,
                    },
                )}
                accept={accept}
                disabled={!type}
                maxBytes={limits.pictureMaxMb * MB}
                targetBytes={SCAN_TARGET}
                error={errors.files}
                upload={sender('files', values)}
                onUploaded={() => {
                    setChosen('');
                    setNumber('');
                    setIssued({ value: null, text: '' });
                    setRound((count) => count + 1);
                }}
            />
            <p className="text-caption-regular text-text-secondary">
                {t('doctors.document.iphone')}
            </p>
        </div>
    );
}
