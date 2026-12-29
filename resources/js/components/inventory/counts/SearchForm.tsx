import { Button } from '@/components/ui/Button';
import { TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { useState, type FormEvent, type ReactNode } from 'react';

/** Submit-to-search (a barcode scanner ends with Enter). */
export default function SearchForm({ label, initial, onSearch, children }: { label: string; initial: string; onSearch: (value: string) => void; children?: ReactNode }) {
    const { t } = useI18n();
    const [value, setValue] = useState(initial);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        onSearch(value.trim());
    };

    return (
        <form onSubmit={submit} role="search" className="flex flex-wrap items-end gap-2">
            <TextField label={label} type="search" value={value} onChange={(event) => setValue(event.target.value)} className="min-w-0 flex-1 sm:max-w-sm" />
            <Button type="submit" variant="secondary">
                {t('common.search')}
            </Button>
            {children}
        </form>
    );
}
