import { ButtonLink } from '@/components/ui/Button';
import { ArrowRightIcon, DownloadIcon } from '@/components/ui/icons';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import type { ComponentType, ReactNode, SVGProps } from 'react';

/**
 * Presentation-only building blocks of the Finance clients report catalog (UX-18).
 * No financial rule lives here: every row only points at the page or export that owns the report.
 * See docs/ux/FINANCIAL_VISUALIZATION.md → "Report catalog".
 */

type Glyph = ComponentType<SVGProps<SVGSVGElement> & { size?: number }>;
export type CatalogAccent = 'blue' | 'mint' | 'amber';

/** What a report reads: the selected month, the month-end position, or the live position (ignores the month). */
export type ReportScope = 'month' | 'monthEnd' | 'current';

export type ReportExport = { format: 'Excel' | 'PDF' | 'CSV'; href: string };

const accentTile: Record<CatalogAccent, string> = {
    blue: 'bg-blue-soft text-blue',
    mint: 'bg-mint-soft text-mint',
    amber: 'bg-amber-soft text-amber',
};

const scopeKey: Record<ReportScope, TranslationKey> = {
    month: 'rep.scope.month',
    monthEnd: 'rep.scope.monthEnd',
    current: 'rep.scope.current',
};

/** Small text tag: month-based reports are neutral, live positions carry the info tone. Text, never colour alone. */
export function ScopeTag({ scope }: { scope: ReportScope }) {
    const { t } = useI18n();
    const tone = scope === 'current' ? 'bg-info-soft text-info' : 'bg-sage text-ink-muted';
    return <span className={`inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-[11px] font-medium leading-4 ${tone}`}>{t(scopeKey[scope])}</span>;
}

/** Compact download chips (always visible: the primary export actions are never behind a menu). */
export function ExportChips({ exports, report }: { exports: ReportExport[]; report: string }) {
    const { t } = useI18n();
    return (
        <div role="group" aria-label={`${t('rep.download')} — ${report}`} className="flex items-center gap-1">
            {exports.map((link) => (
                <a
                    key={link.href}
                    href={link.href}
                    title={`${t('rep.download')} ${link.format}`}
                    aria-label={`${t('rep.download')} ${link.format} — ${report}`}
                    className="transition-soft inline-flex h-8 items-center gap-1.5 rounded-field border border-line px-2.5 text-xs font-medium text-ink-muted hover:border-line-strong hover:bg-sage hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                >
                    <DownloadIcon size={13} aria-hidden="true" />
                    {link.format}
                </a>
            ))}
        </div>
    );
}

export type ReportRowProps = {
    icon: Glyph;
    title: string;
    help: string;
    href: string;
    scope: ReportScope;
    exports?: ReportExport[];
    /** Honest caption when an export is broader or different than the report named in the row. */
    exportNote?: string;
    /** Replaces the "Consulter" action (e.g. the customer statement selector). */
    custom?: ReactNode;
};

export function ReportRow({ icon: Icon, title, help, href, scope, exports, exportNote, custom }: ReportRowProps) {
    const { t } = useI18n();
    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-2.5 px-4 py-3">
            <Icon size={18} aria-hidden="true" className="shrink-0 text-ink-faint" />
            <div className="min-w-[13rem] flex-1">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <h3 className="text-sm font-semibold text-ink">{title}</h3>
                    <ScopeTag scope={scope} />
                </div>
                <p className="mt-0.5 text-[13px] leading-snug text-ink-muted">{help}</p>
                {exports && exportNote && <p className="mt-0.5 text-xs text-ink-faint">{exportNote}</p>}
            </div>
            {custom ? (
                <>
                    {custom}
                    {exports && exports.length > 0 && <ExportChips exports={exports} report={title} />}
                </>
            ) : (
                <div className="flex items-center gap-2">
                    {/* Fixed-width slot keeps every "Consulter" on the same right edge whatever the exports offered. */}
                    <div className="flex sm:min-w-[8.75rem] sm:justify-end">{exports && exports.length > 0 && <ExportChips exports={exports} report={title} />}</div>
                    <ButtonLink href={href} size="sm" variant="outline" title={`${t('p3.rep.consult')} — ${title}`}>
                        {t('p3.rep.consult')}
                        <ArrowRightIcon size={14} aria-hidden="true" className="ms-1.5 rtl:-scale-x-100" />
                    </ButtonLink>
                </div>
            )}
        </li>
    );
}

/** One functional category: a tinted icon tile + title, then its reports as a divided list inside a single surface. */
export function ReportGroup({ id, icon: Icon, accent, title, children }: { id: string; icon: Glyph; accent: CatalogAccent; title: string; children: ReactNode }) {
    return (
        <section aria-labelledby={id} className="min-w-0">
            <h2 id={id} className="mb-2 flex items-center gap-2.5 text-[15px] font-semibold text-ink">
                <span aria-hidden="true" className={`inline-flex size-8 items-center justify-center rounded-field ${accentTile[accent]}`}>
                    <Icon size={17} />
                </span>
                {title}
            </h2>
            <ul className="surface-card divide-y divide-line overflow-hidden !p-0">{children}</ul>
        </section>
    );
}

/** The one primary shortcut of the catalog. Links to the existing accounting-package page; nothing is generated here. */
export function FeaturedShortcut({ icon: Icon, title, description, context, href, cta }: { icon: Glyph; title: string; description: string; context: string; href: string; cta: string }) {
    return (
        <section aria-label={title} className="mb-6 flex flex-wrap items-center gap-x-5 gap-y-3 rounded-card border border-primary/25 bg-accent-soft/60 px-5 py-4">
            <span aria-hidden="true" className="hidden size-11 shrink-0 items-center justify-center sm:inline-flex rounded-card bg-primary text-primary-fg">
                <Icon size={22} />
            </span>
            <div className="min-w-[14rem] flex-1">
                <h2 className="text-base font-semibold text-ink">{title}</h2>
                <p className="mt-0.5 text-[13px] leading-snug text-ink-muted">{description}</p>
                <p className="mt-1 text-xs font-medium text-ink">{context}</p>
            </div>
            <ButtonLink href={href} size="md" variant="primary">
                {cta}
                <ArrowRightIcon size={16} aria-hidden="true" className="ms-2 rtl:-scale-x-100" />
            </ButtonLink>
        </section>
    );
}
