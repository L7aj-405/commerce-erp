// Minimal Inertia context for server renders: no page props, plain links.
import type { ReactNode } from 'react';

export const usePage = () => ({ props: {} as Record<string, unknown> });
export const Link = ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>;
