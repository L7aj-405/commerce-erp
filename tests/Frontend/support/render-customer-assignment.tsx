// Server-rendered by customer-assignment.test.ts.
import CustomerIdentificationNotice from '@/components/customers/CustomerIdentificationNotice';
import type { AssignmentSource, CustomerAssignment } from '@/components/customers/assignment';
import { ToastProvider } from '@/components/ui/toast';
import { I18nProvider } from '@/i18n';
import { renderToStaticMarkup } from 'react-dom/server';

export function renderNotice(assignment: CustomerAssignment, source: AssignmentSource): string {
    return renderToStaticMarkup(
        <I18nProvider>
            <ToastProvider>
                <CustomerIdentificationNotice assignment={assignment} source={source} />
            </ToastProvider>
        </I18nProvider>,
    );
}
