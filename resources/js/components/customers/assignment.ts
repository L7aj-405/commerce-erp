/** Types and payload of the customer identification of a confirmed "Client comptoir" order. */
import { toCommercialPayload } from '@/components/contacts/contactValues';
import type { ContactValues } from '@/components/contacts/types';

export type CustomerAssignment = {
    order_id: number;
    order_number: string;
    current_name: string | null;
    permitted: boolean;
    can_select: boolean;
    can_create: boolean;
    blockers: string[];
    search_url: string;
    submit_url: string;
};

export type PickedCustomer = {
    id: number;
    display_name: string;
    company_name: string | null;
    phone: string | null;
    email: string | null;
    tax_identifier?: string | null;
    billing_address?: string | null;
};

export type CustomerPick = { kind: 'existing'; customer: PickedCustomer } | { kind: 'new'; values: ContactValues };

export type AssignmentSource = 'sales_order' | 'invoice';

export const canIdentifyCustomer = (assignment: CustomerAssignment): boolean => assignment.permitted && assignment.blockers.length === 0;

/** Exactly one of `customer_id` (existing record) or `customer` (created by the server at confirmation). */
export function assignmentPayload(pick: CustomerPick, context: { operationId: string; reason: string; source: AssignmentSource; invoiceId?: number }) {
    return {
        operation_id: context.operationId,
        reason: context.reason.trim(),
        source: context.source,
        invoice_id: context.invoiceId ?? null,
        ...(pick.kind === 'existing' ? { customer_id: pick.customer.id } : { customer: toCommercialPayload(pick.values) }),
    };
}

/** What the confirmation preview shows, for an existing record or one not created yet. */
export function previewOf(pick: CustomerPick): Array<{ field: 'name' | 'company' | 'contact' | 'phone' | 'email' | 'taxIdentifier' | 'address'; value: string }> {
    const rows =
        pick.kind === 'existing'
            ? ([
                  [pick.customer.company_name ? 'company' : 'name', pick.customer.company_name || pick.customer.display_name],
                  ['contact', pick.customer.company_name && pick.customer.company_name !== pick.customer.display_name ? pick.customer.display_name : ''],
                  ['phone', pick.customer.phone],
                  ['email', pick.customer.email],
                  ['taxIdentifier', pick.customer.tax_identifier],
                  ['address', pick.customer.billing_address],
              ] as const)
            : ([
                  [pick.values.kind === 'organization' ? 'company' : 'name', pick.values.display_name],
                  ['phone', pick.values.phone],
                  ['email', pick.values.email],
                  ['taxIdentifier', pick.values.tax_identifier],
                  ['address', pick.values.address],
              ] as const);

    return rows.flatMap(([field, value]) => {
        const text = (value ?? '').trim();
        return text === '' ? [] : [{ field, value: text }];
    });
}
