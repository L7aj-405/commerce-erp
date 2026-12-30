export type TenantOrganization = { id: number; name: string; status: string };
export type TenantStore = { id: number; organization_id: number; name: string; code: string; status: string };
export type SharedPageProps = {
    auth: { user: { id: number; name: string; email: string } | null };
    tenant: { organization: TenantOrganization | null; store: TenantStore | null; business_today?: string | null; organizations: TenantOrganization[]; stores: TenantStore[]; permissions: string[]; administers_mcp?: boolean };
    notifications: NotificationSummary;
    /** PILOT-1.1: false during the closed pilot (registration routes answer 404). */
    features: { public_registration: boolean; supplier_invoices?: boolean };
    /** UX-R13: what the organization displays in Finance (null outside an organization). */
    financeExperience?: import('@/utils/financeExperience').FinanceExperience;
    flash?: { success?: string; creditWarning?: string; invitationUrl?: string; fulfillmentFollowUpProposal?: unknown };
    [key: string]: unknown;
};

export type AppNotification = { id: string; category: string; severity: 'info' | 'success' | 'warning' | 'critical'; title: string; message: string; action_url: string | null; metadata: Record<string, unknown>; read_at: string | null; created_at: string };
export type NotificationPreferences = { sound_enabled: boolean; sound_volume: number; disabled_categories: string[] };
/** `environment: 'test'` — Test Mode session: the Production inbox is never sent (Phase 10.1). */
export type NotificationSummary = { unread_count: number; recent: AppNotification[]; poll_seconds: number; preferences: NotificationPreferences; environment?: 'test' };
