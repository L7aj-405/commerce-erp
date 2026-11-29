import ApplicationShell from "@/layouts/ApplicationShell";
import { buildAccountItems } from "@/layouts/navigation";
import type { SharedPageProps } from "@/types/app";
import { useI18n } from "@/i18n";
import { Link, usePage } from "@inertiajs/react";
import type { PropsWithChildren } from "react";

/**
 * Personal "Account Settings" area — the authenticated user's OWN profile
 * and security, distinct from organization administration ("Utilisateurs &
 * accès" stays under `/organizations/{organization}/users-access`). A
 * sub-nav (the registry's account items) ties these pages together so they
 * read as one section instead of unrelated pages.
 */
export default function AccountLayout({ children }: PropsWithChildren) {
    const { t } = useI18n();
    const page = usePage<SharedPageProps & { sandbox?: { restricted?: boolean } }>();
    const currentPath = page.url.split("?")[0];
    const tabs = buildAccountItems(t, page.props.tenant, Boolean(page.props.sandbox?.restricted)).filter((item) => !item.menuOnly);

    return (
        <ApplicationShell width="reading">
            <div className="mx-auto max-w-2xl">
                <nav
                    aria-label={t("account.navigation")}
                    className="mb-6 flex gap-1 overflow-x-auto border-b border-line"
                >
                    {tabs.map((tab) => {
                        const active = currentPath === tab.href;
                        return (
                            <Link
                                key={tab.href}
                                href={tab.href}
                                aria-current={active ? "page" : undefined}
                                className={`flex min-h-11 shrink-0 items-center border-b-2 px-3.5 text-sm font-medium transition-soft ${
                                    active
                                        ? "border-primary text-ink"
                                        : "border-transparent text-ink-muted hover:text-ink"
                                }`}
                            >
                                {tab.label}
                            </Link>
                        );
                    })}
                </nav>
                {children}
            </div>
        </ApplicationShell>
    );
}
