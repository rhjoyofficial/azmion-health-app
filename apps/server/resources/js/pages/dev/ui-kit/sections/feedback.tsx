// Gallery section of group B (plan-WP-06 rows 29 to 36, R15): dialogs, sheet, toast, banner,
// alert, emergency, tooltip, error page, every state. Component words come from the feedback
// namespace; the sample texts below are gallery-only, in both languages (switch in the toolbar).
import {
    CalendarClock,
    Camera,
    ChevronRight,
    FileText,
    Image,
    ShieldAlert,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import type { AlertTone } from '@/kit/feedback/alert';
import { Banner, OfflineBanner } from '@/kit/feedback/banner';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Dialog } from '@/kit/feedback/dialog';
import { EmergencyBlock, EmergencyButton } from '@/kit/feedback/emergency';
import { ErrorPage } from '@/kit/feedback/error-page';
import type { ErrorStatus } from '@/kit/feedback/error-page';
import { Sheet } from '@/kit/feedback/sheet';
import { toast } from '@/kit/feedback/toast';
import { Tooltip } from '@/kit/feedback/tooltip';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';

const samples = {
    en: {
        infoTitle: 'Why we ask for your age',
        infoBody:
            'Doctors need your age to choose the right medicine and dose.',
        longTitle: 'How we keep your records',
        longBody:
            'Your records stay in Bangladesh, are encrypted, and only the doctors you consult can open them. ',
        confirmTitle: 'Reschedule this consult?',
        confirmBody:
            'Your new time is 06/12/2026, 11:00. The doctor will see the change.',
        confirmAction: 'Reschedule',
        back: 'Back',
        dangerTitle: 'Cancel this consult?',
        dangerBody:
            '300৳ goes back to your bKash within 3 working days. This cannot be undone.',
        dangerAction: 'Cancel consult',
        keep: 'Keep it',
        reasonTitle: 'Open this record in an emergency?',
        reasonBody:
            'Emergency access is recorded with your name and reason, and the patient is told.',
        reasonAction: 'Open record',
        busyTitle: 'Pay 300৳ now?',
        busyAction: 'Pay',
        sheetTitle: 'Add to your health vault',
        photo: 'Take a photo',
        gallery: 'Choose from gallery',
        pdf: 'Upload a PDF',
        neutral: 'Link copied',
        success: 'Prescription saved to your vault',
        error: 'Could not send. Will try again.',
        undo: 'Undo',
        retry: 'Retry',
        infoBannerTitle: 'New: family profiles',
        infoBannerBody: 'Add your parents and children to book for them.',
        infoBannerAction: 'Add family',
        serviceAction: 'Switch to audio',
        alertTitle: 'Alert title',
        alertBody: 'Alert body text goes here.',
        tooltip: 'Saved on this device only',
        tooltipTarget: 'Status',
        open: 'Open',
        openLong: 'Open long',
        offlineNote:
            'The live offline banner appears below when this device goes offline.',
    },
    bn: {
        infoTitle: 'কেন আপনার বয়স জানতে চাই',
        infoBody: 'সঠিক ওষুধ ও মাত্রা ঠিক করতে ডাক্তারের আপনার বয়স জানা দরকার।',
        longTitle: 'আপনার রেকর্ড আমরা কীভাবে রাখি',
        longBody:
            'আপনার রেকর্ড বাংলাদেশেই থাকে, এনক্রিপ্ট করা থাকে, আর শুধু আপনার দেখানো ডাক্তাররাই খুলতে পারেন। ',
        confirmTitle: 'পরামর্শের সময় বদলাবেন?',
        confirmBody: 'আপনার নতুন সময় 06/12/2026, 11:00। ডাক্তার পরিবর্তনটি দেখবেন।',
        confirmAction: 'সময় বদলান',
        back: 'ফিরে যান',
        dangerTitle: 'পরামর্শ বাতিল করবেন?',
        dangerBody:
            '300৳ 3 কর্মদিবসের মধ্যে আপনার বিকাশে ফেরত যাবে। এটি আর ফেরানো যাবে না।',
        dangerAction: 'পরামর্শ বাতিল করুন',
        keep: 'রেখে দিন',
        reasonTitle: 'জরুরি অবস্থায় এই রেকর্ড খুলবেন?',
        reasonBody: 'জরুরি প্রবেশ আপনার নাম ও কারণসহ লেখা থাকে, আর রোগীকে জানানো হয়।',
        reasonAction: 'রেকর্ড খুলুন',
        busyTitle: 'এখন 300৳ পরিশোধ করবেন?',
        busyAction: 'পরিশোধ করুন',
        sheetTitle: 'আপনার হেলথ ভল্টে যোগ করুন',
        photo: 'ছবি তুলুন',
        gallery: 'গ্যালারি থেকে নিন',
        pdf: 'পিডিএফ আপলোড করুন',
        neutral: 'লিংক কপি হয়েছে',
        success: 'প্রেসক্রিপশন আপনার ভল্টে সংরক্ষিত হয়েছে',
        error: 'পাঠানো যায়নি। আবার চেষ্টা করা হবে।',
        undo: 'ফিরিয়ে নিন',
        retry: 'আবার চেষ্টা',
        infoBannerTitle: 'নতুন: পরিবারের প্রোফাইল',
        infoBannerBody: 'বাবা-মা ও সন্তানদের যোগ করুন, তাদের জন্য বুক করুন।',
        infoBannerAction: 'পরিবার যোগ করুন',
        serviceAction: 'অডিওতে যান',
        alertTitle: 'সতর্কবার্তার শিরোনাম',
        alertBody: 'সতর্কবার্তার বিস্তারিত এখানে।',
        tooltip: 'শুধু এই ডিভাইসে সংরক্ষিত',
        tooltipTarget: 'অবস্থা',
        open: 'খুলুন',
        openLong: 'লম্বা লেখা খুলুন',
        offlineNote: 'এই ডিভাইস অফলাইনে গেলে আসল অফলাইন ব্যানার নিচে দেখা যাবে।',
    },
};

const alertTones: AlertTone[] = ['danger', 'warning', 'info', 'ai', 'success'];
const errorStatuses: ErrorStatus[] = [403, 404, 419, 422, 429, 500, 503];

type OpenOverlay =
    | 'info'
    | 'long'
    | 'confirm'
    | 'danger'
    | 'reason'
    | 'busy'
    | 'sheet'
    | null;

function Row({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3 border-b border-border-default py-5">
            <h3 className="text-overline text-text-secondary">{title}</h3>
            <div className="flex flex-wrap items-start gap-3">{children}</div>
        </div>
    );
}

const nothing = () => undefined;

export default function FeedbackSection() {
    const { locale } = useI18n();
    const copy = samples[locale];
    const [open, setOpen] = useState<OpenOverlay>(null);
    const [busy, setBusy] = useState(false);

    const close = (next: boolean) => {
        if (!next) {
            setOpen(null);
        }
    };
    const done = () => {
        setOpen(null);
        toast.success(copy.success);
    };

    return (
        <div className="flex flex-col">
            <Row title="Dialog (Info): short, long content scroll">
                <Button variant="secondary" onClick={() => setOpen('info')}>
                    {copy.open}
                </Button>
                <Button variant="secondary" onClick={() => setOpen('long')}>
                    {copy.openLong}
                </Button>
                <Dialog
                    open={open === 'info'}
                    onOpenChange={close}
                    title={copy.infoTitle}
                    description={copy.infoBody}
                />
                <Dialog
                    open={open === 'long'}
                    onOpenChange={close}
                    title={copy.longTitle}
                >
                    {Array.from({ length: 12 }, (_, index) => (
                        <p key={index} className="mb-3">
                            {copy.longBody.repeat(3)}
                        </p>
                    ))}
                </Dialog>
            </Row>

            <Row title="ConfirmDialog: confirm, danger, reason required (invalid until 10 characters), busy">
                <Button variant="secondary" onClick={() => setOpen('confirm')}>
                    {copy.confirmAction}
                </Button>
                <Button variant="danger" onClick={() => setOpen('danger')}>
                    {copy.dangerAction}
                </Button>
                <Button
                    variant="secondary"
                    icon={ShieldAlert}
                    onClick={() => setOpen('reason')}
                >
                    {copy.reasonAction}
                </Button>
                <Button variant="secondary" onClick={() => setOpen('busy')}>
                    {copy.busyAction}
                </Button>
                <ConfirmDialog
                    open={open === 'confirm'}
                    onOpenChange={close}
                    icon={CalendarClock}
                    title={copy.confirmTitle}
                    description={copy.confirmBody}
                    confirmLabel={copy.confirmAction}
                    cancelLabel={copy.back}
                    onConfirm={done}
                />
                <ConfirmDialog
                    open={open === 'danger'}
                    onOpenChange={close}
                    tone="danger"
                    title={copy.dangerTitle}
                    description={copy.dangerBody}
                    confirmLabel={copy.dangerAction}
                    cancelLabel={copy.keep}
                    onConfirm={done}
                />
                <ConfirmDialog
                    open={open === 'reason'}
                    onOpenChange={close}
                    tone="danger"
                    icon={ShieldAlert}
                    title={copy.reasonTitle}
                    description={copy.reasonBody}
                    confirmLabel={copy.reasonAction}
                    reasonRequired={{ minLength: 10, maxLength: 500 }}
                    onConfirm={done}
                />
                <ConfirmDialog
                    open={open === 'busy'}
                    onOpenChange={close}
                    title={copy.busyTitle}
                    confirmLabel={copy.busyAction}
                    busy={busy}
                    onConfirm={() => {
                        setBusy(true);
                        window.setTimeout(() => {
                            setBusy(false);
                            done();
                        }, 2000);
                    }}
                />
            </Row>

            <Row title="Sheet: side sheet from 768 px, bottom sheet under 768 px">
                <Button variant="secondary" onClick={() => setOpen('sheet')}>
                    {copy.sheetTitle}
                </Button>
                <Sheet
                    open={open === 'sheet'}
                    onOpenChange={close}
                    title={copy.sheetTitle}
                >
                    <ul className="flex flex-col">
                        {[
                            { icon: Camera, label: copy.photo },
                            { icon: Image, label: copy.gallery },
                            { icon: FileText, label: copy.pdf },
                        ].map((item) => (
                            <li key={item.label}>
                                <button
                                    type="button"
                                    onClick={() => setOpen(null)}
                                    className="flex min-h-touch w-full items-center gap-3 border-b border-border-default bg-surface-card px-4 py-3 text-left text-body-strong text-text-primary hover:bg-surface-sunken"
                                >
                                    <Icon icon={item.icon} tone="primary" />
                                    <span className="flex-1">{item.label}</span>
                                    <Icon
                                        icon={ChevronRight}
                                        size="sm"
                                        tone="default"
                                    />
                                </button>
                            </li>
                        ))}
                    </ul>
                </Sheet>
            </Row>

            <Row title="Toast: neutral, success, error (with an action)">
                <Button
                    variant="secondary"
                    onClick={() =>
                        toast.show(copy.neutral, {
                            action: { label: copy.undo, onClick: nothing },
                        })
                    }
                >
                    {copy.neutral}
                </Button>
                <Button
                    variant="secondary"
                    onClick={() => toast.success(copy.success)}
                >
                    {copy.success}
                </Button>
                <Button
                    variant="secondary"
                    onClick={() =>
                        toast.error(copy.error, {
                            action: { label: copy.retry, onClick: nothing },
                        })
                    }
                >
                    {copy.error}
                </Button>
            </Row>

            <Row title="Banner: offline, AI unavailable, sandbox, call service down, info">
                <div className="grid w-full gap-3 md:grid-cols-2">
                    <Banner kind="offline" />
                    <Banner kind="ai_unavailable" />
                    <Banner kind="sandbox" />
                    <Banner
                        kind="call_service_down"
                        action={{ label: copy.serviceAction, onClick: nothing }}
                    />
                    <Banner
                        kind="info"
                        title={copy.infoBannerTitle}
                        message={copy.infoBannerBody}
                        action={{
                            label: copy.infoBannerAction,
                            onClick: nothing,
                        }}
                    />
                </div>
                <div className="flex w-full flex-col gap-1">
                    <p className="text-caption-regular text-text-secondary">
                        {copy.offlineNote}
                    </p>
                    <OfflineBanner />
                </div>
            </Row>

            <Row title="Alert: danger, warning, info, AI, success">
                <div className="grid w-full gap-3 md:grid-cols-2">
                    {alertTones.map((tone) => (
                        <Alert key={tone} tone={tone} title={copy.alertTitle}>
                            {copy.alertBody}
                        </Alert>
                    ))}
                </div>
            </Row>

            <Row title="Emergency button and block (999 in Latin digits)">
                <EmergencyButton />
                <EmergencyBlock
                    hospitalsHref="/dev/ui-kit"
                    className="max-w-sm"
                />
            </Row>

            <Row title="Tooltip: hover and keyboard focus">
                <Tooltip label={copy.tooltip}>
                    <Button variant="secondary">{copy.tooltipTarget}</Button>
                </Tooltip>
            </Row>

            <Row title="ErrorPage: 403, 404, 419, 422, 429, 500, 503 (compact form; the page form adds the code as h1)">
                <div className="grid w-full gap-3 md:grid-cols-2">
                    {errorStatuses.map((status) => (
                        <div
                            key={status}
                            className="flex flex-col rounded-md border border-border-default p-2"
                        >
                            <span className="text-caption text-text-secondary">
                                {status}
                            </span>
                            <ErrorPage
                                status={status}
                                compact
                                onReload={nothing}
                            />
                        </div>
                    ))}
                </div>
            </Row>
        </div>
    );
}
