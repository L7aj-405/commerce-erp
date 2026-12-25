import { localizeFlash } from '@/i18n/flashMessages';
import { HiddenViewNotice } from '@/components/finance/HiddenViewNotice';
import { BrandLockup, PRODUCT_NAME } from '@/components/ui/brand';
import NotificationBell from '@/components/notifications/NotificationBell';
import SandboxBanner from '@/components/SandboxBanner';
import Breadcrumbs from '@/components/shell/Breadcrumbs';
import FinanceReturnLink from '@/components/shell/FinanceReturnLink';
import HeaderTabs from '@/components/shell/HeaderTabs';
import MobileNav from '@/components/shell/MobileNav';
import PageShortcuts from '@/components/shell/PageShortcuts';
import PhoneGroupTabs from '@/components/shell/PhoneGroupTabs';
import { headerMode, SINGLE_ROW_MIN } from '@/components/shell/shellLogic';
import type { HeaderMode } from '@/components/shell/shellLogic';
import CommandPalette from '@/components/shell/CommandPalette';
import { useToast } from '@/components/ui/toast';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { LocaleSwitcher, useI18n } from '@/i18n';
import type { SharedPageProps } from '@/types/app';
import { Link, router, usePage } from '@inertiajs/react';
import { Dropdown, MenuLink } from '@/components/ui/Menu';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { MutableRefObject, PropsWithChildren, ReactNode } from 'react';
import {
    buildAccountItems,
    buildBreadcrumbs,
    buildMobileNav,
    buildNavGroups,
    buildQuickActions,
    DisclosureChevron,
    firstNavItem,
    hasPermission as tenantHasPermission,
    IconClose,
    IconContact,
    IconCart,
    IconChevronDown,
    IconMenu,
    IconMoon,
    IconPackage,
    IconPlus,
    IconRegister,
    IconSearch,
    IconStore,
    IconSun,
    isNavSection,
    matchActiveNav,
    navItems,
    relatedShortcuts,
    visibleNavGroups,
} from './navigation';
import type { NavGroup, NavItem } from './navigation';

// Hover-intent timings: a short dwell at the edge opens; leaving the drawer corridor
// closes only after a grace period (diagonal / overshooting movements survive).
const HOVER_OPEN_DELAY = 180;
const HOVER_CLOSE_DELAY = 380;
/** Width of the screen-edge activation zone (px). The floating rail starts at 24px. */
const EDGE_ZONE = 18;
/** Extra px beyond the drawer's inline-end edge that still count as "inside". */
const DRAWER_CORRIDOR = 32;
/** Header row height: the edge zone starts below it so header controls are never armed. */
const EDGE_TOP_OFFSET = 72;
const PHONE_QUERY = '(max-width: 767px)';

export type WorkspaceWidth = 'full' | 'reading';

/**
 * Workspace width system.
 * - `full` (default): data workspaces (index, detail, dashboards, reports) use all
 *   the width beside the rail, with responsive gutters.
 * - `reading`: settings, feeds and long single-column forms keep a 1280px measure.
 * Legacy `wide` / `fluid` props are accepted and mean `full`.
 */
export default function ApplicationShell({
    children,
    width = 'full',
    flush = false,
}: PropsWithChildren<{ width?: WorkspaceWidth; wide?: boolean; fluid?: boolean; flush?: boolean }>) {
    const widthClass = width === 'reading' ? 'max-w-7xl' : 'max-w-none';
    const [paletteOpen, setPaletteOpen] = useState(false);

    // Header layout: one row with centred tabs when they fit, otherwise two rows (see headerMode). Phones get their own.
    const phone = useMediaQuery(PHONE_QUERY);
    const coarse = useMediaQuery('(pointer: coarse)');
    const headerRowRef = useRef<HTMLDivElement | null>(null);
    const headerStartRef = useRef<HTMLDivElement | null>(null);
    const headerEndRef = useRef<HTMLDivElement | null>(null);
    const [layout, setLayout] = useState<{ mode: HeaderMode; side: number }>(() => ({
        mode: typeof window !== 'undefined' && window.innerWidth >= SINGLE_ROW_MIN ? 'centered' : 'stacked',
        side: 0,
    }));
    useLayoutEffect(() => {
        const row = headerRowRef.current;
        if (!row || phone) return;
        const measure = () => {
            const start = headerStartRef.current?.offsetWidth ?? 0;
            const end = headerEndRef.current?.offsetWidth ?? 0;
            const styles = getComputedStyle(row);
            const inner = row.clientWidth - parseFloat(styles.paddingLeft) - parseFloat(styles.paddingRight);
            // Natural width of the real tabs: the measuring row's last child is the (conditional) More button.
            const measured = row.querySelector<HTMLElement>('[data-tab-measure]');
            const tabs = measured ? measured.offsetWidth - ((measured.lastElementChild as HTMLElement | null)?.offsetWidth ?? 0) : 0;
            const mode = headerMode({ viewport: window.innerWidth, coarse, inner, start, end, tabs });
            const side = Math.ceil(Math.max(start, end));
            setLayout((current) => (current.mode === mode && current.side === side ? current : { mode, side }));
        };
        measure();
        const observer = new ResizeObserver(measure);
        [row, headerStartRef.current, headerEndRef.current].forEach((element) => element && observer.observe(element));
        void document.fonts?.ready.then(measure);
        return () => observer.disconnect();
    }, [phone, coarse]);

    // The sticky block publishes its height for sticky panels below it, and learns that the page has scrolled from a
    // sentinel (no scroll listener).
    const stickyRef = useRef<HTMLDivElement | null>(null);
    const sentinelRef = useRef<HTMLDivElement | null>(null);
    const [scrolled, setScrolled] = useState(false);
    useLayoutEffect(() => {
        const block = stickyRef.current;
        if (!block) return;
        const publish = () => document.documentElement.style.setProperty('--shell-header-h', `${block.offsetHeight}px`);
        publish();
        const observer = new ResizeObserver(publish);
        observer.observe(block);
        return () => observer.disconnect();
    }, []);
    useEffect(() => {
        const sentinel = sentinelRef.current;
        if (!sentinel) return;
        const observer = new IntersectionObserver(([entry]) => setScrolled(!entry!.isIntersecting));
        observer.observe(sentinel);
        return () => observer.disconnect();
    }, []);
    const page = usePage<SharedPageProps & { sandbox?: { active: boolean; restricted?: boolean } }>();
    const { auth, tenant, flash } = page.props;
    // `notifications` is a shared summary prop, but /notifications passes its own paginated
    // list under the same key (Inertia page props win). Only hand the bell a real summary;
    // otherwise it starts from the empty default and fills itself from /notifications/feed.
    const sharedNotifications = page.props.notifications as unknown;
    const notifications =
        sharedNotifications && Array.isArray((sharedNotifications as { recent?: unknown }).recent)
            ? (sharedNotifications as typeof page.props.notifications)
            : undefined;
    const { direction, t } = useI18n();
    const currentPath = page.url.split('?')[0];
    const currentSearch = page.url.split('?')[1] ?? '';

    // Bridge server flash("success", …) redirects into the toast system so every
    // module's "Enregistré" / "Lancé" confirmation is delivered consistently.
    const toast = useToast();
    useEffect(() => {
        if (flash?.success) {
            toast.success(localizeFlash(t, flash.success));
        }
        // `t` is deliberately not a dependency: a language switch must not replay the last toast.
    }, [flash?.success, toast]);

    // Credit control in "warn" mode. Keyed on the flash object: two sales in a row can carry the same sentence.
    useEffect(() => {
        if (flash?.creditWarning) {
            toast.warning(localizeFlash(t, flash.creditWarning), { duration: 8000 });
        }
    }, [flash, toast]);

    const can = (permission?: string | string[]) => tenantHasPermission(tenant, permission);
    const sandboxActive = Boolean(page.props.sandbox?.active);
    const supplierInvoicesEnabled = Boolean(page.props.features?.supplier_invoices);
    const restricted = Boolean(page.props.sandbox?.restricted);
    const homeHref = restricted ? '/test-mode' : '/platform';
    const groups = useMemo(
        () => visibleNavGroups(buildNavGroups(t, tenant, sandboxActive, supplierInvoicesEnabled), tenant, restricted, page.props.financeExperience, currentPath),
        [t, tenant, sandboxActive, supplierInvoicesEnabled, restricted, page.props.financeExperience, currentPath],
    );
    const activeMatch = matchActiveNav(groups, currentPath, currentSearch);
    const activeGroup = groups.find((group) => group.key === activeMatch?.groupKey);
    const breadcrumbs = useMemo(() => buildBreadcrumbs(groups, currentPath, t, currentSearch), [groups, currentPath, currentSearch, t]);
    const shortcuts = relatedShortcuts(groups, activeMatch, currentPath);
    const mobileNav = buildMobileNav(groups, activeMatch, { home: t('nav.ia.home'), documents: t('nav.ia.documents') });

    /* ---------------- Navigation drawer ---------------- */
    // `hover` = opened from the edge strip (closes when the pointer leaves);
    // `pinned` = opened explicitly by click/keyboard (closes via Esc, backdrop or close button).
    const [drawer, setDrawer] = useState<'closed' | 'hover' | 'pinned'>('closed');
    const launcherRef = useRef<HTMLButtonElement | null>(null);
    const hoverTimer = useRef<number | undefined>(undefined);
    const canHover = useMediaQuery('(hover: hover) and (pointer: fine) and (min-width: 1024px)');

    const clearHoverTimer = () => window.clearTimeout(hoverTimer.current);
    const openPinned = (opener?: HTMLButtonElement | null) => {
        clearHoverTimer();
        if (opener) launcherRef.current = opener;
        setDrawer('pinned');
    };
    const drawerPanelRef = useRef<HTMLDivElement | null>(null);
    const closeDrawer = useCallback(() => {
        window.clearTimeout(hoverTimer.current);
        // A pointer still resting on the edge must leave it before hover may reopen.
        if (pointerInEdge.current) edgeArmed.current = false;
        setDrawer((state) => {
            if (state === 'pinned') window.setTimeout(() => launcherRef.current?.focus(), 0);
            return 'closed';
        });
    }, []);

    useEffect(() => {
        setDrawer('closed');
        setPaletteOpen(false);
    }, [currentPath]);

    useEffect(() => () => window.clearTimeout(hoverTimer.current), []);

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                setDrawer('closed');
                setPaletteOpen((value) => !value);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    /*
     * Hover preview (fine pointers, lg+ only). One passive document listener decides from
     * the pointer position instead of enter/leave events on several overlapping layers:
     *  - closed: dwelling in the edge zone (below the header) opens after a delay;
     *  - hover:  anywhere inside the drawer or its corridor cancels a pending close,
     *            outside it schedules one;
     *  - after any close the edge must be left once before hover can reopen (no flicker
     *    loop when the pointer is parked on the edge);
     *  - pinned: hover logic is ignored entirely (manual state wins).
     */
    const drawerRef = useRef(drawer);
    drawerRef.current = drawer;
    const edgeArmed = useRef(true);
    const pointerInEdge = useRef(false);
    const pendingAction = useRef<'open' | 'close' | null>(null);
    useEffect(() => {
        if (!canHover) return;
        const schedule = (action: 'open' | 'close', delay: number, run: () => void) => {
            if (pendingAction.current === action) return;
            window.clearTimeout(hoverTimer.current);
            pendingAction.current = action;
            hoverTimer.current = window.setTimeout(() => {
                pendingAction.current = null;
                run();
            }, delay);
        };
        const cancel = () => {
            window.clearTimeout(hoverTimer.current);
            pendingAction.current = null;
        };
        const onMove = (event: PointerEvent) => {
            if (event.pointerType !== 'mouse') return;
            const rtl = document.documentElement.dir === 'rtl';
            const fromStart = rtl ? window.innerWidth - event.clientX : event.clientX;
            const inEdge = fromStart <= EDGE_ZONE && event.clientY >= EDGE_TOP_OFFSET;
            const state = drawerRef.current;
            pointerInEdge.current = inEdge;
            if (!inEdge) edgeArmed.current = true;

            if (state === 'pinned') return cancel();
            if (state === 'closed') {
                if (!inEdge) {
                    if (pendingAction.current === 'open') cancel();
                    return;
                }
                if (edgeArmed.current && !document.querySelector('[aria-modal="true"]')) {
                    schedule('open', HOVER_OPEN_DELAY, () => setDrawer((current) => (current === 'closed' ? 'hover' : current)));
                }
                return;
            }
            // state === 'hover'
            const panel = drawerPanelRef.current?.getBoundingClientRect();
            const reach = panel ? (rtl ? window.innerWidth - panel.left : panel.right) + DRAWER_CORRIDOR : 0;
            if (fromStart <= reach || inEdge) {
                if (pendingAction.current === 'close') cancel();
                return;
            }
            schedule('close', HOVER_CLOSE_DELAY, () => setDrawer((current) => (current === 'hover' ? 'closed' : current)));
        };
        // Pointer leaving the window: close a hover preview after the grace period.
        const onLeave = (event: MouseEvent) => {
            if (event.relatedTarget === null && drawerRef.current === 'hover') {
                schedule('close', HOVER_CLOSE_DELAY, () => setDrawer((current) => (current === 'hover' ? 'closed' : current)));
            }
        };
        document.addEventListener('pointermove', onMove, { passive: true });
        document.documentElement.addEventListener('mouseleave', onLeave);
        return () => {
            cancel();
            document.removeEventListener('pointermove', onMove);
            document.documentElement.removeEventListener('mouseleave', onLeave);
        };
    }, [canHover]);

    const toggleFromMenuButton = (button: HTMLButtonElement) => {
        if (drawer === 'pinned') closeDrawer();
        else openPinned(button);
    };

    const brandBlock = (
        <>
            <button
                type="button"
                onClick={(event) => toggleFromMenuButton(event.currentTarget)}
                aria-label={drawer === 'pinned' ? t('common.closeMenu') : t('common.openMenu')}
                aria-expanded={drawer === 'pinned'}
                aria-controls="erp-nav-drawer"
                data-nav-toggle
                className={`flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full transition-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary md:size-10 ${
                    drawer === 'pinned' ? 'bg-accent-soft text-accent ring-1 ring-accent/30' : 'glass-pill text-ink hover:text-accent'
                }`}
            >
                <IconMenu />
            </button>
            <Link href={homeHref} aria-label={`${PRODUCT_NAME} — ${t('nav.dashboard')}`} className="min-w-0 rounded-lg focus-visible:outline-offset-4">
                <BrandLockup size={34} />
            </Link>
        </>
    );
    const bell = (
        <NotificationBell initial={notifications ?? { unread_count: 0, recent: [], poll_seconds: 20, preferences: { sound_enabled: false, sound_volume: 0.5, disabled_categories: [] } }} />
    );
    const profile = (
        <ProfileMenu userName={auth.user?.name} userEmail={auth.user?.email} showSandbox={can('sandbox.access')} groups={groups} accountItems={buildAccountItems(t, tenant, restricted)} themeEntry={phone} />
    );

    return (
        <div className={`app-canvas text-ink ${flush ? 'h-dvh overflow-hidden' : 'min-h-dvh'}`}>
            <div ref={sentinelRef} aria-hidden="true" className="pointer-events-none absolute top-0 start-0 h-2 w-px" />
            <a
                href="#erp-main"
                className="sr-only z-[60] rounded-lg bg-primary px-4 py-2.5 text-sm font-semibold text-primary-fg focus:not-sr-only focus:fixed focus:top-3 focus:start-3"
            >
                {t('shell.skipToContent')}
            </a>
            {/* No invisible edge strip: the hover zone is evaluated from pointer coordinates
                (see the hover-intent effect), so nothing blocks clicks near the edge. */}

            {/* Discoverable reveal handle on the true screen edge, centred at 50vh.
                Hover (pointer devices) previews the drawer; click / tap / Enter pins it open. */}
            {/* Stays mounted while the drawer is open (hidden, inert) so focus can return to it on close. */}
            {(
                <button
                    type="button"
                    onClick={(event) => openPinned(event.currentTarget)}
                    aria-label={t('shell.openNavigation')}
                    aria-controls="erp-nav-drawer"
                    aria-expanded={drawer !== 'closed'}
                    aria-hidden={drawer === 'pinned' || undefined}
                    tabIndex={drawer === 'pinned' ? -1 : undefined}
                    className={`edge-handle fixed start-0 top-1/2 z-[41] hidden xl:flex h-[55px] w-[11px] cursor-pointer items-center justify-center rounded-e-[10px] bg-[linear-gradient(#b9ddd5,#248a7d,#b9ddd5)] text-white opacity-60 shadow-[0_2px_8px_rgb(0_93_86/0.25)] transition-[width,opacity] hover:w-4 hover:opacity-100 focus-visible:w-4 focus-visible:opacity-100 dark:bg-[linear-gradient(#1e4a45,#3fb8ab,#1e4a45)] ${
                        drawer === 'pinned' ? 'pointer-events-none opacity-0' : ''
                    }`}
                >
                    <svg aria-hidden="true" className="directional-icon rtl:rotate-180" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3.2" strokeLinecap="round" strokeLinejoin="round">
                        <path d="m9 6 6 6-6 6" />
                    </svg>
                </button>
            )}

            <IconRail groups={groups} activeGroupKey={activeMatch?.groupKey} />
            <CommandPalette open={paletteOpen} onClose={() => setPaletteOpen(false)} groups={groups} />

            <NavDrawer
                open={drawer !== 'closed'}
                mode={drawer}
                groups={groups}
                activeHref={activeMatch?.item.href}
                activeGroupKey={activeMatch?.groupKey}
                activeSectionKey={activeMatch?.sectionKey ?? null}
                direction={direction}
                onClose={closeDrawer}
                panelRef={drawerPanelRef}
                onPin={() => {
                    clearHoverTimer();
                    setDrawer('pinned');
                }}
                contextSwitcher={<ContextSelects />}
                homeHref={homeHref}
            />

            <div className={flush ? 'flex h-dvh flex-col' : ''}>
                {/* Test Mode bar and header stick together and publish their height. */}
                <div ref={stickyRef} className={`z-30 ${flush ? 'shrink-0' : 'sticky top-0'}`}>
                    <SandboxBanner />
                    <header className="shell-header" data-scrolled={scrolled || undefined} data-layout={phone ? 'phone' : layout.mode}>
                        {phone ? (
                            <div className="px-3 pt-[max(0.25rem,env(safe-area-inset-top))] pb-1.5">
                                <div className="flex h-12 items-center gap-2">
                                    {brandBlock}
                                    <div className="ms-auto flex items-center gap-1.5">
                                        {bell}
                                        {profile}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <ContextMenu labelled />
                                    <div className="ms-auto flex items-center gap-1.5">
                                        <SearchTrigger onOpen={() => setPaletteOpen(true)} />
                                        <QuickCreateMenu />
                                    </div>
                                </div>
                            </div>
                        ) : (
                            /* Brand (start) · contextual navigation (centre) · controls (end); two rows when they do not fit. */
                            <div ref={headerRowRef} className={`flex items-center gap-x-3 px-4 sm:px-6 xl:px-8 ${layout.mode === 'stacked' ? 'flex-wrap pt-1' : 'h-[68px] flex-nowrap'}`}>
                                <div className={`flex shrink-0 items-center ${layout.mode === 'stacked' ? 'h-14' : ''}`} style={layout.mode === 'centered' ? { width: layout.side } : undefined}>
                                    <div ref={headerStartRef} className="flex w-max items-center gap-3">
                                        {brandBlock}
                                    </div>
                                </div>
                                <div className={layout.mode === 'stacked' ? 'order-last flex h-[52px] w-full min-w-0 items-center' : 'flex min-w-0 flex-1 items-center'}>
                                    {activeGroup && (
                                        <HeaderTabs
                                            key={activeGroup.key}
                                            group={activeGroup}
                                            activeHref={activeMatch?.item.href}
                                            activeSectionKey={activeMatch?.sectionKey ?? null}
                                            centered={layout.mode !== 'stacked'}
                                        />
                                    )}
                                </div>
                                <div className="ms-auto flex shrink-0 items-center justify-end" style={layout.mode === 'centered' ? { width: layout.side } : undefined}>
                                    <div ref={headerEndRef} className="flex w-max items-center gap-2">
                                        <SearchTrigger onOpen={() => setPaletteOpen(true)} />
                                        <ContextMenu />
                                        <QuickCreateMenu />
                                        <ThemeToggle />
                                        {bell}
                                        {profile}
                                    </div>
                                </div>
                            </div>
                        )}
                    </header>
                </div>

                <div className={`xl:ps-[5.625rem] ${flush ? 'flex min-h-0 flex-1 flex-col' : ''}`}>
                    {flush ? (
                        <main id="erp-main" tabIndex={-1} className="min-h-0 flex-1 overflow-hidden focus:outline-none">{children}</main>
                    ) : (
                        <main id="erp-main" tabIndex={-1} className={`mx-auto min-w-0 px-4 py-4 focus:outline-none max-md:pb-[calc(var(--shell-bottom-h)+1.25rem)] sm:px-6 lg:px-7 lg:pb-12 min-[2000px]:pe-9 ${widthClass}`}>
                            <FinanceReturnLink />
                            <div className="max-md:hidden">
                                <Breadcrumbs crumbs={breadcrumbs} />
                            </div>
                            {phone && activeGroup?.key === 'finance' && <PhoneGroupTabs group={activeGroup} activeSectionKey={activeMatch?.sectionKey} activeHref={activeMatch?.item.href} />}
                            <PageShortcuts items={shortcuts} />
                            <HiddenViewNotice />
                            {children}
                        </main>
                    )}
                </div>
            </div>
            {/* Full-screen workspaces (POS, template studio) keep their whole height and their own bottom actions. */}
            {phone && !flush && <MobileNav model={mobileNav} activeHref={activeMatch?.item.href} />}
        </div>
    );
}

/* ====================================================================== */
/* Icon rail                                                              */
/* ====================================================================== */

function IconRail({ groups, activeGroupKey }: { groups: NavGroup[]; activeGroupKey?: string }) {
    const { t } = useI18n();
    // Floating pill: height follows its content (never full height), centred on the viewport.
    // Opening the full drawer is done from the screen-edge handle / header search, never by hovering icons.
    return (
        <aside
            aria-label={t('shell.mainNavigation')}
            className="glass-nav fixed start-6 top-1/2 z-20 hidden h-max max-h-[calc(100dvh-9rem)] w-[57px] -translate-y-1/2 flex-col items-center rounded-[25px] py-2.5 xl:flex"
        >
            <nav className="flex min-h-0 w-full flex-col items-center gap-2 overflow-y-auto px-[9px] [scrollbar-width:none]">
                {groups.map((group) => {
                    const active = group.key === activeGroupKey;
                    return (
                        <Link
                            key={group.key}
                            href={firstNavItem(group).href}
                            aria-label={group.label}
                            aria-current={active ? 'page' : undefined}
                            className={`group relative flex h-[39px] w-[38px] shrink-0 items-center justify-center rounded-[13px] transition-soft [&>svg]:size-[18px] ${
                                active
                                    ? 'btn-gradient text-primary-fg shadow-[0_6px_12px_rgb(0_117_103/0.2)]'
                                    : 'text-ink-muted hover:bg-accent-soft hover:text-accent'
                            }`}
                        >
                            {group.icon}
                            <RailTooltip label={group.label} />
                        </Link>
                    );
                })}
            </nav>
        </aside>
    );
}

function RailTooltip({ label }: { label: string }) {
    // Visual only — the parent already carries the accessible name.
    return (
        <span
            aria-hidden="true"
            className="pointer-events-none fixed z-50 whitespace-nowrap rounded-lg bg-ink px-2.5 py-1.5 text-[13px] font-semibold text-surface opacity-0 shadow-pop transition-opacity duration-150 group-hover:opacity-100 group-focus-visible:opacity-100"
            style={{ insetInlineStart: '5.25rem' }}
        >
            {label}
        </span>
    );
}

/* ====================================================================== */
/* Full navigation drawer                                                 */
/* ====================================================================== */

function NavDrawer({
    open,
    mode,
    groups,
    activeHref,
    activeGroupKey,
    activeSectionKey,
    direction,
    onClose,
    panelRef: externalPanelRef,
    onPin,
    contextSwitcher,
    homeHref,
}: {
    open: boolean;
    mode: 'closed' | 'hover' | 'pinned';
    groups: NavGroup[];
    activeHref?: string;
    activeGroupKey?: string;
    activeSectionKey: string | null;
    direction: 'ltr' | 'rtl';
    onClose: () => void;
    panelRef: MutableRefObject<HTMLDivElement | null>;
    onPin: () => void;
    contextSwitcher: ReactNode;
    homeHref: string;
}) {
    const { t } = useI18n();
    const panelRef = useRef<HTMLDivElement | null>(null);
    const searchRef = useRef<HTMLInputElement | null>(null);
    const [query, setQuery] = useState('');
    const [openGroups, setOpenGroups] = useState<Record<string, boolean>>({});
    const [openSections, setOpenSections] = useState<Record<string, boolean>>({});

    useEffect(() => {
        if (!open) {
            setQuery('');
            return;
        }
        setOpenGroups((current) => (activeGroupKey ? { ...current, [activeGroupKey]: true } : current));
        if (activeSectionKey) setOpenSections((current) => ({ ...current, [activeSectionKey]: true }));
        if (mode === 'pinned') searchRef.current?.focus();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, mode === 'pinned']);

    // Esc to close, Tab kept inside the drawer, page scroll locked while pinned.
    useEffect(() => {
        if (!open) return;
        const previousOverflow = document.documentElement.style.overflow;
        if (mode === 'pinned') document.documentElement.style.overflow = 'hidden';
        const handler = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
                return;
            }
            if (event.key !== 'Tab' || !panelRef.current) return;
            const focusable = panelRef.current.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), input, select:not([disabled])');
            if (focusable.length === 0) return;
            const first = focusable[0]!;
            const last = focusable[focusable.length - 1]!;
            if (!panelRef.current.contains(document.activeElement)) {
                event.preventDefault();
                first.focus();
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };
        window.addEventListener('keydown', handler);
        return () => {
            document.documentElement.style.overflow = previousOverflow;
            window.removeEventListener('keydown', handler);
        };
    }, [open, mode, onClose]);

    const normalized = query.trim().toLocaleLowerCase();
    const searchResults = useMemo(() => {
        if (!normalized) return null;
        return groups
            .map((group) => {
                const items: NavItem[] = [];
                group.items.forEach((entry) => {
                    const candidates = isNavSection(entry) ? entry.items : [entry];
                    candidates.forEach((item) => {
                        const haystack = `${group.label} ${isNavSection(entry) ? entry.label : ''} ${item.label}`.toLocaleLowerCase();
                        if (haystack.includes(normalized)) items.push(item);
                    });
                });
                return { group, items };
            })
            .filter((result) => result.items.length > 0);
    }, [groups, normalized]);

    const itemLink = (item: NavItem) => {
        const active = activeHref === item.href;
        return (
            <Link
                key={item.href}
                href={item.href}
                aria-current={active ? 'page' : undefined}
                className={`group relative flex min-h-10 items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition-soft ${
                    active ? 'bg-accent-soft font-semibold text-accent' : 'text-ink-muted hover:bg-sage hover:text-ink'
                }`}
            >
                <span aria-hidden="true" className={active ? 'text-accent' : 'text-ink-faint group-hover:text-ink-muted'}>
                    {item.icon}
                </span>
                <span className="min-w-0 truncate">{item.label}</span>
            </Link>
        );
    };

    return (
        <>
            {/* Scrim only when pinned; a hover preview never covers the page with an invisible layer. */}
            {open && mode === 'pinned' && (
                <button
                    type="button"
                    tabIndex={-1}
                    aria-label={t('common.closeMenu')}
                    onClick={onClose}
                    className="animate-overlay-in glass-scrim fixed inset-0 z-40 cursor-default"
                />
            )}
            <div
                id="erp-nav-drawer"
                ref={(node) => {
                    panelRef.current = node;
                    externalPanelRef.current = node;
                }}
                role="dialog"
                aria-modal={mode === 'pinned' ? true : undefined}
                aria-label={t('shell.mainNavigation')}
                hidden={!open}
                onFocus={() => mode === 'hover' && onPin()}
                onPointerDown={() => mode === 'hover' && onPin()}
                className="animate-drawer-in fixed inset-y-0 start-0 z-50 flex w-[88vw] max-w-[22rem] flex-col glass-popover border-y-0 border-s-0 lg:inset-y-3 lg:start-3 lg:rounded-panel lg:border"
            >
                <div className="flex h-16 shrink-0 items-center gap-2.5 border-b border-line px-3">
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label={t('common.closeMenu')}
                        aria-expanded={true}
                        aria-controls="erp-nav-drawer"
                        className="flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-full bg-accent-soft text-accent ring-1 ring-accent/30 transition-soft hover:bg-accent/15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                    >
                        <IconClose />
                    </button>
                    <Link href={homeHref} className="rounded-lg">
                        <BrandLockup />
                    </Link>
                </div>

                <div className="shrink-0 space-y-3 border-b border-line p-3">
                    <label className="relative block">
                        <span className="sr-only">{t('shell.searchNavigation')}</span>
                        <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 start-3 flex items-center text-ink-faint">
                            <IconSearch />
                        </span>
                        <input
                            ref={searchRef}
                            type="search"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('shell.searchNavigation')}
                            className="control-input h-11 rounded-xl bg-raised ps-9"
                        />
                    </label>
                    <div className="sm:hidden">{contextSwitcher}</div>
                </div>

                <nav className="min-h-0 flex-1 overflow-y-auto px-3 py-3" aria-label={t('shell.mainNavigation')}>
                    {searchResults ? (
                        searchResults.length === 0 ? (
                            <p className="px-3 py-6 text-center text-sm text-ink-muted">{t('shell.noNavResults')}</p>
                        ) : (
                            <div className="space-y-4">
                                {searchResults.map(({ group, items }) => (
                                    <div key={group.key}>
                                        <p className="px-3 pb-1 text-[13px] font-medium text-ink-faint">{group.label}</p>
                                        <div className="space-y-0.5">{items.map((item) => itemLink(item))}</div>
                                    </div>
                                ))}
                            </div>
                        )
                    ) : (
                        <ul className="space-y-1">
                            {groups.map((group) => {
                                const expanded = openGroups[group.key] ?? false;
                                const groupActive = activeGroupKey === group.key;
                                return (
                                    <li key={group.key}>
                                        <button
                                            type="button"
                                            onClick={() => setOpenGroups((current) => ({ ...current, [group.key]: !expanded }))}
                                            aria-expanded={expanded}
                                            aria-controls={`drawer-group-${group.key}`}
                                            className={`group flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-start text-[15px] transition-soft ${
                                                groupActive ? 'font-semibold text-ink' : 'font-medium text-ink-muted hover:bg-sage hover:text-ink'
                                            }`}
                                        >
                                            <span aria-hidden="true" className={`[&>svg]:size-[18px] ${groupActive ? 'text-accent' : 'text-ink-faint group-hover:text-ink-muted'}`}>
                                                {group.icon}
                                            </span>
                                            <span className="min-w-0 flex-1 truncate">{group.label}</span>
                                            <DisclosureChevron open={expanded} direction={direction} />
                                        </button>
                                        {expanded && (
                                            <div id={`drawer-group-${group.key}`} className="mt-0.5 mb-1 ms-[1.3rem] space-y-0.5 border-s border-line ps-2">
                                                {group.items.map((entry) => {
                                                    if (!isNavSection(entry)) return itemLink(entry);
                                                    if (entry.items.length === 1) return itemLink(entry.items[0]!);
                                                    const sectionOpen = openSections[entry.key] ?? false;
                                                    return (
                                                        <div key={entry.key}>
                                                            <button
                                                                type="button"
                                                                onClick={() => setOpenSections((current) => ({ ...current, [entry.key]: !sectionOpen }))}
                                                                aria-expanded={sectionOpen}
                                                                aria-controls={`drawer-section-${entry.key}`}
                                                                className={`group flex min-h-10 w-full cursor-pointer items-center gap-2.5 rounded-lg px-3 py-2 text-start text-sm transition-soft ${
                                                                    activeSectionKey === entry.key ? 'font-semibold text-ink' : 'text-ink-muted hover:bg-sage hover:text-ink'
                                                                }`}
                                                            >
                                                                <span aria-hidden="true" className="text-ink-faint">
                                                                    {entry.icon}
                                                                </span>
                                                                <span className="min-w-0 flex-1 truncate">{entry.label}</span>
                                                                <DisclosureChevron open={sectionOpen} direction={direction} />
                                                            </button>
                                                            {sectionOpen && (
                                                                <div id={`drawer-section-${entry.key}`} className="ms-4 space-y-0.5 border-s border-line ps-2">
                                                                    {entry.items.map((item) => itemLink(item))}
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </nav>
            </div>
        </>
    );
}

/* ====================================================================== */
/* Header controls                                                        */
/* ====================================================================== */

const iconButton =
    'glass-pill relative flex size-10 cursor-pointer items-center justify-center rounded-full text-ink-muted transition-soft hover:text-ink [&>svg]:size-[18px]';

function ContextSelects() {
    const { t } = useI18n();
    const { tenant } = usePage<SharedPageProps>().props;
    return (
        <div className="grid gap-3">
            <label className="block">
                <span className="mb-1 block text-xs font-semibold text-ink-muted">{t('common.organization')}</span>
                <select
                    value={tenant.organization?.id ?? ''}
                    onChange={(event) => event.target.value && router.post(`/context/organizations/${event.target.value}`)}
                    className="control-select"
                >
                    <option value="">{t('common.organization')}</option>
                    {tenant.organizations.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.name}
                        </option>
                    ))}
                </select>
            </label>
            <label className="block">
                <span className="mb-1 block text-xs font-semibold text-ink-muted">{t('shell.storeContext')}</span>
                <select
                    value={tenant.store?.id ?? ''}
                    onChange={(event) => event.target.value && router.post(`/context/stores/${event.target.value}`)}
                    disabled={!tenant.organization}
                    className="control-select"
                >
                    <option value="">{t('shell.storeContext')}</option>
                    {tenant.stores.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.name} · {item.code}
                        </option>
                    ))}
                </select>
            </label>
        </div>
    );
}

/** Header search pill → opens the centered global command palette (also Ctrl/⌘+K). */
function SearchTrigger({ onOpen }: { onOpen: () => void }) {
    const { t } = useI18n();
    const mac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
    return (
        <button
            type="button"
            onClick={onOpen}
            aria-label={t('palette.title')}
            title={`${t('palette.title')} (${mac ? '⌘' : 'Ctrl'} K)`}
            aria-haspopup="dialog"
            aria-keyshortcuts="Control+K Meta+K"
            className="glass-pill flex size-11 shrink-0 cursor-pointer items-center justify-center gap-2.5 rounded-full text-sm text-ink-muted transition-soft hover:text-ink md:size-10 lg:max-xl:w-auto lg:max-xl:min-w-[11rem] lg:max-xl:ps-3 lg:max-xl:pe-1.5 2xl:w-auto 2xl:min-w-[11.5rem] 2xl:ps-3 2xl:pe-1.5 [&>svg]:size-[18px]"
        >
            <IconSearch />
            <span className="hidden flex-1 text-start text-[13px] lg:max-xl:inline 2xl:inline">{t('palette.trigger')}</span>
            <kbd className="hidden rounded-md border border-line bg-raised px-1.5 py-0.5 font-sans text-[11px] font-medium text-ink-muted lg:max-xl:inline 2xl:inline">{mac ? '⌘ K' : 'Ctrl K'}</kbd>
        </button>
    );
}

/** Organization/store context — compact trigger showing the active store, selects inside. */
function ContextMenu({ labelled = false }: { labelled?: boolean }) {
    const { t } = useI18n();
    const { tenant } = usePage<SharedPageProps>().props;
    const summary = tenant.store?.name ?? tenant.organization?.name ?? t('shell.storeContext');
    return (
        <div className="min-w-0">
            <Dropdown
                label={t('shell.context')}
                icon={
                    <span className="flex min-w-0 items-center gap-2">
                        <IconStore />
                        <span className={`max-w-40 truncate text-[13px] font-semibold text-ink md:max-lg:max-w-24 ${labelled ? 'inline' : 'hidden md:max-xl:inline 2xl:inline'}`}>{summary}</span>
                        {(labelled || undefined) && <IconChevronDown />}
                    </span>
                }
                hideLabel
                align="end"
                width="w-72"
                buttonClassName="glass-pill flex min-h-11 min-w-11 cursor-pointer items-center justify-center gap-2 rounded-full px-3 text-ink-muted transition-soft hover:text-ink md:min-h-10 md:min-w-10 [&_svg]:size-[17px]"
            >
                <div className="p-2">
                    <p className="mb-3 text-sm font-semibold text-ink">{t('shell.context')}</p>
                    <ContextSelects />
                </div>
            </Dropdown>
        </div>
    );
}

/** Quick create — only real, permitted workflows. */
function QuickCreateMenu() {
    const { t } = useI18n();
    const page = usePage<SharedPageProps & { sandbox?: { active: boolean; restricted?: boolean } }>();
    const { tenant } = page.props;
    const actions = buildQuickActions(t, tenant, {
        supplierInvoicesEnabled: Boolean(page.props.features?.supplier_invoices),
        sandboxActive: Boolean(page.props.sandbox?.active),
        restricted: Boolean(page.props.sandbox?.restricted),
    });

    if (actions.length === 0) return null;

    return (
        <Dropdown
            label={t('shell.create')}
            icon={<IconPlus />}
            align="end"
            width="w-60"
            buttonClassName="btn-gradient flex min-h-11 cursor-pointer items-center gap-1 rounded-full px-3 text-sm font-semibold text-primary-fg transition-soft hover:bg-primary-hover md:min-h-10 md:gap-1.5 lg:px-4 [&_span]:hidden lg:[&_span]:inline"
        >
            {actions.map((action) => (
                <MenuLink key={action.href} href={action.href} icon={action.icon}>
                    {action.label}
                </MenuLink>
            ))}
        </Dropdown>
    );
}

function useTheme() {
    const { t } = useI18n();
    const [dark, setDark] = useState(false);
    useEffect(() => {
        setDark(document.documentElement.dataset.theme === 'dark');
    }, []);
    const toggle = () => {
        const next = !dark;
        setDark(next);
        if (next) document.documentElement.dataset.theme = 'dark';
        else delete document.documentElement.dataset.theme;
        try {
            window.localStorage.setItem('erp.theme', next ? 'dark' : 'light');
        } catch {
            /* storage unavailable */
        }
    };
    return { dark, toggle, label: dark ? t('shell.themeLight') : t('shell.themeDark') };
}

function ThemeToggle() {
    const { dark, toggle, label } = useTheme();
    return (
        <button type="button" onClick={toggle} aria-label={label} title={label} aria-pressed={dark} className={iconButton}>
            {dark ? <IconSun /> : <IconMoon />}
        </button>
    );
}

function ProfileMenu({ userName, userEmail, showSandbox, groups, accountItems, themeEntry }: { userName?: string; userEmail?: string; showSandbox: boolean; groups: NavGroup[]; accountItems: NavItem[]; themeEntry: boolean }) {
    const { t } = useI18n();
    const theme = useTheme();
    const pages = navItems(groups);
    const users = pages.find((item) => item.href.endsWith('/users-access'));
    const company = pages.find((item) => item.href === '/document-profile');
    const initial = (userName ?? '?').trim().charAt(0).toUpperCase();
    return (
        <Dropdown
            label={userName ?? t('common.profile')}
            icon={
                <span aria-hidden="true" className="grid size-8 place-items-center rounded-full bg-ink text-[13px] font-semibold text-surface">
                    {initial}
                </span>
            }
            hideLabel
            align="end"
            width="w-64"
            buttonClassName="glass-pill flex min-h-11 min-w-11 cursor-pointer items-center justify-center rounded-full p-1 transition-soft hover:ring-2 hover:ring-accent/30 md:min-h-10 md:min-w-10"
        >
            <div className="px-3 py-2">
                <p className="text-sm font-semibold text-ink">{userName}</p>
                <p className="truncate text-[13px] text-ink-muted">{userEmail}</p>
            </div>
            {accountItems.map((item) => (
                <MenuLink key={item.href} href={item.href}>
                    {item.label}
                </MenuLink>
            ))}
            {(users || company || showSandbox) && <div className="my-1 border-t border-line" />}
            {users && <MenuLink href={users.href}>{users.label}</MenuLink>}
            {company && <MenuLink href={company.href}>{t('common.organizationSettings')}</MenuLink>}
            {showSandbox && <MenuLink href="/test-mode">{t('sandboxPage.title')}</MenuLink>}
            <div className="my-1 border-t border-line" />
            {themeEntry && (
                <button type="button" onClick={theme.toggle} className="flex min-h-11 w-full cursor-pointer items-center gap-2.5 rounded-lg px-3 py-2 text-start text-sm text-ink transition-soft hover:bg-sage">
                    <span aria-hidden="true" className="text-ink-faint">
                        {theme.dark ? <IconSun /> : <IconMoon />}
                    </span>
                    {theme.label}
                </button>
            )}
            <LocaleSwitcher />
            <div className="my-1 border-t border-line" />
            <button
                type="button"
                onClick={() => router.post('/logout')}
                className="block min-h-10 w-full cursor-pointer rounded-lg px-3 py-2 text-start text-sm font-medium text-danger transition-soft hover:bg-danger-soft"
            >
                {t('common.logout')}
            </button>
        </Dropdown>
    );
}
