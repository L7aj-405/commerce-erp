import { useI18n } from '@/i18n';
import { useState } from 'react';
import type { CSSProperties } from 'react';
import type { PosCampaign } from './types';

const DISMISS_KEY = 'pos.promoBar.dismissed.v1';

type Props = {
    campaigns: PosCampaign[];
    /** The campaign currently used as a catalogue filter ('all' = every promotion). */
    active: number | 'all' | null;
    onSelect: (next: number | 'all' | null) => void;
};

function announcementOf(campaign: PosCampaign): string {
    return campaign.announcement_text?.trim() || campaign.public_title?.trim() || campaign.name;
}

function readDismissed(): string {
    try {
        return window.sessionStorage.getItem(DISMISS_KEY) ?? '';
    } catch {
        return '';
    }
}

/**
 * Compact announcement bar above the product search. One chip per live campaign that asked to be
 * announced; clicking a chip filters the catalogue to that campaign's eligible products, clicking
 * it again clears the filter. A campaign that ends disappears at the next refresh of the list.
 * Dismissal is per session and per set of campaigns, so a NEW campaign always shows up again.
 */
export default function PosPromoBar({ campaigns, active, onSelect }: Props) {
    const { t } = useI18n();
    const announced = campaigns.filter((campaign) => campaign.show_announcement_bar);
    const signature = announced.map((campaign) => campaign.id).join(',');
    const [dismissed, setDismissed] = useState(readDismissed);

    if (announced.length === 0 || dismissed === signature) return null;

    return (
        <div className="flex items-center gap-2" role="region" aria-label={t('pos.promo.barLabel')}>
            <div className="flex min-w-0 flex-1 items-center gap-2 overflow-x-auto py-0.5">
                {announced.map((campaign) => {
                    const selected = active === campaign.id;
                    const style: CSSProperties = {};
                    if (campaign.background_color) style.backgroundColor = campaign.background_color;
                    if (campaign.text_color) style.color = campaign.text_color;

                    return (
                        <button
                            key={campaign.id}
                            type="button"
                            onClick={() => onSelect(selected ? null : campaign.id)}
                            aria-pressed={selected}
                            title={campaign.name}
                            style={Object.keys(style).length ? style : undefined}
                            className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full border px-3 text-[12.5px] font-medium transition-soft focus-visible:outline-2 ${
                                campaign.background_color ? 'border-transparent' : 'border-danger/30 bg-danger-soft text-danger'
                            } ${selected ? 'ring-2 ring-primary/40 ring-offset-1' : 'hover:brightness-95'}`}
                        >
                            <span dir="auto" className="truncate">{announcementOf(campaign)}</span>
                            <span className="rounded-full bg-black/10 px-1.5 text-[11px] tabular-nums" aria-label={t('pos.promo.productCount')}>
                                {campaign.product_count}
                            </span>
                        </button>
                    );
                })}
            </div>
            <button
                type="button"
                onClick={() => {
                    try {
                        window.sessionStorage.setItem(DISMISS_KEY, signature);
                    } catch {
                        /* storage unavailable: dismissal then lasts until reload */
                    }
                    setDismissed(signature);
                }}
                className="grid size-7 shrink-0 place-items-center rounded-full text-ink-faint transition-soft hover:bg-sage hover:text-ink"
                aria-label={t('pos.promo.dismiss')}
                title={t('pos.promo.dismiss')}
            >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
            </button>
        </div>
    );
}
