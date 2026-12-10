import { useI18n } from '@/i18n';
import { entryItem, isNavSection, type NavGroup } from '@/layouts/navigation';
import { Link } from '@inertiajs/react';

/**
 * Phone-only destination bar for a group whose destinations are all primary (Finance: five). Derived from the
 * same registry entries as the desktop header tabs: it never keeps a route list of its own. Equal-width cells, icon over
 * label, no horizontal scrolling; ~56px, so it costs far less than a stacked header.
 */
export default function PhoneGroupTabs({ group, activeHref, activeSectionKey }: { group: NavGroup; activeHref?: string; activeSectionKey?: string | null }) {
    const { t } = useI18n();
    if (group.items.length < 2) return null;
    return (
        <nav aria-label={t('nav.fin.destinations')} className="-mx-1 mb-3 md:hidden" data-phone-group-tabs>
            <ul className="grid gap-1" style={{ gridTemplateColumns: `repeat(${group.items.length > 5 ? 3 : group.items.length}, minmax(0, 1fr))` }}>
                {group.items.map((entry) => {
                    const item = entryItem(entry);
                    const active = isNavSection(entry) ? entry.key === activeSectionKey : item.href === activeHref;
                    const label = isNavSection(entry) ? entry.label : item.label;
                    const icon = isNavSection(entry) ? entry.icon : item.icon;
                    return (
                        <li key={item.href}>
                            <Link
                                href={item.href}
                                aria-current={active ? 'page' : undefined}
                                className={`flex min-h-[3.25rem] flex-col items-center justify-center gap-0.5 rounded-xl px-1 text-[11.5px] font-medium leading-tight transition-soft focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent ${
                                    active ? 'bg-sage text-ink' : 'text-ink-muted hover:bg-raised hover:text-ink'
                                }`}
                            >
                                <span aria-hidden="true" className="[&_svg]:size-[18px]">{icon}</span>
                                <span className={group.items.length > 5 ? 'max-w-full text-center' : 'max-w-full truncate'}>{label}</span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
