import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import { useI18n } from '@/i18n';
import { formatDateTime } from '@/utils/format';
import { router } from '@inertiajs/react';
import { useId, useRef, useState } from 'react';

export type ProcurementAttachment = {
    id: number;
    original_name: string;
    mime: string;
    size_bytes: number;
    uploaded_by: string | null;
    created_at: string | null;
    url: string;
};
export type ProcurementAttachments = { items: ProcurementAttachment[]; can_manage: boolean; upload_url?: string };

const formatSize = (bytes: number) => {
    if (bytes < 1024) return `${bytes} B`;
    return bytes < 1024 * 1024 ? `${Math.round(bytes / 1024)} KB` : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};
const typeLabel = (mime: string) => (mime.split('/')[1] ?? mime).toUpperCase();

/** Attachments of one purchasing document. Type, size and count rules are enforced by the server. */
export default function ProcurementAttachmentsPanel({ attachments }: { attachments: ProcurementAttachments }) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const headingId = useId();
    const input = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const manage = attachments.can_manage;

    const options = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setErrors([]);
        },
        onError: (bag: Record<string, string>) => setErrors([...new Set(Object.values(bag))]),
        onFinish: () => {
            setBusy(false);
            if (input.current) input.current.value = '';
        },
    };
    const upload = (file: File | undefined) => {
        if (file && attachments.upload_url) router.post(attachments.upload_url, { file }, { ...options, forceFormData: true });
    };
    const remove = async (file: ProcurementAttachment) => {
        if (await confirm({ title: t('patt.removeTitle'), description: t('patt.removeHint').replace('{name}', file.original_name), confirmLabel: t('patt.remove') })) {
            router.delete(`/procurement/attachments/${file.id}`, options);
        }
    };

    return (
        <section aria-labelledby={headingId} className="surface-card mb-6 p-5">
            <h2 id={headingId} className="mb-3 text-sm font-semibold text-ink">
                {t('patt.title')}
            </h2>
            {errors.length > 0 && (
                <Alert tone="danger" className="mb-3">
                    {errors.join(' ')}
                </Alert>
            )}
            {attachments.items.length === 0 ? (
                <p className="text-sm text-ink-muted">{t('patt.empty')}</p>
            ) : (
                <ul className="divide-y divide-line text-sm">
                    {attachments.items.map((file) => (
                        <li key={file.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                            <div className="min-w-0">
                                <a href={file.url} target="_blank" rel="noopener noreferrer" className="font-medium break-all text-ink underline hover:text-accent">
                                    <bdi>{file.original_name}</bdi>
                                </a>
                                <p className="text-xs text-ink-muted">
                                    <bdi dir="ltr">
                                        {typeLabel(file.mime)} · {formatSize(file.size_bytes)}
                                    </bdi>
                                    {file.uploaded_by ? ` · ${file.uploaded_by}` : ''}
                                    {file.created_at ? ` · ${formatDateTime(file.created_at)}` : ''}
                                </p>
                            </div>
                            {manage && (
                                <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => remove(file)} aria-label={t('patt.removeLabel').replace('{name}', file.original_name)}>
                                    {t('patt.remove')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {manage && attachments.upload_url && (
                <div className="mt-4">
                    <input
                        ref={input}
                        type="file"
                        accept="application/pdf,image/jpeg,image/png,image/webp"
                        className="sr-only"
                        tabIndex={-1}
                        aria-hidden="true"
                        onChange={(e) => upload(e.target.files?.[0])}
                    />
                    <Button type="button" size="sm" variant="secondary" loading={busy} loadingText={t('patt.uploading')} onClick={() => input.current?.click()}>
                        {t('patt.upload')}
                    </Button>
                    <p className="mt-1 text-xs text-ink-muted">{t('patt.hint')}</p>
                </div>
            )}
        </section>
    );
}
