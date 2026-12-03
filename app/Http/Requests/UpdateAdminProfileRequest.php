<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class UpdateAdminProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $adminId = Auth::guard('admin-api')->id();

        return [
            'full_name' => ['sometimes', 'string', 'max:255'],
            'phone' => [
                'sometimes',
                'regex:/^(\+989|989|09|9)\d{9}$/',
                'unique:admins,phone,' . $adminId,
            ],
            'password' => ['sometimes', 'string', 'min:8', 'max:255', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'فرمت تلفن وارد شده نادرست است',
            'phone.unique' => 'تلفن وارد شده تکراری است',
            'password.min' => 'حداقل طول کلمه عبور ۸ کاراکتر می‌باشد',
            'password.max' => 'حداکثر طول کلمه عبور ۲۵۵ کاراکتر می‌باشد',
            'password.confirmed' => 'تکرار کلمه عبور صحیح نیست',
            'full_name.string' => 'نام و نام خانوادگی باید رشته باشد',
            'full_name.max' => 'حداکثر طول نام و نام خانوادگی ۲۵۵ کاراکتر می‌باشد',
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => getPhone($this->input('phone'))]);
        }
    }
}
