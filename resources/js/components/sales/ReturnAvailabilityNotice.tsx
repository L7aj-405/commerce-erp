import { Alert } from '@/components/ui/Alert';
import { useI18n } from '@/i18n';
import { returnStateKey, type ReturnState } from '@/utils/returns';

/** Why no new return can be started; renders nothing while quantity is still returnable. */
export default function ReturnAvailabilityNotice({ state }: { state: ReturnState }) {
    const { t } = useI18n();
    if (state === 'available') return null;

    return (
        <Alert tone="info" title={t(returnStateKey(state))}>
            {t('returns.state.notRepeatable')}
        </Alert>
    );
}
