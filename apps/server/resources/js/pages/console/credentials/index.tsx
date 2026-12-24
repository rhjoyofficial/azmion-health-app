// DC-26, the own documents after the approval (plan-WP-11 decisions 16, 20): what is accepted and
// until when, a renewal beside the accepted document, and what is missing. A renewal never takes the
// accepted document away; a reviewer decides.
import { Head } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import {
    OwnCredentials,
    takesNextPicture,
} from '@/kit/doctors/own-credentials';
import { ConsentDueBanner, OwnCard, useName } from '@/kit/doctors/own-parts';
import { DocumentUpload, NextPicture } from '@/kit/doctors/own-upload';
import { Alert } from '@/kit/feedback/alert';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { CredentialsPageProps } from '@/types/doctors-pages';

export default function Credentials({
    consentDueUrl,
    credentials,
    missingDocuments,
    documentTypes,
    limits,
    actions,
}: CredentialsPageProps) {
    const { t, digits, grouping } = useI18n();
    const nameOf = useName();
    const [renewing, setRenewing] = useState<string | null>(null);

    return (
        <AuthWorkArea
            surface="console"
            title={t('doctors.credentials.title')}
            activeKey="credentials"
        >
            <Head title={t('doctors.credentials.title')} />
            <div className="flex flex-col gap-5">
                <ConsentDueBanner url={consentDueUrl} />
                {missingDocuments.length > 0 ? (
                    <Alert
                        tone="warning"
                        title={t('doctors.document.missing_title')}
                        className="max-w-2xl"
                    >
                        <ul className="list-disc pl-5">
                            {missingDocuments.map((one) => (
                                <li key={one.typeCode}>
                                    {nameOf(one.typeName)}
                                </li>
                            ))}
                        </ul>
                    </Alert>
                ) : null}
                <OwnCard
                    title={t('doctors.credentials.list')}
                    description={t('doctors.credentials.list_text')}
                >
                    <OwnCredentials credentials={credentials}>
                        {(credential) => (
                            <>
                                {credential.isDueSoon &&
                                credential.expiresOn ? (
                                    <Alert
                                        tone="warning"
                                        title={t('doctors.credentials.due', {
                                            date: formatDate(
                                                credential.expiresOn,
                                                { digits, grouping },
                                            ),
                                        })}
                                    />
                                ) : null}
                                {credential.canRenew ? (
                                    renewing === credential.id ? (
                                        <DocumentUpload
                                            url={actions.upload}
                                            types={documentTypes}
                                            limits={limits}
                                            renews={{
                                                id: credential.id,
                                                typeCode: credential.typeCode,
                                            }}
                                            idPrefix={`renew-${credential.id}`}
                                        />
                                    ) : documentTypes.some(
                                          (type) =>
                                              type.code === credential.typeCode,
                                      ) ? (
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            icon={RefreshCw}
                                            className="self-start"
                                            aria-label={t(
                                                'doctors.credentials.renew_named',
                                                {
                                                    name: nameOf(
                                                        credential.typeName,
                                                    ),
                                                },
                                            )}
                                            onClick={() =>
                                                setRenewing(credential.id)
                                            }
                                        >
                                            {t('doctors.credentials.renew')}
                                        </Button>
                                    ) : null
                                ) : null}
                                {takesNextPicture(
                                    credential,
                                    limits.maxPictures,
                                ) ? (
                                    <NextPicture
                                        key={credential.files.length}
                                        url={actions.upload}
                                        credentialId={credential.id}
                                        typeCode={credential.typeCode}
                                        limits={limits}
                                    />
                                ) : null}
                            </>
                        )}
                    </OwnCredentials>
                </OwnCard>
                <OwnCard
                    title={t('doctors.document.add_title')}
                    description={t('doctors.credentials.add_text')}
                >
                    <DocumentUpload
                        url={actions.upload}
                        types={documentTypes}
                        limits={limits}
                    />
                </OwnCard>
            </div>
        </AuthWorkArea>
    );
}
