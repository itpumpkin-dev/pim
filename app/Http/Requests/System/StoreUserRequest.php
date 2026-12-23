<?php

namespace App\Http\Requests\System;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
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
        return [
            'username' => ['required', 'string', 'max:100', 'alpha_dash', 'unique:'.User::class],
            'employee_id' => ['required', 'string', 'max:50', 'unique:'.User::class],
            // Lark directory open_id, from "ดึงข้อมูล"
            'lark_employee_id' => ['nullable', 'string', 'max:64', 'regex:/^ou_[A-Za-z0-9]+$/'],
            'lark_enterprise_email' => ['nullable', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'department_name' => ['nullable', 'string', 'max:255'],
            'job_position_name' => ['nullable', 'string', 'max:255'],
            'use_lark_photo' => ['nullable', 'boolean'],
            'avatar' => ['nullable', 'image', 'max:2048'],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
        ];
    }
}
