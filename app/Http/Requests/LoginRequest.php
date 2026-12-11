<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'username' => 'required|string|max:255',
            'password' => 'required|string|max:1024',
        ];
    }

    /**
     * @return string[]
     */
    public function messages()
    {
        return [
            'username.required' => 'Silakan masukkan username Anda.',
            'username.max' => 'Username tidak boleh lebih dari 255 karakter.',
            'password.required' => 'Silakan masukkan password Anda.',
            'password.max' => 'Password terlalu panjang.',
        ];
    }
}
