<?php

namespace App\Http\Controllers\Finance\Concerns;

use App\Exceptions\Mail\OrganizationMailDeliveryException;
use App\Exceptions\Mail\OrganizationMailNotConfiguredException;
use App\Models\SupplierCommunication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Request rules and error handling for e-mailing a supplier fiche, as for the purchasing documents. */
trait SendsSupplierDocumentEmail
{
    /** @return array<string, list<string>> */
    private function emailRules(): array
    {
        return [
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'to' => ['nullable', 'array'],
            'cc' => ['nullable', 'array'],
            'bcc' => ['nullable', 'array'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @param callable(): SupplierCommunication $send */
    private function sendDocumentEmail(callable $send): RedirectResponse
    {
        try {
            $send();
        } catch (OrganizationMailNotConfiguredException $exception) {
            return back()->withErrors(['email' => $exception->getMessage()])->with('mailNotConfigured', true);
        } catch (OrganizationMailDeliveryException $exception) {
            return back()->withErrors(['email' => $exception->getMessage()]);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['email' => 'Le document n\'a pas pu être envoyé. Réessayez.']);
        }

        return back()->with('success', 'Document envoyé par e-mail.');
    }
}
