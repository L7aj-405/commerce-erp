import type { TranslationKey } from '@/i18n/translations';
import type { BadgeTone } from '@/utils/labels';

export const EXCHANGE_STATUSES = ['awaiting_return_receipt', 'awaiting_replacement', 'awaiting_settlement', 'completed', 'cancelled'] as const;

/** Translation key of an exchange's operational status (never show the raw value). */
export const exchangeStatusKey = (status: string): TranslationKey => `orders.show.exchangeStatus.${status}` as TranslationKey;

/** Financial settlement status of an exchange (settled | pending). */
export const exchangeSettlementKey = (status: string): TranslationKey => (status === 'settled' ? 'exchanges.settled' : 'exchanges.settlementPending') as TranslationKey;

export const exchangeStatusTone = (status: string): BadgeTone =>
    status === 'completed' ? 'positive' : status === 'cancelled' ? 'danger' : 'warning';
