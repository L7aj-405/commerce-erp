import InfoTip from '@/components/ui/InfoTip';
import { ChevronDownIcon } from '@/components/ui/icons';
import type { ReactNode } from 'react';
import { useId } from 'react';
import { num, partsEqualWhole, validShare } from '@/utils/financeRatios';

export { partsEqualWhole, validShare };

/*
 * Lightweight, dependency-free financial visuals. Conventions (see docs/ux/FINANCIAL_VISUALIZATION.md):
 * - amounts are authoritative strings from the server; this file only turns two of them into a presentation ratio;
 * - a ratio/graphic is rendered ONLY when it is mathematically valid, otherwise nothing (never a guessed bar);
 * - null/undefined means unavailable or restricted: it is never drawn as zero;
 * - every graphic carries a text alternative, and colour is never the only signal.
 */

export type VisualTone = 'positive' | 'warning' | 'danger' | 'info' | 'neutral';
const fill: Record<VisualTone, string> = { positive: 'bg-success', warning: 'bg-warning', danger: 'bg-danger', info: 'bg-info', neutral: 'bg-ink-faint' };

/** Section heading with a functional icon and an optional long definition in a tooltip. */
export function SectionHeading({ icon, title, help, helpLabel, actions }: { icon?: ReactNode; title: string; help?: ReactNode; helpLabel?: string; actions?: ReactNode }) {
    return (
        <div className="mb-3 flex items-center justify-between gap-3">
            <h2 className="flex items-center gap-2 text-sm font-semibold text-ink">
                {icon && <span aria-hidden="true" className="inline-flex size-7 items-center justify-center rounded-field bg-raised text-ink-muted">{icon}</span>}
                {title}
                {help && <InfoTip label={helpLabel ?? title}>{help}</InfoTip>}
            </h2>
            {actions}
        </div>
    );
}

/**
 * Accessible progress bar. `value`/`max` are authoritative amounts; the bar is omitted (returns null) unless 0 ≤ value ≤ max, max > 0.
 * The caption always states the share in text.
 */
export function ProgressBar({ value, max, label, caption, tone = 'positive' }: { value: string | null | undefined; max: string | null | undefined; label: string; caption?: ReactNode; tone?: VisualTone }) {
    const share = validShare(value, max);
    if (share === null) return null;
    return (
        <div>
            <div className="mb-1 flex items-baseline justify-between gap-3 text-[13px]">
                <span className="font-medium text-ink">{label}</span>
                <span className="metric-value font-semibold text-ink" dir="ltr">{share.toLocaleString('fr-FR', { maximumFractionDigits: 1 })} %</span>
            </div>
            <div role="progressbar" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={share} className="h-2.5 overflow-hidden rounded-full bg-raised ring-1 ring-inset ring-line">
                <div className={`h-full rounded-full ${fill[tone]}`} style={{ width: `${share}%` }} />
            </div>
            {/* Isolated: "paid / total" amounts must not be reordered in a right-to-left page. */}
            {caption && <p className="mt-1 text-[12px] text-ink-muted"><bdi>{caption}</bdi></p>}
        </div>
    );
}

export type Segment = { key: string; label: string; value: string | null | undefined; tone: VisualTone; display: string };

/**
 * Composition bar. Drawn only when the segments sum exactly to `total` (no assumed partition); otherwise the
 * legend alone is returned so every amount stays visible without a misleading graphic.
 */
export function StackedBar({ segments, total, label }: { segments: Segment[]; total: string | null | undefined; label: string }) {
    const drawable = partsEqualWhole(segments.map((s) => s.value), total) && (num(total) ?? 0) > 0;
    return (
        <div>
            {drawable && (
                <div role="img" aria-label={`${label}: ${segments.map((s) => `${s.label} ${s.display}`).join(', ')}`} className="mb-2 flex h-2.5 overflow-hidden rounded-full bg-raised ring-1 ring-inset ring-line">
                    {segments.map((s) => {
                        const share = ((num(s.value) ?? 0) / (num(total) as number)) * 100;
                        return share > 0 ? <div key={s.key} className={fill[s.tone]} style={{ width: `${share}%` }} /> : null;
                    })}
                </div>
            )}
            <ul className="space-y-1 text-[13px]">
                {segments.map((s) => (
                    <li key={s.key} className="flex items-center justify-between gap-3">
                        <span className="flex items-center gap-2 text-ink-muted">
                            <span aria-hidden="true" className={`size-2.5 rounded-sm ${fill[s.tone]}`} />
                            {s.label}
                        </span>
                        <span className="metric-value font-semibold text-ink" dir="ltr">{s.display}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** One label/value line of a compact breakdown. `muted` = informational, `strong` = the line's result. */
export function BreakdownRow({ label, value, strong = false, tone, hint }: { label: ReactNode; value: ReactNode; strong?: boolean; tone?: VisualTone; hint?: ReactNode }) {
    const color = tone === 'danger' ? 'text-danger' : tone === 'warning' ? 'text-warning' : tone === 'positive' ? 'text-success' : 'text-ink';
    return (
        <div className={`flex items-baseline justify-between gap-3 py-1.5 ${strong ? 'border-t border-line pt-2' : ''}`}>
            <dt className={`flex items-center gap-1.5 text-[13px] ${strong ? 'font-semibold text-ink' : 'text-ink-muted'}`}>{label}{hint}</dt>
            <dd className={`metric-value ${strong ? 'text-sm font-semibold' : 'text-[13px] font-medium'} ${color}`} dir="ltr">{value}</dd>
        </div>
    );
}

/** Native <details>: keyboard accessible, no state. Use for secondary detail only; never to hide a warning. */
export function Disclosure({ summary, children, defaultOpen = false }: { summary: ReactNode; children: ReactNode; defaultOpen?: boolean }) {
    const id = useId();
    return (
        <details open={defaultOpen} className="group mt-2 rounded-field border border-line bg-raised/50" aria-labelledby={id}>
            <summary id={id} className="flex cursor-pointer list-none items-center justify-between gap-2 px-3 py-2 text-[13px] font-medium text-ink-muted hover:text-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                {summary}
                <ChevronDownIcon size={14} className="transition-transform group-open:rotate-180" />
            </summary>
            <div className="px-3 pb-2">{children}</div>
        </details>
    );
}

/** Pill for a state that needs attention (actionable) vs an informational status. */
export function StatusPill({ tone, children, icon }: { tone: VisualTone; children: ReactNode; icon?: ReactNode }) {
    const styles: Record<VisualTone, string> = {
        positive: 'bg-success-soft text-success',
        warning: 'bg-warning-soft text-warning',
        danger: 'bg-danger-soft text-danger',
        info: 'bg-info-soft text-info',
        neutral: 'bg-raised text-ink-muted ring-1 ring-inset ring-line',
    };
    return <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ${styles[tone]}`}>{icon}{children}</span>;
}
