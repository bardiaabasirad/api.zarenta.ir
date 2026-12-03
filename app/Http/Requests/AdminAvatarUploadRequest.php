<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdminAvatarUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => 'تصویر الزامی است',
            'image.mimes' => 'فرمت تصویر باید jpg، png یا webp باشد',
            'image.max' => 'حداکثر حجم تصویر ۲ مگابایت است',
        ];
    }
}
