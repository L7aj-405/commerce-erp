import { useI18n } from '@/i18n';
import type { LocalNavModel } from '@/layouts/navigation';
import { Link } from '@inertiajs/react';

/**
 * Level 3 navigation under the header, derived from the registry: the pages of the active section and the shortcuts of
 * the active page. It wraps instead of scrolling, so it never widens the page or traps a scroll gesture.
 */
export default function LocalNav({ model, activeHref }: { model: LocalNavModel | null; activeHref?: string }) {
    const { t } = useI18n();
    if (!model) return null;

    return (
        <div className="mb-4 flex flex-wrap items-center justify-between gap-x-4 gap-y-2" data-local-nav>
            {model.tabs.length > 0 && (
                <nav aria-label={model.label} className="min-w-0">
                    <ul className="flex flex-wrap gap-1">
                        {model.tabs.map((item) => {
                            const active = item.href === activeHref;
                            return (
                                <li key={item.href}>
                                    <Link
                                        href={item.href}
                                        aria-current={active ? 'page' : undefined}
                                        className={`inline-flex min-h-9 items-center rounded-field px-3 py-1.5 text-sm font-medium transition-soft ${
                                            active ? 'bg-accent-soft font-semibold text-accent' : 'text-ink-muted hover:bg-sage hover:text-ink'
                                        }`}
                                    >
                                        {item.label}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>
            )}
            {model.related.length > 0 && (
                <nav aria-label={t('nav.ia.related')} className="ms-auto">
                    <ul className="flex flex-wrap gap-2">
                        {model.related.map((item) => (
                            <li key={item.href}>
                                <Link
                                    href={item.href}
                                    className="inline-flex min-h-9 items-center gap-2 rounded-field border border-line bg-surface px-3 py-1.5 text-[13px] font-medium text-ink transition-soft hover:bg-raised"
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
            )}
        </div>
    );
}
