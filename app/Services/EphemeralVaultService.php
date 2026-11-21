<?php

namespace App\Services;

use App\Models\Attendance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Ephemeral Zero-Knowledge Encrypted Photo Vault.
 *
 * Stores ONLY client-encrypted opaque ciphertext (.enc) with strict TTL (max 10 minutes)
 * using native PHP file operations (no fileinfo extension required, shared-hosting safe).
 */
class EphemeralVaultService
{
    public function baseDir(): string
    {
        return rtrim((string) config('attendance.ephemeral_vault_dir', storage_path('app/ephemeral_vault')), '/\\');
    }

    /**
     * Persist client-encrypted ciphertext bytes into isolated sandbox folder.
     *
     * @return array{relative_path: string, size_bytes: int, ciphertext_preview: string}
     */
    public function storeEncryptedBlob(string $sandboxToken, string $base64Ciphertext): array
    {
        $rawBytes = base64_decode($base64Ciphertext, true);
        if ($rawBytes === false || $rawBytes === '') {
            throw new InvalidArgumentException('Payload terenkripsi tidak valid (bukan base64 sah).');
        }

        $maxBytes = (int) config('attendance.max_encrypted_payload_bytes', 650000);
        $sizeBytes = strlen($rawBytes);
        if ($sizeBytes > $maxBytes) {
            throw new InvalidArgumentException("Ukuran payload terenkripsi melebihi batas {$maxBytes} byte.");
        }

        $safeToken = preg_replace('/[^A-Za-z0-9_-]/', '', $sandboxToken) ?: 'SBX-ANON';
        $dir = $this->baseDir().DIRECTORY_SEPARATOR.$safeToken;
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $fileName = Str::uuid()->toString().'.enc';
        $fullPath = $dir.DIRECTORY_SEPARATOR.$fileName;
        file_put_contents($fullPath, $rawBytes, LOCK_EX);

        return [
            'relative_path' => $safeToken.'/'.$fileName,
            'size_bytes' => $sizeBytes,
            'ciphertext_preview' => substr($base64Ciphertext, 0, 96).'...',
        ];
    }

    /**
     * Read opaque encrypted blob as base64 string (still unreadable by server/dev).
     */
    public function readEncryptedBlob(?string $relativePath): ?string
    {
        $fullPath = $this->resolveSafeFullPath($relativePath);
        if ($fullPath === null || ! is_file($fullPath)) {
            return null;
        }

        $bytes = @file_get_contents($fullPath);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        return base64_encode($bytes);
    }

    /**
     * Physically delete a single encrypted file from disk.
     */
    public function deleteFile(?string $relativePath): bool
    {
        $fullPath = $this->resolveSafeFullPath($relativePath);
        if ($fullPath === null || ! is_file($fullPath)) {
            return false;
        }

        return @unlink($fullPath);
    }

    /**
     * Physically wipe all encrypted files belonging to a sandbox session.
     */
    public function purgeSandboxDirectory(string $sandboxToken): int
    {
        $safeToken = preg_replace('/[^A-Za-z0-9_-]/', '', $sandboxToken) ?: '';
        if ($safeToken === '') {
            return 0;
        }

        $dir = $this->baseDir().DIRECTORY_SEPARATOR.$safeToken;
        if (! is_dir($dir)) {
            return 0;
        }

        $deleted = 0;
        $files = glob($dir.DIRECTORY_SEPARATOR.'*.enc') ?: [];
        foreach ($files as $file) {
            if (is_file($file) && @unlink($file)) {
                $deleted++;
            }
        }

        @rmdir($dir);

        return $deleted;
    }

    /**
     * Purge all expired ephemeral encrypted photos across all sandboxes (TTL <= now).
     *
     * @return array{purged_records: int, deleted_files: int}
     */
    public function purgeExpired(?CarbonImmutable $now = null): array
    {
        $tz = (string) config('attendance.timezone', 'Asia/Makassar');
        $cutoff = ($now ?? CarbonImmutable::now($tz))->format('Y-m-d H:i:s');

        $expired = Attendance::query()
            ->whereNotNull('photo_expires_at')
            ->whereNull('photo_purged_at')
            ->where('photo_expires_at', '<=', $cutoff)
            ->get();

        $purgedRecords = 0;
        $deletedFiles = 0;

        foreach ($expired as $record) {
            if ($this->deleteFile($record->encrypted_photo_path)) {
                $deletedFiles++;
            }

            $record->forceFill([
                'encrypted_photo_path' => null,
                'encryption_iv' => null,
                'wrapped_key' => null,
                'photo_size_bytes' => 0,
                'photo_purged_at' => $cutoff,
            ])->save();

            $purgedRecords++;
        }

        return [
            'purged_records' => $purgedRecords,
            'deleted_files' => $deletedFiles,
        ];
    }

    /**
     * Resolve relative path strictly inside ephemeral_vault to prevent path traversal.
     */
    private function resolveSafeFullPath(?string $relativePath): ?string
    {
        if (! is_string($relativePath) || trim($relativePath) === '') {
            return null;
        }

        $normalized = str_replace(['\\', '..'], ['/', ''], ltrim($relativePath, '/\\'));
        if (! preg_match('/^[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+\.enc$/', $normalized)) {
            return null;
        }

        return $this->baseDir().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $normalized);
    }
}
