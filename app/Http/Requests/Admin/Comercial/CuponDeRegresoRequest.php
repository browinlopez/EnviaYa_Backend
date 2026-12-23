<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Comercial;

use App\Queries\ClientesInactivos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CuponDeRegresoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'coupon_id' => 'required|integer',
            'dias' => ['required', 'integer', Rule::in(ClientesInactivos::DIAS)],
            'user_ids' => 'required|array|min:1|max:100',
            'user_ids.*' => 'integer|distinct',
        ];
    }
}
