/*
 * Behaviour of the responsive shell that does not depend on React or the DOM, so it can be tested directly.
 * Navigation content and permissions stay in the registry (layouts/navigation.tsx).
 */

/** Hover-intent delays of the header submenus (ms). */
export const SUBMENU_OPEN_DELAY = 120;
export const SUBMENU_CLOSE_DELAY = 200;

/** `hover` closes when the pointer leaves; `pinned` (click, tap or keyboard) closes only when asked. */
export type SubmenuState = 'closed' | 'hover' | 'pinned';
export type SubmenuEvent = 'hover-open' | 'hover-close' | 'click' | 'keyboard-open' | 'dismiss';

export function submenuNext(state: SubmenuState, event: SubmenuEvent): SubmenuState {
    switch (event) {
        case 'hover-open':
            return state === 'closed' ? 'hover' : state;
        case 'hover-close':
            return state === 'hover' ? 'closed' : state;
        // A click on a menu the pointer just previewed keeps it open; a second click closes it.
        case 'click':
            return state === 'pinned' ? 'closed' : 'pinned';
        case 'keyboard-open':
            return 'pinned';
        case 'dismiss':
            return 'closed';
    }
}

/** One row with the tabs centred, one row with the tabs in the remaining room, or two rows. */
export type HeaderMode = 'centered' | 'inline' | 'stacked';

/** Single-row headers start at this viewport width; touch tablets keep two rows up to TOUCH_STACK_MAX. */
export const SINGLE_ROW_MIN = 1280;
export const TOUCH_STACK_MAX = 1366;

export function headerMode({
    viewport,
    coarse,
    inner,
    start,
    end,
    tabs,
    gap = 12,
}: {
    viewport: number;
    coarse: boolean;
    /** Usable width of the header row, and the natural widths of its three regions. */
    inner: number;
    start: number;
    end: number;
    tabs: number;
    gap?: number;
}): HeaderMode {
    if (viewport < SINGLE_ROW_MIN || (coarse && viewport <= TOUCH_STACK_MAX)) return 'stacked';
    if (inner - 2 * Math.max(start, end) - 2 * gap >= tabs) return 'centered';
    return inner - start - end - 2 * gap >= tabs ? 'inline' : 'stacked';
}
