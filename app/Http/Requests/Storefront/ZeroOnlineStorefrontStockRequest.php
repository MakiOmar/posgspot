<?php

namespace App\Http\Requests\Storefront;

use App\Services\Storefront\ZeroOnlineStorefrontStockService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ZeroOnlineStorefrontStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return (bool) ($user?->can('storefront.settings') && $user?->can('purchase.create'));
    }

    public function rules(): array
    {
        return [
            'confirm' => ['required', 'string', Rule::in([ZeroOnlineStorefrontStockService::CONFIRM_PHRASE])],
            'backup_confirmed' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm.in' => 'Type '.ZeroOnlineStorefrontStockService::CONFIRM_PHRASE.' to confirm.',
            'backup_confirmed.accepted' => 'Confirm that a current database backup exists before zeroing Online stock.',
        ];
    }
}
