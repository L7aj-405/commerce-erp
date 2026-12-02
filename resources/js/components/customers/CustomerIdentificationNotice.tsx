import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import { useState } from 'react';
import AssignCustomerDialog from './AssignCustomerDialog';
import { canIdentifyCustomer, type AssignmentSource, type CustomerAssignment } from './assignment';

/**
 * The action offered on an anonymous order (or its invoice draft), or the reason it is not
 * available. The dialog is mounted only while open.
 */
export default function CustomerIdentificationNotice({
    assignment,
    source,
    invoiceId,
}: {
    assignment: CustomerAssignment;
    source: AssignmentSource;
    invoiceId?: number;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);

    if (!assignment.permitted) {
        return <p className="text-[13px] leading-5 text-ink-muted">{t('assign.notPermitted')}</p>;
    }
    if (!canIdentifyCustomer(assignment)) {
        return (
            <Alert tone="warning" className="px-3 py-2">
                <ul className="space-y-1">
                    {assignment.blockers.map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            </Alert>
        );
    }

    return (
        <>
            <Button variant={source === 'invoice' ? 'primary' : 'outline'} onClick={() => setOpen(true)}>
                {source === 'invoice' ? t('assign.identify') : t('assign.action')}
            </Button>
            {open && <AssignCustomerDialog assignment={assignment} source={source} invoiceId={invoiceId} onClose={() => setOpen(false)} />}
        </>
    );
}
