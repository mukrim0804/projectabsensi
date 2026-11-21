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
     * Strict validation for coordinates, check-in payload, and optional E2EE Timemark photo envelope.
     * Any time-related fields are optional audit metadata only and NEVER trusted as server_timestamp.
     */
    public function rules(): array
    {
        return [
            'employee_name' => ['required', 'string', 'min:2', 'max:80'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_label' => ['nullable', 'string', 'max:80'],
            'gps_source' => ['nullable', 'string', 'in:REALTIME_GPS,FALLBACK_DEFAULT,MAP_MANUAL'],
            'client_reported_time' => ['nullable', 'string', 'max:64'],
            'client_clock_offset_minutes' => ['nullable', 'integer', 'between:-1440,1440'],

            // Optional E2EE encrypted photo envelope (ciphertext created client-side)
            'photo_source' => ['nullable', 'string', 'in:LIVE_CAMERA,SIMULATED_SAMPLE,NONE'],
            'encrypted_payload_b64' => ['nullable', 'string', 'max:900000'],
            'wrapped_key_b64' => ['nullable', 'string', 'max:2048', 'required_with:encrypted_payload_b64'],
            'encryption_iv_b64' => ['nullable', 'string', 'max:128', 'required_with:encrypted_payload_b64'],
            'encryption_alg' => ['nullable', 'string', 'max:64'],
            'photo_sha256' => ['nullable', 'string', 'size:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_name.required' => 'Nama karyawan wajib diisi sebelum melakukan absen.',
            'employee_name.min' => 'Nama karyawan minimal 2 huruf.',
            'latitude.required' => 'Koordinat latitude wajib dikirim.',
            'latitude.numeric' => 'Koordinat latitude harus berupa angka desimal valid.',
            'latitude.between' => 'Koordinat latitude di luar rentang bumi valid (-90 hingga 90 derajat).',
            'longitude.required' => 'Koordinat longitude wajib dikirim.',
            'longitude.numeric' => 'Koordinat longitude harus berupa angka desimal valid.',
            'longitude.between' => 'Koordinat longitude di luar rentang bumi valid (-180 hingga 180 derajat).',
            'wrapped_key_b64.required_with' => 'Kunci enkripsi E2EE (wrapped_key) wajib disertakan bersama foto terenkripsi.',
            'encryption_iv_b64.required_with' => 'Vector inisialisasi (IV) AES-GCM wajib disertakan bersama foto terenkripsi.',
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
