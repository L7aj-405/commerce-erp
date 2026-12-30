import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { router } from '@inertiajs/react';
import { useState } from 'react';

/** Every server message of the errors bag (PUR-07 actions key them by document, field or line). */
export function ErrorsAlert({ errors, className = 'mb-4' }: { errors: Record<string, string>; className?: string }) {
    const messages = [...new Set(Object.values(errors))];
    if (messages.length === 0) return null;
    return (
        <Alert tone="danger" className={className}>
            <ul className="space-y-1">
                {messages.map((message) => (
                    <li key={message}>{message}</li>
                ))}
            </ul>
        </Alert>
    );
}

/** Destructive or compensating action posted with a reason (abandon, void, reverse an allocation). */
export function ReasonDialog({
    url,
    title,
    description,
    confirmLabel,
    required = true,
    onClose,
}: {
    url: string;
    title: string;
    description?: string;
    confirmLabel: string;
    required?: boolean;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [reason, setReason] = useState('');
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const ready = !required || reason.trim().length >= 3;

    const submit = () => {
        if (!ready) return;
        router.post(url, { reason: reason.trim() || null }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: (bag) => setErrors(bag as Record<string, string>),
            onSuccess: onClose,
        });
    };

    return (
        <Dialog
            open
            danger
            size="md"
            onClose={onClose}
            title={title}
            description={description}
            dismissible={!processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" variant="danger-solid" onClick={submit} disabled={!ready} loading={processing}>
                        {confirmLabel}
                    </Button>
                </div>
            }
        >
            <div className="space-y-3 px-4 py-4 sm:px-6">
                <ErrorsAlert errors={errors} className="" />
                <TextAreaField label={t('supplierReturns.reason')} required={required} maxLength={1000} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} />
            </div>
        </Dialog>
    );
}
