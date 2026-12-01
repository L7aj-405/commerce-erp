<?php

namespace App\Http\Requests\Sales;

use App\Actions\Sales\AssignSalesOrderCustomerAction;
use App\Enums\CustomerType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignSalesOrderCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view', $this->route('order')) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'operation_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'source' => ['required', Rule::in([AssignSalesOrderCustomerAction::SOURCE_ORDER, AssignSalesOrderCustomerAction::SOURCE_INVOICE])],
            'invoice_id' => ['nullable', 'integer', 'required_if:source,'.AssignSalesOrderCustomerAction::SOURCE_INVOICE],
            'customer_id' => ['nullable', 'integer', 'required_without:customer', 'prohibits:customer'],
            'customer' => ['nullable', 'array'],
            'customer.type' => ['required_with:customer', Rule::enum(CustomerType::class)],
            'customer.display_name' => ['nullable', 'string', 'max:255', 'required_if:customer.type,individual'],
            'customer.company_name' => ['nullable', 'string', 'max:255', 'required_if:customer.type,company'],
            'customer.contact_name' => ['nullable', 'string', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:64'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer.tax_identifier' => ['nullable', 'string', 'max:128'],
            'customer.billing_address' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => 'Indiquez le motif de la correction.',
            'reason.min' => 'Le motif de la correction doit comporter au moins 3 caractères.',
            'customer_id.required_without' => 'Sélectionnez un client existant ou saisissez un nouveau client.',
            'customer.display_name.required_if' => 'Le nom du client est obligatoire.',
            'customer.company_name.required_if' => 'La raison sociale est obligatoire.',
            'customer.email.email' => 'L’adresse e-mail du client n’est pas valide.',
        ];
    }
}
