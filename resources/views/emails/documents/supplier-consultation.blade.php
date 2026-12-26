<!doctype html><html lang="fr"><body style="font-family:Arial,sans-serif;color:#172033">
<p>{{ __('documents.email.greeting', locale: config('documents.locale')) }}</p>
@if (! empty($customMessage))
<p>{!! nl2br(e($customMessage)) !!}</p>
@else
<p>Veuillez trouver ci-joint notre demande de prix {{ $document['document']['number'] }}. Merci de nous communiquer vos prix et délais.</p>
@endif
@if (! empty($document['document']['reply_by']))
<p>Réponse souhaitée avant le : {{ $document['document']['reply_by'] }}</p>
@endif
<p>{{ __('documents.email.closing', locale: config('documents.locale')) }}<br>{{ $document['seller']['legal_name'] }}</p>
</body></html>
