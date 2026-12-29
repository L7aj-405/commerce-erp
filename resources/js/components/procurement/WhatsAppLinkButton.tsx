import { contactJson } from '@/components/contacts/api';
import type { ContactRequestError } from '@/components/contacts/api';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useI18n } from '@/i18n';
import { router } from '@inertiajs/react';
import { useState } from 'react';

type Result = { available: boolean; link: string | null; url: string; expires_at: string };

/**
 * Asks the server for a click-to-chat link. The tab is opened on the click itself (popup blockers refuse one opened after
 * the request); when it cannot be, or there is no usable number, the dialog offers the link and the address to copy.
 */
export default function WhatsAppLinkButton({
    url,
    data = {},
    label,
    ariaLabel,
    disabled = false,
    describedBy,
}: {
    url: string;
    data?: Record<string, unknown>;
    label: string;
    ariaLabel?: string;
    disabled?: boolean;
    describedBy?: string;
}) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState<Result | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    const share = async () => {
        const tab = window.open('', '_blank');
        if (tab) tab.opener = null;
        setBusy(true);
        setError(null);
        setCopied(false);
        try {
            const payload = await contactJson<Result>(url, 'POST', data);
            if (tab && payload.available && payload.link) tab.location.href = payload.link;
            else {
                tab?.close();
                setResult(payload);
            }
            router.reload({ only: ['communications'] });
        } catch (caught) {
            tab?.close();
            const messages = Object.values((caught as ContactRequestError).errors ?? {}).flat();
            setError(messages.length > 0 ? messages.join(' ') : t('pcomm.whatsapp.failed'));
        } finally {
            setBusy(false);
        }
    };
    const copy = async (value: string) => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    };

    return (
        <>
            <Button type="button" size="sm" variant="secondary" loading={busy} disabled={disabled} onClick={share} aria-label={ariaLabel} aria-describedby={describedBy}>
                {label}
            </Button>
            {error && (
                <p role="alert" className="w-full text-xs text-danger">
                    {error}
                </p>
            )}
            {result && (
                <Dialog
                    open
                    size="sm"
                    onClose={() => setResult(null)}
                    title={t('pcomm.whatsapp.title')}
                    footer={
                        <div className="flex justify-end gap-2">
                            <Button type="button" variant="secondary" onClick={() => setResult(null)}>
                                {t('common.close')}
                            </Button>
                        </div>
                    }
                >
                    <div className="space-y-3 px-4 py-4 text-sm sm:px-6">
                        {!result.available && <Alert tone="warning">{t('pcomm.whatsapp.noNumber')}</Alert>}
                        {result.available && result.link && (
                            <a href={result.link} target="_blank" rel="noopener noreferrer" className="font-semibold text-ink underline hover:text-accent">
                                {t('pcomm.whatsapp.open')}
                            </a>
                        )}
                        <label className="block">
                            <span className="mb-1 block text-xs font-medium text-ink-muted">{t('pcomm.whatsapp.url')}</span>
                            <input readOnly dir="ltr" value={result.url} onFocus={(e) => e.target.select()} className="control-input w-full" />
                        </label>
                        <Button type="button" size="sm" onClick={() => copy(result.url)}>
                            {copied ? t('pcomm.whatsapp.copied') : t('pcomm.whatsapp.copy')}
                        </Button>
                    </div>
                </Dialog>
            )}
        </>
    );
}
