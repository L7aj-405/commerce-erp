import type { SharedPageProps } from '@/types/app';
import { isShown } from '@/utils/financeExperience';
import { usePage } from '@inertiajs/react';

/** `const shows = useFinanceFeature(); shows('fin.collection.aging')`. */
export function useFinanceFeature(): (feature: string) => boolean {
    const experience = usePage<SharedPageProps>().props.financeExperience;

    return (feature: string) => isShown(experience, feature);
}
