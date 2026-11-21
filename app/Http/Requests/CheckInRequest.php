<?php

namespace App\Http\Requests;

use App\Services\AttendanceSandboxService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class CheckInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Strict validation for coordinates and check-in payload.
     * Any time-related fields are optional audit metadata only and NEVER trusted.
     */
    public function rules(): array
    {
        return [
            'employee_name' => ['required', 'string', 'min:2', 'max:80'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_label' => ['nullable', 'string', 'max:80'],
            'client_reported_time' => ['nullable', 'string', 'max:64'],
            'client_clock_offset_minutes' => ['nullable', 'integer', 'between:-1440,1440'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_name.required' => 'Nama karyawan wajib diisi sebelum melakukan check-in.',
            'employee_name.min' => 'Nama karyawan minimal 2 karakter.',
            'latitude.required' => 'Koordinat latitude wajib dikirim.',
            'latitude.numeric' => 'Koordinat latitude harus berupa angka desimal valid.',
            'latitude.between' => 'Koordinat latitude di luar rentang bumi valid (-90 hingga 90 derajat).',
            'longitude.required' => 'Koordinat longitude wajib dikirim.',
            'longitude.numeric' => 'Koordinat longitude harus berupa angka desimal valid.',
            'longitude.between' => 'Koordinat longitude di luar rentang bumi valid (-180 hingga 180 derajat).',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        /** @var AttendanceSandboxService $service */
        $service = app(AttendanceSandboxService::class);
        $errors = $validator->errors()->toArray();
        $firstError = $validator->errors()->first() ?: 'Payload koordinat atau input tidak valid.';

        throw new HttpResponseException(response()->json([
            'accepted' => false,
            'code' => 'VALIDATION_REJECTED',
            'message' => $firstError,
            'errors' => $errors,
            'clock' => $service->getServerClockPayload(),
            'trace' => [
                [
                    'step' => 'INPUT_GUARD_422',
                    'status' => 'FAIL',
                    'detail' => "Validasi Laravel menolak payload sebelum menyentuh database: {$firstError}",
                ],
            ],
        ], 422));
    }
}
