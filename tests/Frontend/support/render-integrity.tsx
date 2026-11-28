// Server-rendered by inventory-integrity.test.ts.
import CorrectionPreview from '@/components/inventory-integrity/CorrectionPreview';
import CorrectionResults from '@/components/inventory-integrity/CorrectionResults';
import type { CorrectionResult, PreviewItem } from '@/components/inventory-integrity/types';
import { I18nProvider } from '@/i18n';
import { renderToStaticMarkup } from 'react-dom/server';

export function renderPreview(items: PreviewItem[]): string {
    return renderToStaticMarkup(
        <I18nProvider>
            <CorrectionPreview items={items} />
        </I18nProvider>,
    );
}

export function renderResults(results: CorrectionResult[]): string {
    return renderToStaticMarkup(
        <I18nProvider>
            <CorrectionResults results={results} />
        </I18nProvider>,
    );
}
