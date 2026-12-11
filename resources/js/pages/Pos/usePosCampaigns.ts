import { useCallback, useEffect, useState } from 'react';
import type { PosCampaign } from './types';

const REFRESH_MS = 60_000;

export type CampaignsState = {
    campaigns: PosCampaign[];
    loading: boolean;
    error: boolean;
    reload: () => void;
};

/**
 * The live campaigns of the active store. Re-fetched every minute and whenever the tab becomes
 * visible again, so a campaign that ends (or starts) appears/disappears in the POS without a
 * manual reload. The server stays the source of truth: this is only the announcement layer.
 */
export function usePosCampaigns(): CampaignsState {
    const [campaigns, setCampaigns] = useState<PosCampaign[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(false);

    const load = useCallback(async (signal?: AbortSignal) => {
        try {
            const response = await fetch('/pos/promotions', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, signal, credentials: 'same-origin' });
            if (response.status === 403) {
                setCampaigns([]);
                setError(false);

                return;
            }
            if (!response.ok) throw new Error(String(response.status));
            const body = (await response.json()) as { data: PosCampaign[] };
            setCampaigns(body.data);
            setError(false);
        } catch (caught) {
            if ((caught as Error).name !== 'AbortError') setError(true);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        const timer = window.setInterval(() => void load(), REFRESH_MS);
        const onVisible = () => {
            if (document.visibilityState === 'visible') void load();
        };
        document.addEventListener('visibilitychange', onVisible);

        return () => {
            controller.abort();
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [load]);

    return { campaigns, loading, error, reload: () => void load() };
}
