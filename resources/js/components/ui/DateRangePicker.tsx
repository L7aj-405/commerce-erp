import { addDays, addMonths, format, parse, todayValue, utc } from './DatePicker';
import { useFloatingPanel } from '@/hooks/useFloatingPanel';
import { useI18n } from '@/i18n';
import { pickDay, rangeText, type DayRange } from '@/utils/invoiceRegister';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent as ReactKeyboardEvent } from 'react';
import { createPortal } from 'react-dom';

/**
 * One compact control for a date interval, with a single calendar popover: first click = start, second = end (the same
 * day twice = one day), highlighted interval, then Apply. Escape or an outside click discards the unapplied choice.
 * Keyboard: arrows move by day / week (mirrored in RTL), PageUp / PageDown by month, Home / End by week.
 * Values are plain `YYYY-MM-DD` calendar days.
 */
export default function DateRangePicker({
    from,
    to,
    onApply,
    min,
    max,
    label,
    placeholder,
    className = '',
}: {
    from: string | null;
    to: string | null;
    /** Both empty when the interval is cleared. */
    onApply: (from: string, to: string) => void;
    min?: string;
    max?: string;
    label: string;
    placeholder: string;
    className?: string;
}) {
    const { t, locale, direction } = useI18n();
    const intlLocale = locale === 'ar' ? 'ar-MA' : 'fr-FR';
    const clamp = (day: string) => (min && day < min ? min : max && day > max ? max : day);
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState<DayRange>({ from: '', to: '' });
    const [hover, setHover] = useState('');
    const [focused, setFocused] = useState(() => clamp(from ?? todayValue()));
    const triggerRef = useRef<HTMLButtonElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const gridRef = useRef<HTMLDivElement>(null);
    const focusGrid = useRef(false);
    const titleId = useId();
    const { style } = useFloatingPanel(open, triggerRef, panelRef, { align: 'start' });
    const text = rangeText(from, to);

    const fmt = useMemo(() => {
        const opts = (o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(intlLocale, { timeZone: 'UTC', ...o });

        return {
            long: opts({ weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }),
            monthYear: opts({ month: 'long', year: 'numeric' }),
            weekday: opts({ weekday: 'narrow' }),
            weekdayLong: opts({ weekday: 'long' }),
            day: opts({ day: 'numeric' }),
        };
    }, [intlLocale]);
    const cap = (value: string) => value.charAt(0).toLocaleUpperCase(intlLocale) + value.slice(1);

    const close = (restore = true) => {
        setOpen(false);
        setHover('');
        if (restore) requestAnimationFrame(() => triggerRef.current?.focus());
    };
    const openPicker = () => {
        setDraft({ from: from ?? '', to: to ?? '' });
        setFocused(clamp(from ?? to ?? min ?? todayValue()));
        focusGrid.current = true;
        setOpen(true);
    };
    const apply = (range: DayRange) => {
        close();
        onApply(range.from, range.to || range.from);
    };

    useEffect(() => {
        if (!open || !focusGrid.current) return;
        const frame = requestAnimationFrame(() => {
            focusGrid.current = false;
            gridRef.current?.querySelector<HTMLButtonElement>(`[data-day="${focused}"]`)?.focus();
        });

        return () => cancelAnimationFrame(frame);
    }, [open, focused]);

    useEffect(() => {
        if (!open) return;
        const onPointer = (event: PointerEvent) => {
            const target = event.target as Node;
            if (!panelRef.current?.contains(target) && !triggerRef.current?.contains(target)) close(false);
        };
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();

                return;
            }
            // Tab stays inside the portalled calendar.
            const panel = panelRef.current;
            if (event.key !== 'Tab' || !panel?.contains(document.activeElement)) return;
            const items = Array.from(panel.querySelectorAll<HTMLElement>('button:not([disabled]):not([tabindex="-1"])'));
            if (items.length === 0) return;
            event.preventDefault();
            const index = items.indexOf(document.activeElement as HTMLElement);
            items[(index + (event.shiftKey ? -1 : 1) + items.length) % items.length]!.focus();
        };
        document.addEventListener('pointerdown', onPointer);
        document.addEventListener('keydown', onKey, true);

        return () => {
            document.removeEventListener('pointerdown', onPointer);
            document.removeEventListener('keydown', onKey, true);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const onGridKey = (event: ReactKeyboardEvent) => {
        const horizontal = direction === 'rtl' ? -1 : 1;
        const weekday = (utc(parse(focused)).getUTCDay() + 6) % 7; // Monday = 0
        const moves: Record<string, () => string> = {
            ArrowRight: () => addDays(focused, horizontal),
            ArrowLeft: () => addDays(focused, -horizontal),
            ArrowDown: () => addDays(focused, 7),
            ArrowUp: () => addDays(focused, -7),
            PageDown: () => addMonths(focused, 1),
            PageUp: () => addMonths(focused, -1),
            Home: () => addDays(focused, -weekday),
            End: () => addDays(focused, 6 - weekday),
        };
        const move = moves[event.key];
        if (!move) return;
        event.preventDefault();
        focusGrid.current = true;
        setFocused(clamp(move()));
    };

    const { y, m } = parse(focused);
    const firstOfMonth = format({ y, m, d: 1 });
    const gridStart = addDays(firstOfMonth, -((utc(parse(firstOfMonth)).getUTCDay() + 6) % 7));
    const weeks = Array.from({ length: 6 }, (_, w) => Array.from({ length: 7 }, (_, d) => addDays(gridStart, w * 7 + d)));
    // The interval being shown: the draft, previewing the end under the pointer.
    const other = draft.to || hover || draft.from;
    const [low, high] = draft.from <= other ? [draft.from, other] : [other, draft.from];
    const today = todayValue();
    const iconButton =
        'grid size-9 shrink-0 cursor-pointer place-items-center rounded-full text-ink-muted transition-soft hover:bg-sage hover:text-ink focus-visible:outline-2 focus-visible:outline-primary disabled:pointer-events-none disabled:opacity-35';
    const chevron = (path: string) => (
        <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="rtl:-scale-x-100">
            <path d={path} />
        </svg>
    );

    return (
        <div className={`relative min-w-0 ${className}`}>
            <button
                ref={triggerRef}
                type="button"
                onClick={() => (open ? close() : openPicker())}
                onKeyDown={(event) => {
                    if (event.key === 'ArrowDown' && !open) {
                        event.preventDefault();
                        openPicker();
                    }
                }}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-label={`${label} : ${text || placeholder}`}
                className={`flex h-10 w-full min-w-0 cursor-pointer items-center gap-2 rounded-field border ps-3 text-start text-sm transition-soft ${text ? 'border-accent/35 bg-accent-soft pe-9' : 'border-line-strong bg-surface pe-3'}`}
            >
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" className="shrink-0 text-ink-muted">
                    <rect x="3" y="5" width="18" height="16" rx="2.5" />
                    <path d="M8 3v4M16 3v4M3 10h18" />
                </svg>
                {text ? (
                    <span dir="ltr" className="min-w-0 truncate font-medium text-ink tabular-nums">
                        {text}
                    </span>
                ) : (
                    <span className="min-w-0 truncate text-ink-muted">{placeholder}</span>
                )}
            </button>
            {text && (
                <button
                    type="button"
                    onClick={() => {
                        onApply('', '');
                        triggerRef.current?.focus();
                    }}
                    aria-label={t('fir.range.clear')}
                    className="absolute end-1 top-1/2 grid size-7 -translate-y-1/2 cursor-pointer place-items-center rounded-full text-ink-muted transition-soft hover:bg-surface hover:text-ink focus-visible:outline-2 focus-visible:outline-primary"
                >
                    <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
                        <path d="M18 6 6 18M6 6l12 12" />
                    </svg>
                </button>
            )}

            {open &&
                createPortal(
                    <div
                        ref={panelRef}
                        role="dialog"
                        aria-modal="false"
                        aria-label={label}
                        dir={direction}
                        style={style}
                        className="animate-overlay-in glass-popover z-[90] w-[19.5rem] max-w-[calc(100vw-1rem)] overflow-y-auto overscroll-contain rounded-2xl p-3"
                    >
                        <div className="mb-2 flex items-center justify-between gap-1">
                            <button type="button" className={iconButton} onClick={() => setFocused(clamp(addMonths(focused, -1)))} disabled={Boolean(min && firstOfMonth.slice(0, 7) <= min.slice(0, 7))} aria-label={t('monthPicker.previousMonth')}>
                                {chevron('m15 6-6 6 6 6')}
                            </button>
                            <p id={titleId} aria-live="polite" className="text-base font-bold text-ink tabular-nums">
                                {cap(fmt.monthYear.format(utc(parse(firstOfMonth))))}
                            </p>
                            <button type="button" className={iconButton} onClick={() => setFocused(clamp(addMonths(focused, 1)))} disabled={Boolean(max && firstOfMonth.slice(0, 7) >= max.slice(0, 7))} aria-label={t('monthPicker.nextMonth')}>
                                {chevron('m9 6 6 6-6 6')}
                            </button>
                        </div>

                        <div ref={gridRef} role="grid" aria-labelledby={titleId} aria-multiselectable="true" onKeyDown={onGridKey} onMouseLeave={() => setHover('')}>
                            <div role="row" className="mb-1 grid grid-cols-7">
                                {weeks[0]!.map((day) => (
                                    <span key={day} role="columnheader" aria-label={cap(fmt.weekdayLong.format(utc(parse(day))))} className="grid h-7 place-items-center text-xs font-semibold text-ink-muted">
                                        {fmt.weekday.format(utc(parse(day)))}
                                    </span>
                                ))}
                            </div>
                            {weeks.map((week) => (
                                <div role="row" key={week[0]} className="grid grid-cols-7 gap-y-0.5">
                                    {week.map((day) => {
                                        const disabled = Boolean((min && day < min) || (max && day > max));
                                        const edge = Boolean(draft.from) && (day === low || day === high);
                                        const inside = Boolean(draft.from) && day > low && day < high;

                                        return (
                                            <button
                                                key={day}
                                                type="button"
                                                role="gridcell"
                                                data-day={day}
                                                aria-selected={edge || inside}
                                                aria-current={day === today ? 'date' : undefined}
                                                aria-label={cap(fmt.long.format(utc(parse(day))))}
                                                disabled={disabled}
                                                tabIndex={day === focused ? 0 : -1}
                                                onClick={() => {
                                                    setDraft((current) => pickDay(current, day));
                                                    setHover('');
                                                }}
                                                onMouseEnter={() => !draft.to && setHover(day)}
                                                onFocus={() => setFocused(day)}
                                                className={`grid h-10 cursor-pointer place-items-center text-sm tabular-nums transition-soft focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary disabled:cursor-not-allowed disabled:opacity-30 ${
                                                    edge
                                                        ? 'rounded-xl bg-primary font-semibold text-primary-fg'
                                                        : inside
                                                          ? 'bg-accent-soft text-ink'
                                                          : `rounded-xl hover:bg-sage ${parse(day).m === m ? 'text-ink' : 'text-ink-faint'}`
                                                } ${day === today && !edge ? 'font-semibold ring-1 ring-primary/45 ring-inset' : ''}`}
                                            >
                                                {fmt.day.format(utc(parse(day)))}
                                            </button>
                                        );
                                    })}
                                </div>
                            ))}
                        </div>

                        <p role="status" className="mt-2 text-xs text-ink-muted">
                            {!draft.from ? t('fir.range.pickStart') : !draft.to ? t('fir.range.pickEnd') : <bdi dir="ltr">{rangeText(draft.from, draft.to)}</bdi>}
                        </p>
                        <div className="mt-2 flex items-center justify-between gap-2 border-t border-line pt-2.5">
                            <button
                                type="button"
                                onClick={() => {
                                    close();
                                    if (from || to) onApply('', '');
                                }}
                                disabled={!draft.from && !from && !to}
                                className="min-h-9 cursor-pointer rounded-lg px-2.5 text-[13px] font-semibold text-ink-muted transition-soft hover:bg-sage hover:text-ink focus-visible:outline-2 focus-visible:outline-primary disabled:cursor-default disabled:opacity-40"
                            >
                                {t('fir.range.clear')}
                            </button>
                            <button
                                type="button"
                                onClick={() => apply(draft)}
                                disabled={!draft.from}
                                className="min-h-9 cursor-pointer rounded-lg bg-primary px-3.5 text-[13px] font-semibold text-primary-fg focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:cursor-default disabled:opacity-40"
                            >
                                {t('fir.range.apply')}
                            </button>
                        </div>
                    </div>,
                    document.body,
                )}
        </div>
    );
}
