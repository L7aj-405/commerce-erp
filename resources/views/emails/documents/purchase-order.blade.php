<!doctype html><html lang="fr"><body style="font-family:Arial,sans-serif;color:#172033">
<p>{{ __('documents.email.greeting', locale: config('documents.locale')) }}</p>
@if (! empty($customMessage))
<p>{!! nl2br(e($customMessage)) !!}</p>
@else
<p>Veuillez trouver ci-joint notre bon de commande {{ $document['document']['number'] }}@if (! empty($document['document']['revision'])) ({{ $document['document']['revision'] }})@endif.</p>
@endif
@if (! empty($document['document']['expected_delivery_date']))
<p>Livraison prévue : {{ $document['document']['expected_delivery_date'] }}</p>
@endif
<p>{{ __('documents.email.closing', locale: config('documents.locale')) }}<br>{{ $document['seller']['legal_name'] }}</p>
</body></html>
