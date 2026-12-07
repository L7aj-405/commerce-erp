/**
 * UX-R13: the only way the interface asks whether a Finance element is displayed. Presentation only — permissions are
 * checked first and separately, and every page keeps its server authorization.
 */
export type FinanceExperience = {
    profile: string | null;
    enabled: string[];
    /** Hidden features that records still need: their way in stays offered. */
    live: string[];
    /** The three-workspace layout of the daily-management level. */
    simplified: boolean;
} | null | undefined;

/** Chosen by the organization's level (without the « records need it » exception). */
export const isChosen = (experience: FinanceExperience, feature: string): boolean => !experience || experience.enabled.includes(feature);

/** Displayed: chosen, or needed by records in progress. */
export const isShown = (experience: FinanceExperience, feature?: string): boolean =>
    !feature || isChosen(experience, feature) || Boolean(experience?.live.includes(feature));
