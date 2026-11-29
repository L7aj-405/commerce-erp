import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

/**
 * Phone presentation of a document row: number and amount, then date and status, then the counterparty and the opening
 * chevron. The title link stretches over the whole card, so the card is one large touch target; links inside `details`
 * stay above it and remain usable.
 */
export default function RecordCard({
    href,
    title,
    amount,
    meta,
    status,
    party,
    details,
}: {
    href: string;
    title: ReactNode;
    amount?: ReactNode;
    meta: ReactNode;
    status: ReactNode;
    party: ReactNode;
    details?: ReactNode;
}) {
    return (
        <li className="surface-card relative p-3.5">
            <div className="flex items-start justify-between gap-3">
                <Link href={href} className="min-w-0 truncate text-base font-semibold text-ink after:absolute after:inset-0 after:rounded-card">
                    {title}
                </Link>
                {amount !== undefined && <p className="metric-value shrink-0 text-end text-base font-semibold text-ink">{amount}</p>}
            </div>
            <div className="mt-1 flex items-center justify-between gap-3">
                <p className="text-[13px] text-ink-muted tabular-nums">{meta}</p>
                <div className="flex flex-wrap items-center justify-end gap-1.5">{status}</div>
            </div>
            <div className="mt-1.5 flex items-center justify-between gap-3">
                <p className="min-w-0 truncate text-sm font-medium text-ink">{party}</p>
                <span aria-hidden="true" className="directional-icon shrink-0 text-ink-faint rtl:rotate-180">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                        <path d="m9 6 6 6-6 6" />
                    </svg>
                </span>
            </div>
            {details && <div className="relative z-[1] mt-1 w-fit text-[13px] text-ink-muted">{details}</div>}
        </li>
    );
}
