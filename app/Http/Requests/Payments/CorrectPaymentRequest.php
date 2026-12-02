<?php

namespace App\Http\Requests\Payments;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/** Only the method, receiving account and reference can be corrected: amount, currency and date are not accepted. */
class CorrectPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('correct', $this->route('payment')) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'operation_id' => ['required', 'uuid'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'financial_account_id' => ['required', 'integer'],
            'reference' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'amount' => ['prohibited'],
            'currency_code' => ['prohibited'],
            'payment_date' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $method = 'Veuillez sélectionner une modalité de paiement.';

        return [
            'method.required' => $method,
            'method.'.Enum::class => $method,
            'financial_account_id.required' => 'Sélectionnez un compte de réception.',
            'reason.required' => 'Un motif de correction est obligatoire.',
            'reason.min' => 'Le motif de correction doit comporter au moins 3 caractères.',
            'amount.prohibited' => 'Le montant ne peut pas être corrigé.',
            'currency_code.prohibited' => 'La devise ne peut pas être corrigée.',
            'payment_date.prohibited' => 'La date d’encaissement ne peut pas être modifiée.',
        ];
    }
}
