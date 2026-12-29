import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import { Checkbox, DateField, FieldError, TextAreaField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { formatEditableNumber, formatQuantity } from '@/utils/format';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

export type OpeningLineInput = {
    product_variant_id: number;
    product: string | null;
    variant: string | null;
    sku: string | null;
    unvalued_quantity: string;
    quantity: string;
    unit_cost: string;
    zero_declared: boolean;
    note: string | null;
};

type Props = {
    /** Null when creating; the draft being edited otherwise. */
    valuation: { id: number; row_version: number; cut_off_date: string; reason: string } | null;
    lines: OpeningLineInput[];
    baseCurrency: string;
    today: string;
    onCancel?: () => void;
    onSaved?: () => void;
};

export default function OpeningEditor({ valuation, lines, baseCurrency, today, onCancel, onSaved }: Props) {
    const { t } = useI18n();
    const form = useForm({
        cut_off_date: valuation?.cut_off_date ?? today,
        reason: valuation?.reason ?? '',
        lines: lines.map((line) => ({
            product_variant_id: line.product_variant_id,
            quantity: formatEditableNumber(line.quantity),
            unit_cost: formatEditableNumber(line.unit_cost),
            zero_declared: line.zero_declared,
            note: line.note ?? '',
        })),
        row_version: valuation?.row_version ?? null,
    });
    const errors = form.errors as Record<string, string>;
    const labels = new Map(lines.map((line) => [line.product_variant_id, line]));

    const setLine = (index: number, patch: Partial<(typeof form.data.lines)[number]>) =>
        form.setData(
            'lines',
            form.data.lines.map((line, i) => (i === index ? { ...line, ...patch } : line)),
        );
    const removeLine = (index: number) => {
        form.setData(
            'lines',
            form.data.lines.filter((_, i) => i !== index),
        );
        // Error keys are positional: they no longer match once a line is gone.
        form.clearErrors();
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onSaved?.() };
        if (valuation) form.put(`/inventory/valuation/openings/${valuation.id}`, options);
        else form.post('/inventory/valuation/openings', options);
    };

    if (!valuation && lines.length === 0) {
        return (
            <EmptyState
                title={t('valuation.form.noLines')}
                description={t('valuation.form.noLinesHelp')}
                actions={<ButtonLink href="/inventory/valuation/unvalued">{t('valuation.openWorklist')}</ButtonLink>}
            />
        );
    }

    return (
        <form onSubmit={submit} className="space-y-4" noValidate>
            <Alert tone="info">{t('valuation.form.unknownCost')}</Alert>
            {(errors.valuation || errors.lines) && <Alert tone="danger">{[errors.valuation, errors.lines].filter(Boolean).join(' ')}</Alert>}

            <div className="surface-card grid gap-4 p-5 sm:grid-cols-[minmax(0,240px)_1fr]">
                <DateField label={t('valuation.opening.cutOff')} required max={today} value={form.data.cut_off_date} onChange={(value) => form.setData('cut_off_date', value)} error={errors.cut_off_date} />
                <TextAreaField
                    label={t('valuation.opening.reason')}
                    required
                    minLength={3}
                    maxLength={1000}
                    hint={t('valuation.form.reasonHint')}
                    value={form.data.reason}
                    onChange={(event) => form.setData('reason', event.target.value)}
                    error={errors.reason}
                />
            </div>

            <ul className="space-y-3">
                {form.data.lines.map((line, index) => {
                    const info = labels.get(line.product_variant_id);
                    const name = info?.product ?? `#${line.product_variant_id}`;
                    const error = (field: string) => errors[`lines.${index}.${field}`];

                    return (
                        <li key={line.product_variant_id} className="surface-card p-4">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <p className="font-semibold text-ink">{name}</p>
                                    <p className="text-xs text-ink-muted">
                                        {info?.variant ?? t('inventory.mainVariant')} · <bdi dir="ltr">{info?.sku || '—'}</bdi>
                                    </p>
                                </div>
                                <Button type="button" variant="ghost" size="sm" onClick={() => removeLine(index)} aria-label={`${t('common.remove')} ${name}`}>
                                    {t('common.remove')}
                                </Button>
                            </div>
                            <FieldError>{error('product_variant_id')}</FieldError>
                            <div className="mt-3 grid gap-3 md:grid-cols-[1fr_1fr_2fr]">
                                <label className="block text-sm font-medium text-ink">
                                    {t('valuation.opening.quantity')}
                                    <input className="control-input mt-1.5 h-11 px-3.5" type="text" inputMode="decimal" dir="ltr" value={line.quantity} aria-invalid={error('quantity') ? true : undefined} onChange={(event) => setLine(index, { quantity: event.target.value })} />
                                    <span className="mt-1.5 block text-[13px] font-normal text-ink-muted">
                                        {t('valuation.form.maxQuantity').replace('{quantity}', formatQuantity(info?.unvalued_quantity ?? '0'))}
                                    </span>
                                    <FieldError>{error('quantity')}</FieldError>
                                </label>
                                <label className="block text-sm font-medium text-ink">
                                    {t('valuation.unitCost')} ({baseCurrency})
                                    <input className="control-input mt-1.5 h-11 px-3.5" type="text" inputMode="decimal" dir="ltr" value={line.unit_cost} aria-invalid={error('unit_cost') ? true : undefined} onChange={(event) => setLine(index, { unit_cost: event.target.value })} />
                                    <FieldError>{error('unit_cost')}</FieldError>
                                </label>
                                <label className="block text-sm font-medium text-ink">
                                    {t('valuation.opening.note')}
                                    <input className="control-input mt-1.5 h-11 px-3.5" type="text" maxLength={1000} value={line.note} onChange={(event) => setLine(index, { note: event.target.value })} />
                                    <FieldError>{error('note')}</FieldError>
                                </label>
                            </div>
                            <Checkbox className="mt-2" label={t('valuation.opening.zeroDeclared')} checked={line.zero_declared} onChange={(event) => setLine(index, { zero_declared: event.target.checked })} />
                            <FieldError>{error('zero_declared')}</FieldError>
                        </li>
                    );
                })}
            </ul>

            <div className="flex flex-wrap justify-end gap-2">
                {onCancel ? (
                    <Button type="button" variant="secondary" onClick={onCancel}>
                        {t('common.cancel')}
                    </Button>
                ) : (
                    <ButtonLink href="/inventory/valuation/openings" variant="secondary">
                        {t('common.cancel')}
                    </ButtonLink>
                )}
                <Button type="submit" loading={form.processing}>
                    {t('valuation.form.saveDraft')}
                </Button>
            </div>
        </form>
    );
}
