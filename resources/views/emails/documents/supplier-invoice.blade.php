<!doctype html><html lang="fr"><body style="font-family:Arial,sans-serif;color:#172033">
<p>{{ __('documents.email.greeting', locale: config('documents.locale')) }}</p>
@if (! empty($customMessage))
<p>{!! nl2br(e($customMessage)) !!}</p>
@else
<p>Veuillez trouver ci-joint notre fiche d’enregistrement {{ $document['document']['number'] }} de votre facture {{ $document['document']['supplier_number'] }}.</p>
@endif
@if (! empty($document['watermark']))
<p><strong>Ce document est marqué {{ $document['watermark'] }}.</strong></p>
@endif
<p>{{ __('documents.email.closing', locale: config('documents.locale')) }}<br>{{ $document['seller']['legal_name'] }}</p>
</body></html>
