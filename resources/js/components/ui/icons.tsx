import type { SVGProps } from 'react';

/*
 * Small stroke icons (24-grid, currentColor) for UI chrome that has no icon library dependency.
 * Decorative by default: pair them with a visible text label or an accessible name on the control.
 */
function base(props: SVGProps<SVGSVGElement>, size: number) {
    return {
        width: size,
        height: size,
        viewBox: '0 0 24 24',
        fill: 'none',
        stroke: 'currentColor',
        strokeWidth: 2,
        strokeLinecap: 'round' as const,
        strokeLinejoin: 'round' as const,
        'aria-hidden': true,
        focusable: false,
        ...props,
    };
}

/** Test tube / flask: the Test Mode symbol. */
export function FlaskConicalIcon({ size = 14, ...props }: SVGProps<SVGSVGElement> & { size?: number }) {
    return (
        <svg {...base(props, size)}>
            <path d="M10 2v7.527a2 2 0 0 1-.211.896L4.72 20.55a1 1 0 0 0 .9 1.45h12.76a1 1 0 0 0 .9-1.45l-5.069-10.127A2 2 0 0 1 14 9.527V2" />
            <path d="M8.5 2h7" />
            <path d="M7 16h10" />
        </svg>
    );
}

/** Circle with an exclamation mark: explains why an action is unavailable. */
export function CircleAlertIcon({ size = 16, ...props }: SVGProps<SVGSVGElement> & { size?: number }) {
    return (
        <svg {...base(props, size)}>
            <circle cx="12" cy="12" r="10" />
            <line x1="12" x2="12" y1="8" y2="12" />
            <line x1="12" x2="12.01" y1="16" y2="16" />
        </svg>
    );
}

type IconProps = SVGProps<SVGSVGElement> & { size?: number };
const make = (paths: string[]) =>
    function GlyphIcon({ size = 16, ...props }: IconProps) {
        return (
            <svg {...base(props, size)}>
                {paths.map((d) => (
                    <path key={d} d={d} />
                ))}
            </svg>
        );
    };

/* Financial / order glyphs (24-grid strokes). Decorative: always paired with a visible label. */
export const WalletIcon = make(['M3 7a2 2 0 0 1 2-2h13v4', 'M3 7v11a2 2 0 0 0 2 2h14a1 1 0 0 0 1-1v-9a1 1 0 0 0-1-1H5a2 2 0 0 1-2-2', 'M16 14h.01']);
export const TrendUpIcon = make(['M3 17l6-6 4 4 8-8', 'M15 7h6v6']);
export const ClockAlertIcon = make(['M12 7v5l3 2', 'M21 12a9 9 0 1 1-3-6.7', 'M21 3v4h-4']);
export const ReceiptIcon = make(['M6 3h12v18l-3-2-3 2-3-2-3 2z', 'M9 8h6', 'M9 12h6']);
export const UndoIcon = make(['M9 14L4 9l5-5', 'M4 9h10a6 6 0 0 1 0 12h-3']);
export const ShieldCheckIcon = make(['M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z', 'M9 12l2 2 4-4']);
export const PackageIcon = make(['M21 8l-9-5-9 5v8l9 5 9-5z', 'M3 8l9 5 9-5', 'M12 13v8']);
export const TruckIcon = make(['M3 6h11v10H3z', 'M14 9h4l3 3v4h-7', 'M7 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3', 'M17 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3']);
export const FileTextIcon = make(['M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8z', 'M14 3v5h5', 'M9 13h6', 'M9 17h6']);
export const HistoryIcon = make(['M3 12a9 9 0 1 0 3-6.7', 'M3 4v4h4', 'M12 8v4l3 2']);
export const UserIcon = make(['M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8', 'M4 21a8 8 0 0 1 16 0']);
export const LandmarkIcon = make(['M3 10l9-6 9 6', 'M5 10v8', 'M10 10v8', 'M14 10v8', 'M19 10v8', 'M3 21h18']);
export const ListIcon = make(['M8 6h13', 'M8 12h13', 'M8 18h13', 'M3 6h.01', 'M3 12h.01', 'M3 18h.01']);
export const BanknoteIcon = make(['M3 7h18v10H3z', 'M12 14a2 2 0 1 0 0-4 2 2 0 0 0 0 4', 'M6 10v.01', 'M18 14v.01']);
export const ArrowsIcon = make(['M7 4L3 8l4 4', 'M3 8h14', 'M17 20l4-4-4-4', 'M21 16H7']);
export const TriangleAlertIcon = make(['M10.3 3.9L2.4 18a2 2 0 0 0 1.7 3h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0', 'M12 9v4', 'M12 17h.01']);
export const ChevronDownIcon = make(['M6 9l6 6 6-6']);
export const DownloadIcon = make(['M12 4v11', 'M7 11l5 5 5-5', 'M5 20h14']);
export const ArrowRightIcon = make(['M5 12h14', 'M13 6l6 6-6 6']);
export const ArrowUpRightIcon = make(['M7 17L17 7', 'M8 7h9v9']);
export const ArrowDownRightIcon = make(['M7 7l10 10', 'M17 8v9H8']);
export const FolderIcon = make(['M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M3 10h18']);
