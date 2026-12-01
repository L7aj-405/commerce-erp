import { useCallback, useEffect, useRef, useState } from 'react';
import { canResumeCheckout, needsCustomerIdentification, retainedAcknowledgement, type GuardedSale } from './checkoutGuard';

/**
 * State of the customer identification guard, shared by the desktop and mobile layouts (and
 * therefore by "Passer au paiement" and the final "Vérifier la commande").
 */
export function useCustomerCheckoutGuard(sale: GuardedSale | null) {
    const [acknowledged, setAcknowledged] = useState<number | null>(null);
    /** Draft whose identification dialog is open. */
    const [promptFor, setPromptFor] = useState<number | null>(null);
    /** Draft waiting for a customer to be selected or created before checkout resumes. */
    const resumeFor = useRef<number | null>(null);

    useEffect(() => {
        setAcknowledged((current) => retainedAcknowledgement(current, sale));
    }, [sale]);

    /** True when checkout may go on; otherwise opens the identification dialog. */
    const allow = useCallback(
        (current: GuardedSale): boolean => {
            if (!needsCustomerIdentification(current, acknowledged)) return true;
            setPromptFor(current.id);
            return false;
        },
        [acknowledged],
    );

    /** "Sélectionner" / "Créer": remember which draft to resume, close the dialog. */
    const identify = useCallback(() => {
        resumeFor.current = promptFor;
        setPromptFor(null);
    }, [promptFor]);

    /** "Continuer avec Client comptoir". */
    const continueAsWalkIn = useCallback(() => {
        setAcknowledged(promptFor);
        setPromptFor(null);
    }, [promptFor]);

    /** Dialog (identification or customer search) closed without a customer: stay where we are. */
    const cancel = useCallback(() => {
        resumeFor.current = null;
        setPromptFor(null);
    }, []);

    /** A new, held, resumed or completed sale starts a new checkout attempt. */
    const reset = useCallback(() => {
        resumeFor.current = null;
        setPromptFor(null);
        setAcknowledged(null);
    }, []);

    /** Call after a successful attachment; true when the pending checkout must now resume. */
    const consumeResume = useCallback((current: GuardedSale | null, customerId: number): boolean => {
        const resume = canResumeCheckout(resumeFor.current, current, customerId);
        if (resume) resumeFor.current = null;
        return resume;
    }, []);

    const promptOpen = promptFor !== null && sale?.id === promptFor && sale.customer === null;

    return { promptOpen, allow, identify, continueAsWalkIn, cancel, reset, consumeResume };
}
