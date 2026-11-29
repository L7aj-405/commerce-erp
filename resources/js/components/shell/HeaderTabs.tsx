import { Dropdown, MenuLink, useDismiss } from '@/components/ui/Menu';
import { useFloatingPanel } from '@/hooks/useFloatingPanel';
import { useI18n } from '@/i18n';
import { entryItem, fitTabs, IconChevronDown, IconMore, isNavSection, submenuItems } from '@/layouts/navigation';
import type { NavEntry, NavGroup, NavItem } from '@/layouts/navigation';
import { Link } from '@inertiajs/react';
import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import type { KeyboardEvent as ReactKeyboardEvent, PointerEvent as ReactPointerEvent } from 'react';
import { createPortal } from 'react-dom';
import { SUBMENU_CLOSE_DELAY, SUBMENU_OPEN_DELAY, submenuNext } from './shellLogic';
import type { SubmenuEvent, SubmenuState } from './shellLogic';

const entryKey = (entry: NavEntry) => (isNavSection(entry) ? entry.key : entry.href);

/** Rounded pill; the active module page or section is filled with the primary teal. */
export function pillClass(active: boolean) {
    return `inline-flex h-10 max-w-full cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-full px-3.5 text-sm tracking-[-0.01em] transition-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary 2xl:px-4 2xl:text-[15px] ${
        active
            ? 'btn-gradient font-semibold text-primary-fg shadow-[0_6px_14px_rgb(0_117_103/0.22)]'
            : 'font-medium text-ink hover:bg-surface/80 aria-expanded:bg-surface/80'
    }`;
}

/**
 * Level 2: the primary entries of the active module. An entry with several permitted pages opens a floating submenu;
 * any other entry is a direct link. Tabs that cannot fit move into "More", the active one always stays.
 */
export default function HeaderTabs({ group, activeHref, activeSectionKey, centered }: { group: NavGroup; activeHref?: string; activeSectionKey: string | null; centered: boolean }) {
    const { t } = useI18n();
    const containerRef = useRef<HTMLElement | null>(null);
    const measureRef = useRef<HTMLDivElement | null>(null);
    const isActive = (entry: NavEntry) => (isNavSection(entry) ? entry.key === activeSectionKey : entry.href === activeHref);
    const activeIndex = group.items.findIndex(isActive);
    const [shown, setShown] = useState<number[]>(() => group.items.map((_, index) => index));

    const recompute = useCallback(() => {
        const container = containerRef.current;
        const measure = measureRef.current;
        if (!container || !measure) return;
        const widths = Array.from(measure.children).map((child) => (child as HTMLElement).offsetWidth + 8);
        const moreWidth = widths.pop() ?? 96; // last measured child is the More button
        const next = fitTabs(widths, moreWidth, container.clientWidth + 8, activeIndex);
        setShown((current) => (current.join() === next.join() ? current : next));
    }, [activeIndex]);

    useLayoutEffect(() => {
        recompute();
        const observer = new ResizeObserver(recompute);
        if (containerRef.current) observer.observe(containerRef.current);
        void document.fonts?.ready.then(recompute);
        return () => observer.disconnect();
    }, [recompute, group]);

    const visible = group.items.filter((_, index) => shown.includes(index));
    const overflow = group.items.filter((_, index) => !shown.includes(index));
    const overflowActive = overflow.some(isActive);

    return (
        <nav aria-label={t('shell.moduleNavigation')} ref={containerRef} className="relative w-full min-w-0">
            {/* Measuring row mirrors the real pill widths (bold, the widest state), clipped so it never widens the page. */}
            <div aria-hidden="true" className="pointer-events-none invisible absolute top-0 start-0 size-0 overflow-hidden">
                <div ref={measureRef} data-tab-measure className="flex w-max gap-2 whitespace-nowrap [&>*]:shrink-0">
                    {group.items.map((entry) => (
                        <span key={entryKey(entry)} className={pillClass(true)}>
                            {entry.label}
                            {submenuItems(entry).length > 0 && <IconChevronDown />}
                        </span>
                    ))}
                    <span className={pillClass(true)}>
                        <IconMore />
                        {t('shell.more')}
                        <IconChevronDown />
                    </span>
                </div>
            </div>

            <ul className={`flex min-w-0 items-center gap-2 ${centered ? 'justify-center' : ''}`}>
                {visible.map((entry) => {
                    const active = isActive(entry);
                    const items = submenuItems(entry);
                    const target = entryItem(entry).href;
                    return (
                        <li key={entryKey(entry)} className={active ? 'min-w-0' : 'shrink-0'}>
                            {items.length > 0 ? (
                                <Submenu label={entry.label} items={items} active={active} activeHref={activeHref} />
                            ) : (
                                <Link href={target} aria-current={active ? (target === activeHref ? 'page' : 'true') : undefined} className={pillClass(active)}>
                                    <span className="truncate">{entry.label}</span>
                                </Link>
                            )}
                        </li>
                    );
                })}
                {overflow.length > 0 && (
                    <li className="shrink-0">
                        {/* Only the tabs that do not fit; a section keeps its heading and pages so nothing becomes unreachable. */}
                        <Dropdown label={t('shell.more')} icon={<IconMore />} active={overflowActive} buttonClassName={pillClass(overflowActive)} align="end" width="w-64">
                            {overflow.map((entry) =>
                                submenuItems(entry).length > 0 ? (
                                    <div key={entryKey(entry)} role="group" aria-label={entry.label}>
                                        <p className="px-3 pt-2 pb-1 text-[13px] font-medium text-ink-faint">{entry.label}</p>
                                        {submenuItems(entry).map((item) => (
                                            <MenuLink key={item.href} href={item.href} active={activeHref === item.href} icon={item.icon}>
                                                {item.label}
                                            </MenuLink>
                                        ))}
                                    </div>
                                ) : (
                                    <MenuLink key={entryKey(entry)} href={entryItem(entry).href} active={isActive(entry)} icon={entry.icon}>
                                        {entry.label}
                                    </MenuLink>
                                ),
                            )}
                        </Dropdown>
                    </li>
                )}
            </ul>
        </nav>
    );
}

/** Disclosure menu under a pill: hover preview for mice (with intent delays), click / tap / keyboard to keep it open. */
function Submenu({ label, items, active, activeHref }: { label: string; items: NavItem[]; active: boolean; activeHref?: string }) {
    const [state, setState] = useState<SubmenuState>('closed');
    const open = state !== 'closed';
    const buttonRef = useRef<HTMLButtonElement | null>(null);
    const panelRef = useRef<HTMLDivElement | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const focusTarget = useRef<'first' | 'last' | null>(null);
    const panelId = useId();
    const floating = useFloatingPanel(open, buttonRef, panelRef, { align: 'start', gap: 10 });

    const send = useCallback((event: SubmenuEvent) => {
        window.clearTimeout(timer.current);
        setState((current) => submenuNext(current, event));
    }, []);
    const later = (event: SubmenuEvent, delay: number) => {
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => send(event), delay);
    };
    useEffect(() => () => window.clearTimeout(timer.current), []);
    const dismiss = useCallback(() => send('dismiss'), [send]);
    useDismiss(open, dismiss, [buttonRef, panelRef]);

    const links = () => Array.from(panelRef.current?.querySelectorAll<HTMLElement>('a[href]') ?? []);
    useEffect(() => {
        if (!open || !focusTarget.current) return;
        const list = links();
        (focusTarget.current === 'last' ? list[list.length - 1] : list[0])?.focus();
        focusTarget.current = null;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, state]);

    const hover = {
        onPointerEnter: (event: ReactPointerEvent) => {
            if (event.pointerType !== 'mouse') return;
            if (open) window.clearTimeout(timer.current);
            else later('hover-open', SUBMENU_OPEN_DELAY);
        },
        onPointerLeave: (event: ReactPointerEvent) => {
            if (event.pointerType === 'mouse') later('hover-close', SUBMENU_CLOSE_DELAY);
        },
    };
    const close = () => {
        send('dismiss');
        buttonRef.current?.focus();
    };

    function onPanelKeyDown(event: ReactKeyboardEvent<HTMLDivElement>) {
        if (event.key === 'Escape') {
            event.stopPropagation();
            close();
            return;
        }
        if (event.key === 'Tab') {
            close(); // the panel is portalled: continue from the trigger
            return;
        }
        const list = links();
        const index = list.indexOf(document.activeElement as HTMLElement);
        const next = { ArrowDown: (index + 1) % list.length, ArrowUp: (index - 1 + list.length) % list.length, Home: 0, End: list.length - 1 }[event.key];
        if (next === undefined) return;
        event.preventDefault();
        list[next]?.focus();
    }

    return (
        <>
            <button
                ref={buttonRef}
                type="button"
                aria-haspopup="true"
                aria-expanded={open}
                aria-controls={open ? panelId : undefined}
                aria-current={active ? 'true' : undefined}
                data-submenu={label}
                className={pillClass(active)}
                onClick={(event) => {
                    // Enter / Space produce a click without pointer detail: move into the menu.
                    if (event.detail === 0 && state !== 'pinned') focusTarget.current = 'first';
                    send('click');
                }}
                onKeyDown={(event) => {
                    if (event.key === 'Escape' && open) {
                        event.stopPropagation();
                        send('dismiss');
                    }
                    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
                    event.preventDefault();
                    focusTarget.current = event.key === 'ArrowUp' ? 'last' : 'first';
                    send('keyboard-open');
                }}
                {...hover}
            >
                <span className="truncate">{label}</span>
                <span aria-hidden="true" className={`transition-transform motion-reduce:transition-none ${open ? 'rotate-180' : ''}`}>
                    <IconChevronDown />
                </span>
            </button>
            {open &&
                createPortal(
                    <div
                        ref={panelRef}
                        id={panelId}
                        dir={floating.direction}
                        style={floating.style}
                        onKeyDown={onPanelKeyDown}
                        onClick={(event) => (event.target as HTMLElement).closest('a') && send('dismiss')}
                        data-submenu-panel={label}
                        className="animate-overlay-in glass-popover z-[45] w-60 max-w-[calc(100vw-1rem)] space-y-1 overflow-y-auto rounded-2xl p-2"
                        {...hover}
                    >
                        {/* Covers the visual gap so the pointer can travel from the pill to the menu. */}
                        <span aria-hidden="true" className="absolute inset-x-0 -top-2.5 h-2.5" />
                        {items.map((item) => (
                            <MenuLink key={item.href} href={item.href} active={activeHref === item.href} icon={item.icon}>
                                {item.label}
                            </MenuLink>
                        ))}
                    </div>,
                    document.body,
                )}
        </>
    );
}
