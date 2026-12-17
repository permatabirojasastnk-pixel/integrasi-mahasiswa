<?php

namespace App\Http\Requests;

use App\Models\IdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class StoreMahasiswaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $key = $this->header('Idempotency-Key');
        $isReplayKey = $key && IdempotencyKey::where('key', $key)->exists();

        $nimRules = ['required', 'string', 'max:20'];
        if (! $isReplayKey) {
            $nimRules[] = 'unique:mahasiswas,nim';
        }

        return [
            'nim' => $nimRules,
            'nama' => ['required', 'string', 'max:100'],
            'angkatan' => ['required', 'integer', 'min:2000', 'max:'.date('Y')],
            'jurusan' => ['required', 'string', 'max:100'],
        ];
    }
}
