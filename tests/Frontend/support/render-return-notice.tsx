// Server-rendered by return-availability.test.ts.
import ReturnAvailabilityNotice from '@/components/sales/ReturnAvailabilityNotice';
import { I18nProvider } from '@/i18n';
import type { ReturnState } from '@/utils/returns';
import { renderToStaticMarkup } from 'react-dom/server';

export function renderReturnNotice(state: ReturnState): string {
    return renderToStaticMarkup(
        <I18nProvider>
            <ReturnAvailabilityNotice state={state} />
        </I18nProvider>,
    );
}
