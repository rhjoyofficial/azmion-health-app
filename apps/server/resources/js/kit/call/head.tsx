// The top of a call page: with whom, when, and the way back. The doctor's face and number stand here long before the call begins.
import { Head } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { Avatar } from '@/kit/display/avatar';
import { DateText } from '@/kit/display/text';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { CallPage } from '@/types/calls-pages';

export function doctorName(
    { doctor }: Pick<CallPage, 'doctor'>,
    fallback: string,
): string {
    return doctor.name === null
        ? fallback
        : [doctor.title, doctor.name].filter(Boolean).join(' ');
}

/** On a phone it makes room for the picture and the buttons while somebody is in the call. */
export function CallHead({
    page,
    title,
    isInside,
}: {
    page: CallPage;
    title: string;
    isInside: boolean;
}) {
    const { t } = useI18n();
    const { doctor, patient, consult } = page;
    const isDoctor = page.role === 'doctor';
    const name = isDoctor
        ? (patient.name ?? t('call.role.patient'))
        : doctorName(page, t('call.role.doctor'));
    const facts = isDoctor
        ? [
              patient.age === null
                  ? null
                  : t('call.age', { years: patient.age }),
              patient.sex === null ? null : t(`call.sex.${patient.sex}`),
          ]
        : [
              doctor.bmdcNumber === null
                  ? null
                  : t('call.bmdc', { number: doctor.bmdcNumber }),
              patient.name === null
                  ? null
                  : t('call.for', { name: patient.name }),
          ];

    return (
        <>
            <Head title={title} />
            {/* A load of its own, never a visit: the rules of this page about camera and line go with it. */}
            <a
                href={page.urls.back}
                className={cn(
                    'inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline',
                    isInside && 'max-md:hidden',
                )}
            >
                <Icon icon={ArrowLeft} size="sm" />
                {t('call.back')}
            </a>
            <div
                className={cn(
                    'flex min-w-0 items-center gap-4',
                    isInside && 'max-md:hidden',
                )}
            >
                <Avatar
                    name={name}
                    src={isDoctor ? null : doctor.photoSmallUrl}
                    size="l"
                />
                <div className="min-w-0">
                    <p className="text-h2 break-words text-text-primary">
                        {name}
                    </p>
                    <p className="text-body break-words text-text-secondary">
                        {facts.filter(Boolean).join(' · ')}
                    </p>
                    {consult.isInstant || consult.startsAt === null ? null : (
                        <p className="text-body text-text-secondary">
                            <DateText
                                value={consult.startsAt}
                                mode="datetime"
                            />
                        </p>
                    )}
                </div>
            </div>
        </>
    );
}
