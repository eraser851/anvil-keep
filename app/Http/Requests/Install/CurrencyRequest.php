<?php

namespace App\Http\Requests\Install;

use App\Install\CurrencyStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The currency step: one of the currencies setup offers.
 */
final class CurrencyRequest extends FormRequest
{
    protected $redirectRoute = 'install.currency';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', Rule::in(array_keys(CurrencyStep::CHOICES))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'currency.required' => 'Choose the currency your accounts are in.',
            'currency.in' => 'Choose one of the currencies in the list.',
        ];
    }
}
