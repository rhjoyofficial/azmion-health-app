// FileUpload 44:550: Idle, Uploading, Compress preview, Done, Error (plus a short "reducing" step).
// A photo above `targetBytes` is reduced in the browser, shown with both sizes, and sent only after
// the person confirms (or chooses the original). PDFs and small photos go straight up. The caller
// owns the request: `upload(file, { onProgress, signal })` (the real route and server checks are
// WP-18 with FileStore). Client checks are hints; the server is the rule.
//
// FileUploadView draws one state and nothing else (the gallery shows every state with it);
// FileUpload runs the steps.
import {
    CircleAlert,
    CircleCheck,
    FileText,
    RotateCcw,
    Upload,
    X,
} from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import type { DragEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { Progress, Spinner } from '@/kit/feedback/spinner';
import { Icon } from '@/kit/icons/icon';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { FieldError } from './form-field';
import { formatBytes } from './parse';
import { reduceImage } from './reduce-image';

export const DEFAULT_ACCEPT = ['application/pdf', 'image/jpeg', 'image/png'];

export type FileUploadState =
    | { kind: 'idle' }
    | { kind: 'reducing'; fileName: string }
    | { kind: 'uploading'; fileName: string; loaded: number; total: number }
    | {
          kind: 'preview';
          fileName: string;
          originalBytes: number;
          reducedBytes: number;
          previewUrl?: string;
      }
    | { kind: 'done'; fileName: string; bytes: number }
    | { kind: 'error'; fileName?: string; message: string; canRetry: boolean };

export type FileUploadViewProps = {
    state: FileUploadState;
    /** The drop area's title, for example "Add a report or photo". */
    label?: string;
    /** What may be added, for example "PDF, JPG or PNG. Photos are reduced before upload." */
    hint?: string;
    accept?: string[];
    disabled?: boolean;
    /** A server message for this field (shown under the card). */
    error?: string;
    onPick?: (file: File) => void;
    onCancel?: () => void;
    onConfirm?: () => void;
    onUseOriginal?: () => void;
    onRemove?: () => void;
    onRetry?: () => void;
    className?: string;
};

const card =
    'flex w-full max-w-sm items-start gap-3 rounded-lg border bg-surface-card p-4';

export function FileUploadView({
    state,
    label,
    hint,
    accept = DEFAULT_ACCEPT,
    disabled = false,
    error,
    onPick,
    onCancel,
    onConfirm,
    onUseOriginal,
    onRemove,
    onRetry,
    className,
}: FileUploadViewProps) {
    const { t, digits } = useI18n();
    const picker = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);
    const id = `upload-${useId()}`;
    // A refusal the card says already is not said again below it.
    const below =
        state.kind === 'error' && state.message === error ? undefined : error;
    const errorId = below ? `${id}-error` : undefined;
    const bytes = (n: number) => formatBytes(n, digits);

    const drop = (event: DragEvent) => {
        event.preventDefault();
        setDragging(false);
        const file = event.dataTransfer.files[0];

        if (file && !disabled) {
            onPick?.(file);
        }
    };

    let body;
    switch (state.kind) {
        case 'idle':
            body = (
                <button
                    type="button"
                    disabled={disabled}
                    aria-describedby={errorId}
                    onClick={() => picker.current?.click()}
                    onDragOver={(event) => {
                        event.preventDefault();
                        setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={drop}
                    className={cn(
                        'flex w-full max-w-sm flex-col items-center gap-2 rounded-lg border-2 border-dashed px-4 py-6 text-center transition-colors disabled:cursor-not-allowed disabled:border-border-default disabled:bg-surface-sunken motion-reduce:transition-none',
                        dragging || error
                            ? dragging
                                ? 'border-border-focus bg-surface-primary-subtle-hover'
                                : 'border-border-danger bg-surface-primary-subtle'
                            : 'border-border-primary-subtle bg-surface-primary-subtle hover:border-border-focus',
                    )}
                >
                    <Icon
                        icon={Upload}
                        tone={disabled ? 'current' : 'primary'}
                        className={disabled ? 'text-text-disabled' : undefined}
                    />
                    <span
                        className={cn(
                            'text-body-strong',
                            disabled ? 'text-text-disabled' : 'text-text-link',
                        )}
                    >
                        {label ?? t('forms.file.add')}
                    </span>
                    <span
                        className={cn(
                            'text-caption-regular',
                            disabled
                                ? 'text-text-disabled'
                                : 'text-text-secondary',
                        )}
                    >
                        {hint ?? t('forms.file.hint')}
                    </span>
                </button>
            );
            break;
        case 'reducing':
            body = (
                <div className={cn(card, 'border-border-default')}>
                    <Spinner decorative />
                    <p role="status" className="text-body text-text-primary">
                        {t('forms.file.reducing', { name: state.fileName })}
                    </p>
                </div>
            );
            break;
        case 'uploading': {
            const percent =
                state.total > 0
                    ? Math.round((state.loaded / state.total) * 100)
                    : 0;
            body = (
                <div className={cn(card, 'border-border-default')}>
                    <Icon icon={FileText} tone="primary" />
                    <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                        <p className="truncate text-body-strong text-text-primary">
                            {state.fileName}
                        </p>
                        <Progress
                            value={percent}
                            label={t('forms.file.uploading', {
                                name: state.fileName,
                            })}
                        />
                        <p className="text-caption-regular text-text-secondary">
                            {t('forms.file.progress', {
                                percent,
                                done: bytes(state.loaded),
                                total: bytes(state.total),
                            })}
                        </p>
                    </div>
                    {onCancel ? (
                        <IconButton
                            icon={X}
                            label={t('forms.file.cancel')}
                            onClick={onCancel}
                            tooltip={false}
                        />
                    ) : null}
                </div>
            );
            break;
        }
        case 'preview':
            body = (
                <div
                    className={cn(card, 'flex-col border-border-default')}
                    role="group"
                    aria-label={state.fileName}
                >
                    <div className="flex items-start gap-3">
                        {state.previewUrl ? (
                            <img
                                src={state.previewUrl}
                                alt={t('forms.file.preview_alt')}
                                className="size-14 shrink-0 rounded-md object-cover"
                            />
                        ) : (
                            <span
                                aria-hidden
                                className="size-14 shrink-0 rounded-md bg-surface-sunken"
                            />
                        )}
                        <div className="flex min-w-0 flex-col gap-0.5">
                            <p className="truncate text-body-strong text-text-primary">
                                {state.fileName}
                            </p>
                            <p
                                role="status"
                                className="text-caption-regular text-text-secondary"
                            >
                                {t('forms.file.reduced', {
                                    from: bytes(state.originalBytes),
                                    to: bytes(state.reducedBytes),
                                })}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button size="sm" onClick={onConfirm}>
                            {t('forms.file.upload')}
                        </Button>
                        <Button
                            size="sm"
                            variant="secondary"
                            onClick={onUseOriginal}
                        >
                            {t('forms.file.use_original')}
                        </Button>
                    </div>
                </div>
            );
            break;
        case 'done':
            body = (
                <div className={cn(card, 'border-border-default')}>
                    <Icon icon={FileText} tone="primary" />
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <p className="truncate text-body-strong text-text-primary">
                            {state.fileName}
                        </p>
                        <p
                            role="status"
                            className="text-caption-regular text-text-secondary"
                        >
                            {t('forms.file.done', { size: bytes(state.bytes) })}
                        </p>
                    </div>
                    <Icon icon={CircleCheck} className="text-text-success" />
                    {onRemove ? (
                        <IconButton
                            icon={X}
                            label={t('forms.file.remove', {
                                name: state.fileName,
                            })}
                            onClick={onRemove}
                            tooltip={false}
                            className="-my-2.5 -mr-2.5"
                        />
                    ) : null}
                </div>
            );
            break;
        case 'error':
            body = (
                <div
                    className={cn(
                        card,
                        'border-border-danger bg-surface-danger-subtle',
                    )}
                >
                    <Icon icon={CircleAlert} className="text-text-danger" />
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        {state.fileName ? (
                            <p className="truncate text-body-strong text-text-primary">
                                {state.fileName}
                            </p>
                        ) : null}
                        <p
                            role="alert"
                            className="text-caption-regular text-text-danger"
                        >
                            {digits === 'bangla'
                                ? applyDigits(state.message, 'bangla')
                                : state.message}
                        </p>
                        <div className="mt-2 flex flex-wrap gap-2">
                            {state.canRetry && onRetry ? (
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    icon={RotateCcw}
                                    onClick={onRetry}
                                >
                                    {t('forms.file.retry')}
                                </Button>
                            ) : null}
                            {onRemove ? (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={onRemove}
                                >
                                    {t('forms.file.choose_another')}
                                </Button>
                            ) : null}
                        </div>
                    </div>
                </div>
            );
            break;
    }

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            {body}
            <input
                ref={picker}
                type="file"
                hidden
                accept={accept.join(',')}
                onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.target.value = '';

                    if (file) {
                        onPick?.(file);
                    }
                }}
            />
            <FieldError id={errorId}>{below}</FieldError>
        </div>
    );
}

export type UploadFn = (
    file: File,
    options: {
        onProgress: (loaded: number, total: number) => void;
        signal: AbortSignal;
    },
) => Promise<void>;

/**
 * What `upload` rejects with when the network was not the trouble: `message` is shown on the card. Any other error is taken
 * for a network fault. `canRetry` only when the same file can work the next time.
 */
export class UploadRefused extends Error {
    readonly canRetry: boolean;

    constructor(message: string, canRetry = false) {
        super(message);
        this.name = 'UploadRefused';
        this.canRetry = canRetry;
    }
}

export type FileUploadProps = Omit<
    FileUploadViewProps,
    | 'state'
    | 'onPick'
    | 'onCancel'
    | 'onConfirm'
    | 'onUseOriginal'
    | 'onRemove'
    | 'onRetry'
> & {
    upload: UploadFn;
    /** Largest file sent (bytes); default 10 MB. */
    maxBytes?: number;
    /** A photo above this size is reduced first (bytes); default 1 MB. */
    targetBytes?: number;
    /** Called after a successful upload with the file that was sent. */
    onUploaded?: (file: File) => void;
    onRemove?: () => void;
    /** Image reducer; tests pass a stand-in (jsdom has no canvas). */
    reduce?: (file: File, targetBytes: number) => Promise<Blob>;
};

function jpegName(name: string): string {
    return name.replace(/\.[^.]+$/, '') + '.jpg';
}

export function FileUpload({
    upload,
    maxBytes = 10 * 1024 * 1024,
    targetBytes = 1024 * 1024,
    accept = DEFAULT_ACCEPT,
    onUploaded,
    onRemove,
    reduce = reduceImage,
    ...view
}: FileUploadProps) {
    const { t, digits } = useI18n();
    const [state, setState] = useState<FileUploadState>({ kind: 'idle' });
    const pending = useRef<{ original: File; reduced: File } | null>(null);
    const lastSent = useRef<File | null>(null);
    const request = useRef<AbortController | null>(null);

    const previewUrl = state.kind === 'preview' ? state.previewUrl : undefined;
    useEffect(
        () => () => {
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
            }
        },
        [previewUrl],
    );
    useEffect(() => () => request.current?.abort(), []);

    const tooLarge = (file: File) =>
        setState({
            kind: 'error',
            fileName: file.name,
            message: t('forms.file.too_large', {
                max: formatBytes(maxBytes, digits),
            }),
            canRetry: false,
        });

    const send = async (file: File) => {
        if (file.size > maxBytes) {
            tooLarge(file);

            return;
        }

        const controller = new AbortController();
        request.current = controller;
        lastSent.current = file;
        setState({
            kind: 'uploading',
            fileName: file.name,
            loaded: 0,
            total: file.size,
        });

        try {
            await upload(file, {
                signal: controller.signal,
                onProgress: (loaded, total) =>
                    setState((now) =>
                        now.kind === 'uploading'
                            ? { ...now, loaded, total }
                            : now,
                    ),
            });
            setState({ kind: 'done', fileName: file.name, bytes: file.size });
            onUploaded?.(file);
        } catch (error) {
            const refused = error instanceof UploadRefused ? error : null;

            setState(
                controller.signal.aborted
                    ? { kind: 'idle' }
                    : {
                          kind: 'error',
                          fileName: file.name,
                          message: refused?.message ?? t('forms.file.failed'),
                          canRetry: refused?.canRetry ?? true,
                      },
            );
        }
    };

    const pick = async (file: File) => {
        if (!accept.includes(file.type)) {
            setState({
                kind: 'error',
                fileName: file.name,
                message: t('forms.file.type_not_allowed'),
                canRetry: false,
            });

            return;
        }

        if (!file.type.startsWith('image/') || file.size <= targetBytes) {
            await send(file);

            return;
        }

        setState({ kind: 'reducing', fileName: file.name });

        let blob: Blob;
        try {
            blob = await reduce(file, targetBytes);
        } catch {
            // A photo the browser cannot draw still goes as it is; the server checks it.
            blob = file;
        }

        if (blob.size >= file.size) {
            await send(file);

            return;
        }

        const reduced = new File([blob], jpegName(file.name), {
            type: 'image/jpeg',
        });
        pending.current = { original: file, reduced };
        setState({
            kind: 'preview',
            fileName: file.name,
            originalBytes: file.size,
            reducedBytes: reduced.size,
            previewUrl:
                typeof URL.createObjectURL === 'function'
                    ? URL.createObjectURL(reduced)
                    : undefined,
        });
    };

    return (
        <FileUploadView
            {...view}
            accept={accept}
            state={state}
            onPick={(file) => void pick(file)}
            onCancel={() => request.current?.abort()}
            onConfirm={() => {
                if (pending.current) {
                    void send(pending.current.reduced);
                }
            }}
            onUseOriginal={() => {
                if (pending.current) {
                    void send(pending.current.original);
                }
            }}
            onRetry={() => {
                if (lastSent.current) {
                    void send(lastSent.current);
                }
            }}
            onRemove={() => {
                pending.current = null;
                lastSent.current = null;
                setState({ kind: 'idle' });
                onRemove?.();
            }}
        />
    );
}
