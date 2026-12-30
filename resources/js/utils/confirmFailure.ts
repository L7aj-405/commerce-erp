/**
 * PUR-02 P-19: server messages of a refused sales order confirmation, deduplicated, with the
 * `order` / `lines` / `procurement` keys first so the first entry is the one to toast.
 */
export function confirmFailureMessages(errors: Record<string, string>): string[] {
    const preferred = [errors.order, errors.lines, errors.procurement];
    return [...new Set([...preferred, ...Object.values(errors)].filter(Boolean))];
}
