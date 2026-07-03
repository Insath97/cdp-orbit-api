<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Auth::guard('api')->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $user = Auth::guard('api')->user();
        $userId = $user->id;

        if ($user->user_type === 'admin') {
            return [
                'name' => 'sometimes|string|max:255',
                'username' => 'sometimes|string|max:255|unique:users,username,' . $userId,
                'email' => 'sometimes|email|max:255|unique:users,email,' . $userId,
                'password' => 'sometimes|string|min:8|confirmed',
                'password_confirmation' => 'required_with:password|string',
            ];
        }

        $employeeId = $user->employee_id ?? 'NULL';

        return [
            // Password change
            'password' => 'sometimes|string|min:8|confirmed',
            'password_confirmation' => 'required_with:password|string',

            // Staff specific validation (employees table fields)
            'f_name' => 'sometimes|string|max:255',
            'l_name' => 'sometimes|string|max:255',
            'full_name' => 'sometimes|string|max:255',
            'name_with_initials' => 'nullable|string|max:255',
            'id_type' => 'nullable|in:nic,passport,driving_license,other',
            'id_number' => 'sometimes|string|nullable|unique:employees,id_number,' . $employeeId,
            'date_of_birth' => 'sometimes|date|nullable',
            'email' => 'sometimes|email|max:255|unique:users,email,' . $userId . '|unique:employees,email,' . $employeeId,
            'address_line_1' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:255',
            'phone_primary' => 'nullable|string|max:255',
            'phone_secondary' => 'nullable|string|max:255',
            'have_whatsapp' => 'sometimes|boolean',
            'whatsapp_number' => 'nullable|string|max:255',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        $errorMessages = $validator->errors();

        $fieldErrors = collect($errorMessages->getMessages())->map(function ($messages, $field) {
            return [
                'field' => $field,
                'messages' => $messages,
            ];
        })->values();

        $message = $fieldErrors->count() > 1
            ? 'There are multiple validation errors. Please review the form and correct the issues.'
            : 'There is an issue with the input for ' . $fieldErrors->first()['field'] . '.';

        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => $fieldErrors,
        ], 422));
    }
}
