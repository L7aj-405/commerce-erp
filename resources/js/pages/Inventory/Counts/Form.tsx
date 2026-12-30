import SearchForm from '@/components/inventory/counts/SearchForm';
import { CountErrors } from '@/components/inventory/counts/shared';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Checkbox, DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

type Named = { id: number; name: string };
type Props = {
    count: {
        id: number;
        number: string;
        warehouse_id: number;
        mode: string;
        blind: boolean;
        count_date: string;
        title: string | null;
        notes: string | null;
        scope: { category_ids?: number[]; brand_ids?: number[]; product_ids?: number[]; include_zero_stock?: boolean };
        row_version: number;
        products: Named[];
    } | null;
    warehouses: Named[];
    categories: Named[];
    brands: Named[];
    product_results: Named[];
    modes: string[];
    today: string;
};

function ChoiceList({ legend, options, selected, onChange }: { legend: string; options: Named[]; selected: number[]; onChange: (ids: number[]) => void }) {
    const { t } = useI18n();

    return (
        <fieldset className="min-w-0">
            <legend className="mb-1.5 text-sm font-medium text-ink">{legend}</legend>
            <div className="max-h-52 overflow-y-auto rounded-field border border-line-strong p-2">
                {options.length === 0 && <p className="text-sm text-ink-muted">{t('counts.form.noChoice')}</p>}
                {options.map((option) => (
                    <Checkbox
                        key={option.id}
                        className="flex w-full"
                        label={option.name}
                        checked={selected.includes(option.id)}
                        onChange={(event) => onChange(event.target.checked ? [...selected, option.id] : selected.filter((id) => id !== option.id))}
                    />
                ))}
            </div>
        </fieldset>
    );
}

export default function InventoryCountForm({ count, warehouses, categories, brands, product_results, modes, today }: Props) {
    const { t } = useI18n();
    const form = useForm({
        warehouse_id: count ? String(count.warehouse_id) : warehouses.length === 1 ? String(warehouses[0]?.id) : '',
        mode: count?.mode ?? 'cut_off',
        blind: count?.blind ?? true,
        count_date: count?.count_date ?? today,
        title: count?.title ?? '',
        notes: count?.notes ?? '',
        scope: {
            category_ids: count?.scope.category_ids ?? [],
            brand_ids: count?.scope.brand_ids ?? [],
            product_ids: count?.scope.product_ids ?? [],
            include_zero_stock: count?.scope.include_zero_stock ?? false,
        },
        row_version: count?.row_version ?? 0,
    });
    const errors = form.errors as Record<string, string>;
    const [picked, setPicked] = useState<Named[]>(count?.products ?? []);
    const [productSearch, setProductSearch] = useState('');
    const setScope = (patch: Partial<typeof form.data.scope>) => form.setData('scope', { ...form.data.scope, ...patch });
    const addProduct = (product: Named) => {
        if (picked.some((item) => item.id === product.id)) return;
        setPicked([...picked, product]);
        setScope({ product_ids: [...form.data.scope.product_ids, product.id] });
    };
    const removeProduct = (id: number) => {
        setPicked(picked.filter((item) => item.id !== id));
        setScope({ product_ids: form.data.scope.product_ids.filter((value) => value !== id) });
    };
    const searchProducts = (value: string) => {
        setProductSearch(value);
        router.reload({ only: ['product_results'], data: { product_search: value } });
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (count) form.put(`/inventory/counts/${count.id}`);
        else form.post('/inventory/counts');
    };
    const title = count ? `${t('common.edit')} ${count.number}` : t('counts.new');

    return (
        <InventoryLayout width="reading">
            <Head title={title} />
            <PageHeader title={title} description={t('counts.form.description')} />
            <CountErrors />
            <div className="space-y-4">
                <form id="count-form" onSubmit={submit} className="surface-card space-y-4 p-5">
                    <SelectField label={t('counts.field.warehouse')} required value={form.data.warehouse_id} error={errors.warehouse_id} onChange={(event) => form.setData('warehouse_id', event.target.value)}>
                        <option value="">{t('counts.form.chooseWarehouse')}</option>
                        {warehouses.map((warehouse) => (
                            <option key={warehouse.id} value={warehouse.id}>
                                {warehouse.name}
                            </option>
                        ))}
                    </SelectField>
                    <SelectField label={t('counts.field.mode')} value={form.data.mode} error={errors.mode} hint={t(`counts.modeHelp.${form.data.mode}` as TranslationKey)} onChange={(event) => form.setData('mode', event.target.value)}>
                        {modes.map((mode) => (
                            <option key={mode} value={mode}>
                                {t(`counts.mode.${mode}` as TranslationKey)}
                            </option>
                        ))}
                    </SelectField>
                    <div>
                        <Checkbox label={t('counts.form.blind')} checked={form.data.blind} onChange={(event) => form.setData('blind', event.target.checked)} />
                        <p className="text-[13px] text-ink-muted">{t('counts.form.blindHelp')}</p>
                    </div>
                    <DateField label={t('counts.form.plannedDate')} value={form.data.count_date} error={errors.count_date} hint={t('counts.form.plannedDateHelp')} onChange={(value) => form.setData('count_date', value ?? '')} />
                    <TextField label={t('counts.form.title')} maxLength={160} value={form.data.title} error={errors.title} onChange={(event) => form.setData('title', event.target.value)} />
                    <TextAreaField label={t('counts.form.notes')} maxLength={5000} value={form.data.notes} error={errors.notes} onChange={(event) => form.setData('notes', event.target.value)} />
                </form>

                <section className="surface-card space-y-4 p-5" aria-label={t('counts.form.scope')}>
                    <h2 className="text-base font-semibold text-ink">{t('counts.form.scope')}</h2>
                    <p className="text-[13px] text-ink-muted">{t('counts.form.scopeHelp')}</p>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <ChoiceList legend={t('counts.form.categories')} options={categories} selected={form.data.scope.category_ids} onChange={(ids) => setScope({ category_ids: ids })} />
                        <ChoiceList legend={t('counts.form.brands')} options={brands} selected={form.data.scope.brand_ids} onChange={(ids) => setScope({ brand_ids: ids })} />
                    </div>
                    <SearchForm label={t('counts.form.products')} initial={productSearch} onSearch={searchProducts} />
                    <ul className="divide-y divide-line">
                        {productSearch.length >= 2 &&
                            product_results.map((product) => (
                                <li key={product.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <span className="truncate">{product.name}</span>
                                    <Button type="button" size="sm" variant="secondary" onClick={() => addProduct(product)}>
                                        {t('counts.form.add')}
                                    </Button>
                                </li>
                            ))}
                    </ul>
                    {picked.length > 0 && (
                        <ul className="flex flex-wrap gap-2">
                            {picked.map((product) => (
                                <li key={product.id}>
                                    <Button type="button" size="sm" variant="outline" onClick={() => removeProduct(product.id)} aria-label={`${t('counts.form.remove')} ${product.name}`}>
                                        {product.name} ×
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                    <Checkbox label={t('counts.form.includeZero')} checked={form.data.scope.include_zero_stock} onChange={(event) => setScope({ include_zero_stock: event.target.checked })} />
                </section>

                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <ButtonLink href={count ? `/inventory/counts/${count.id}` : '/inventory/counts'} variant="secondary">
                        {t('common.cancel')}
                    </ButtonLink>
                    <Button type="submit" form="count-form" loading={form.processing}>
                        {t('common.save')}
                    </Button>
                </div>
            </div>
        </InventoryLayout>
    );
}
