import { useI18n } from '@/i18n';
import type { NavItem } from '@/layouts/navigation';
import { Link } from '@inertiajs/react';

/** Registry shortcuts to related pages of another module (never a copy of the header submenu). */
export default function PageShortcuts({ items }: { items: NavItem[] }) {
    const { t } = useI18n();
    if (items.length === 0) return null;

    return (
        <nav aria-label={t('nav.ia.related')} className="mb-3 flex justify-end" data-page-shortcuts>
            <ul className="flex flex-wrap gap-2">
                {items.map((item) => (
                    <li key={item.href}>
                        <Link
                            href={item.href}
                            className="inline-flex min-h-11 items-center gap-2 rounded-full border border-line bg-surface px-3.5 text-[13px] font-medium text-ink transition-soft hover:bg-raised md:min-h-9"
                        >
                            <span aria-hidden="true" className="text-accent">
                                {item.icon}
                            </span>
                            {item.label}
                            <span aria-hidden="true" className="directional-icon text-ink-faint rtl:rotate-180">
                                →
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
