import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useToast } from '@/components/ui/toast';
import { useI18n } from '@/i18n';
import { posJson, type PosRequestError } from '@/pages/Pos/api';
import PosCustomerDialog from '@/pages/Pos/PosCustomerDialog';
import { newOperationId } from '@/utils/uuid';
import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { assignmentPayload, previewOf, type AssignmentSource, type CustomerAssignment, type CustomerPick } from './assignment';

/**
 * Identifies the customer of a confirmed "Client comptoir" order, from the order or from an
 * invoice draft: choose or fill in a customer (the shared picker and contact form), review, give
 * the reason, confirm. Nothing is written before the confirmation, which is a single request.
 *
 * Mount it only while open: each mounting is one operation (its id makes a retry harmless).
 */
export default function AssignCustomerDialog({
    assignment,
    source,
    invoiceId,
    onClose,
}: {
    assignment: CustomerAssignment;
    source: AssignmentSource;
    invoiceId?: number;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const toast = useToast();
    const [operationId] = useState(newOperationId);
    const [pick, setPick] = useState<CustomerPick | null>(null);
    const [picking, setPicking] = useState(true);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<string[]>([]);
    const [submitting, setSubmitting] = useState(false);
    const inFlight = useRef(false);

    const previewLabels = {
        name: t('cts.fullName'),
        company: t('cts.legalName'),
        contact: t('cts.contactPerson'),
        phone: t('cts.phone'),
        email: t('cts.email'),
        taxIdentifier: t('quotations.taxId'),
        address: t('quotations.billingAddress'),
    };

    async function confirm() {
        if (inFlight.current || !pick) return;
        if (reason.trim().length < 3) {
            setErrors([t('assign.reasonRequired')]);
            return;
        }
        inFlight.current = true;
        setSubmitting(true);
        setErrors([]);
        try {
            await posJson(assignment.submit_url, { body: assignmentPayload(pick, { operationId, reason, source, invoiceId }) });
            // A fresh page state: the invoice form must start again from the synchronized values.
            router.visit(window.location.pathname + window.location.search, {
                preserveState: false,
                preserveScroll: true,
                onSuccess: () => toast.success(t('assign.success')),
            });
        } catch (error) {
            const failure = error as PosRequestError;
            const messages = failure.status === 422 ? Object.values(failure.errors ?? {}).flat() : [];
            setErrors(messages.length > 0 ? [...new Set(messages)] : [t('assign.failed')]);
            setSubmitting(false);
            inFlight.current = false;
        }
    }

    return (
        <>
            <PosCustomerDialog
                open={picking}
                initialView={pick?.kind === 'new' || !assignment.can_select ? 'create' : 'search'}
                current={null}
                canCreate={assignment.can_create}
                canUpdate={false}
                attaching={false}
                onClose={() => (pick ? setPicking(false) : onClose())}
                onSelect={async () => false}
                onUpdated={async () => {}}
                onRemove={() => {}}
                selection={{
                    searchUrl: assignment.search_url,
                    title: t('assign.searchTitle'),
                    description: t('assign.searchHelp'),
                    hint: t('assign.searchHint'),
                    submitLabel: t('assign.continue'),
                    initialValues: pick?.kind === 'new' ? pick.values : undefined,
                    onPick: (next) => {
                        setPick(next);
                        setErrors([]);
                        setPicking(false);
                    },
                }}
            />

            {pick && (
                <Dialog
                    open={!picking}
                    onClose={() => !submitting && onClose()}
                    dismissible={!submitting}
                    size="md"
                    title={t('assign.confirmTitle')}
                    description={t('assign.explain')}
                    footer={
                        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:justify-end">
                            <Button variant="secondary" disabled={submitting} onClick={onClose}>
                                {t('pos.cancel')}
                            </Button>
                            <Button variant="outline" disabled={submitting} onClick={() => setPicking(true)}>
                                {t('assign.change')}
                            </Button>
                            <Button loading={submitting} loadingText={t('pos.saving')} onClick={() => void confirm()}>
                                {source === 'invoice' ? t('assign.confirmInvoice') : t('assign.confirm')}
                            </Button>
                        </div>
                    }
                >
                    <div className="space-y-4 px-4 py-4 text-sm sm:px-6">
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <dt className="text-ink-muted">{t('assign.order')}</dt>
                                <dd className="font-semibold text-ink">
                                    <bdi>{assignment.order_number}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-ink-muted">{t('assign.currentStatus')}</dt>
                                <dd className="font-semibold text-ink">{assignment.current_name ?? t('assign.statusAnonymous')}</dd>
                            </div>
                        </dl>

                        <section className="rounded-field border border-line bg-raised p-3">
                            <h3 className="text-[13px] font-semibold text-ink-muted">{pick.kind === 'new' ? t('assign.newCustomer') : t('assign.existingCustomer')}</h3>
                            <dl className="mt-2 space-y-1">
                                {previewOf(pick).map((row) => (
                                    <div key={row.field} className="flex flex-wrap justify-between gap-x-3">
                                        <dt className="text-ink-muted">{previewLabels[row.field]}</dt>
                                        <dd className="min-w-0 break-words whitespace-pre-line text-ink">
                                            <bdi>{row.value}</bdi>
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                            {pick.kind === 'new' && <p className="mt-2 text-[13px] text-ink-muted">{t('assign.newCustomerNote')}</p>}
                        </section>

                        <label className="block">
                            <span className="mb-1.5 block font-medium text-ink">{t('assign.reason')} *</span>
                            <textarea
                                data-autofocus
                                value={reason}
                                onChange={(event) => setReason(event.target.value)}
                                rows={2}
                                maxLength={2000}
                                placeholder={t('assign.reasonPlaceholder')}
                                className="control-base w-full px-3 py-2"
                            />
                        </label>

                        <div aria-live="assertive">
                            {errors.length > 0 && (
                                <Alert tone="danger" className="px-3 py-2">
                                    <ul className="space-y-1">
                                        {errors.map((message) => (
                                            <li key={message}>{message}</li>
                                        ))}
                                    </ul>
                                </Alert>
                            )}
                        </div>
                    </div>
                </Dialog>
            )}
        </>
    );
}
