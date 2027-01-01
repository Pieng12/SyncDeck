<?php

namespace App\Http\Requests\Sync;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expected = (string) config('sync.operator_key', '');

        if ($expected === '') {
            return true;
        }

        $provided = (string) $this->header('X-Sync-Operator-Key', '');

        return hash_equals($expected, $provided);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $entities = array_values(array_unique(array_merge(
            ['all'],
            array_keys((array) config('sync.entities', [])),
        )));

        return [
            'entity' => ['nullable', 'string', Rule::in($entities)],
            'force' => ['nullable', 'boolean'],
            'triggered_by' => ['nullable', 'string', 'max:100'],
        ];
    }
}
