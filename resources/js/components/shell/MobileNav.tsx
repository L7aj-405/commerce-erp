import { Sheet } from '@/components/ui/Sheet';
import { useI18n } from '@/i18n';
import { IconChevronDown, IconMore, isNavSection } from '@/layouts/navigation';
import type { MobileNav as MobileNavModel, NavEntry, NavGroup, NavItem } from '@/layouts/navigation';
import { Link, usePage } from '@inertiajs/react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';

/** Phone bottom bar with its sheets. Content comes entirely from the permission-filtered registry (buildMobileNav). */
export default function MobileNav({ model, activeHref }: { model: MobileNavModel; activeHref?: string }) {
    const { t } = useI18n();
    const url = usePage().url;
    const barRef = useRef<HTMLElement | null>(null);
    /** Key of the open sheet: a slot key or "more". */
    const [sheet, setSheet] = useState<string | null>(null);
    useEffect(() => setSheet(null), [url]);

    // Pages keep their content and sticky actions clear of the bar.
    useLayoutEffect(() => {
        const bar = barRef.current;
        if (!bar) return;
        const publish = () => document.documentElement.style.setProperty('--shell-bottom-h', `${bar.offsetHeight}px`);
        publish();
        const observer = new ResizeObserver(publish);
        observer.observe(bar);
        return () => {
            observer.disconnect();
            document.documentElement.style.removeProperty('--shell-bottom-h');
        };
    }, []);

    const slot = model.slots.find((candidate) => candidate.key === sheet);
    if (model.slots.length === 0 && model.more.length === 0) return null;

    const content = (icon: ReactNode, label: string, active: boolean) => (
        <>
            <span aria-hidden="true" className={`flex h-6 items-center justify-center [&>svg]:size-[19px] ${active ? 'text-accent' : 'text-ink-muted'}`}>
                {icon}
            </span>
            <span className={`w-full truncate text-center text-[11px] leading-4 ${active ? 'font-semibold text-accent' : 'font-medium text-ink-muted'}`}>{label}</span>
        </>
    );
    // The active destination sits on a soft teal tile behind both its icon and its label.
    const itemClass = (active: boolean) =>
        `flex min-h-[52px] min-w-11 flex-1 cursor-pointer flex-col items-center justify-center gap-0.5 rounded-2xl px-0.5 transition-soft focus-visible:outline-2 focus-visible:outline-primary ${active ? 'bg-accent-soft' : ''}`;

    return (
        <>
            <nav ref={barRef} aria-label={t('nav.ia.bottomNavigation')} data-mobile-bar className="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-surface/95 px-1.5 pt-1 pb-[max(0.25rem,env(safe-area-inset-bottom))] backdrop-blur-lg">
                <ul className="flex items-stretch gap-1">
                    {model.slots.map((item) => (
                        <li key={item.key} className="flex min-w-0 flex-1">
                            {item.href ? (
                                <Link href={item.href} aria-current={item.active ? 'page' : undefined} className={itemClass(item.active)}>
                                    {content(item.icon, item.label, item.active)}
                                </Link>
                            ) : (
                                <button type="button" aria-haspopup="dialog" aria-expanded={sheet === item.key} aria-current={item.active ? 'true' : undefined} onClick={() => setSheet(item.key)} className={itemClass(item.active)}>
                                    {content(item.icon, item.label, item.active)}
                                </button>
                            )}
                        </li>
                    ))}
                    {model.more.length > 0 && (
                        <li className="flex min-w-0 flex-1">
                            <button type="button" aria-haspopup="dialog" aria-expanded={sheet === 'more'} aria-current={model.moreActive ? 'true' : undefined} onClick={() => setSheet('more')} className={itemClass(model.moreActive)}>
                                {content(<IconMore />, t('shell.more'), model.moreActive)}
                            </button>
                        </li>
                    )}
                </ul>
            </nav>

            <Sheet open={sheet !== null} onClose={() => setSheet(null)} side="bottom" title={sheet === 'more' ? t('shell.more') : slot?.label}>
                <div className="p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]" data-mobile-sheet={sheet ?? undefined}>
                    {sheet === 'more' ? (
                        <MoreGroups groups={model.more} activeHref={activeHref} onNavigate={() => setSheet(null)} />
                    ) : (
                        // A slot made of one section lists its pages without repeating the section name.
                        <Entries entries={slot?.entries ?? []} activeHref={activeHref} onNavigate={() => setSheet(null)} headings={(slot?.entries.length ?? 0) > 1} />
                    )}
                </div>
            </Sheet>
        </>
    );
}

function Entries({ entries, activeHref, onNavigate, headings = true }: { entries: NavEntry[]; activeHref?: string; onNavigate: () => void; headings?: boolean }) {
    const link = (item: NavItem) => {
        const active = activeHref === item.href;
        return (
            <li key={item.href}>
                <Link
                    href={item.href}
                    onClick={onNavigate}
                    aria-current={active ? 'page' : undefined}
                    className={`flex min-h-12 items-center gap-3 rounded-xl px-3 text-[15px] transition-soft ${active ? 'bg-accent-soft font-semibold text-accent' : 'text-ink hover:bg-sage'}`}
                >
                    <span aria-hidden="true" className={active ? 'text-accent' : 'text-ink-faint'}>
                        {item.icon}
                    </span>
                    <span className="min-w-0 truncate">{item.label}</span>
                </Link>
            </li>
        );
    };

    return (
        <ul className="space-y-0.5">
            {entries.map((entry) => {
                if (!isNavSection(entry)) return link(entry);
                // Contextual actions are offered by their sibling page; alone, they are the destination.
                const pages = entry.items.filter((item, _, all) => !item.contextual || all.length === 1);
                if (pages.length === 1 || !headings) return pages.map(link);
                return (
                    <li key={entry.key}>
                        <p className="px-3 pt-2 pb-1 text-[13px] font-medium text-ink-faint">{entry.label}</p>
                        <ul className="space-y-0.5 ps-2">{pages.map(link)}</ul>
                    </li>
                );
            })}
        </ul>
    );
}

/** The remaining modules, one disclosure each so the sheet stays short; the current module starts open. */
function MoreGroups({ groups, activeHref, onNavigate }: { groups: NavGroup[]; activeHref?: string; onNavigate: () => void }) {
    const holds = (group: NavGroup) => group.items.some((entry) => (isNavSection(entry) ? entry.items.some((item) => item.href === activeHref) : entry.href === activeHref));
    const [open, setOpen] = useState<string | null>(() => groups.find(holds)?.key ?? null);

    return (
        <ul className="space-y-1">
            {groups.map((group) => {
                const expanded = open === group.key;
                return (
                    <li key={group.key}>
                        <button
                            type="button"
                            aria-expanded={expanded}
                            onClick={() => setOpen(expanded ? null : group.key)}
                            className={`flex min-h-12 w-full cursor-pointer items-center gap-3 rounded-xl px-3 text-start text-[15px] font-semibold transition-soft hover:bg-sage ${holds(group) ? 'text-accent' : 'text-ink'}`}
                        >
                            <span aria-hidden="true" className="[&>svg]:size-[18px]">
                                {group.icon}
                            </span>
                            <span className="min-w-0 flex-1 truncate">{group.label}</span>
                            <span aria-hidden="true" className={`text-ink-faint transition-transform motion-reduce:transition-none ${expanded ? 'rotate-180' : ''}`}>
                                <IconChevronDown />
                            </span>
                        </button>
                        {expanded && (
                            <div className="ms-3 border-s border-line ps-1">
                                <Entries entries={group.items} activeHref={activeHref} onNavigate={onNavigate} />
                            </div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
