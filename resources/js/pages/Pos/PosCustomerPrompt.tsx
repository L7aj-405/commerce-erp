import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useI18n } from '@/i18n';

/** Asks the cashier to identify the customer, or to confirm an intentional walk-in sale. */
export default function PosCustomerPrompt({
    open,
    canCreate,
    onSelect,
    onCreate,
    onWalkIn,
    onCancel,
}: {
    open: boolean;
    canCreate: boolean;
    onSelect: () => void;
    onCreate: () => void;
    onWalkIn: () => void;
    onCancel: () => void;
}) {
    const { t } = useI18n();

    return (
        <Dialog open={open} onClose={onCancel} size="sm" title={t('pos.guardTitle')}>
            <p className="px-4 pt-4 text-sm leading-6 text-ink-muted sm:px-6">{t('pos.guardDescription')}</p>
            <div className="flex flex-col gap-2 p-4 sm:px-6">
                <Button size="lg" block data-autofocus onClick={onSelect}>
                    {t('pos.selectCustomer')}
                </Button>
                {canCreate && (
                    <Button size="lg" block variant="outline" onClick={onCreate}>
                        {t('pos.guardCreate')}
                    </Button>
                )}
                {/* The second tap of a double tap on the button that opened this dialog is ignored. */}
                <Button
                    size="lg"
                    block
                    variant="secondary"
                    onClick={(event) => {
                        if (event.detail < 2) onWalkIn();
                    }}
                >
                    {t('pos.guardWalkIn')}
                </Button>
            </div>
        </Dialog>
    );
}
