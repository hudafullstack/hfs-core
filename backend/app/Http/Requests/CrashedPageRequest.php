<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A page of the interface that crashed. Any signed-in user's browser may tell: the page breaks for whoever
 * uses it, not only for administrators.
 */
class CrashedPageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'message' => ['nullable', 'string', 'max:2000'],
            'stack' => ['nullable', 'string', 'max:20000'],
            'page' => ['nullable', 'string', 'max:500'],
            'side' => ['nullable', 'in:browser,server'],
        ];
    }
}
