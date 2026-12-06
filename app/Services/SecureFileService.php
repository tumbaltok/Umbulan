<?php

namespace App\Services;

use App\Models\User\User;
use Illuminate\Support\Facades\Storage;

class SecureFileService
{
    public function __construct(protected ApprovalRoutingService $approvalRouting) {}

    /**
     * Memecahkan path berkas dari storage privat ('local') maupun publik ('public')
     * secara aman dengan proteksi anti Path Traversal ([SEC-07]).
     */
    public function resolvePath(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        $sanitized = str_replace(['../', '..\\', "\0"], '', $path);
        $cleanRelative = ltrim($sanitized, '/\\');

        $allowedBases = array_values(array_filter([
            realpath(Storage::disk('local')->path('')),
            realpath(Storage::disk('public')->path('')),
            realpath(storage_path('app/private')),
            realpath(storage_path('app/public')),
            realpath(public_path('images')),
            realpath(public_path('storage')),
        ]));

        // 1. Cek jalur relatif pada disk 'local' (privat) terlebih dahulu, lalu disk 'public'
        foreach ($allowedBases as $base) {
            $candidate = realpath($base . DIRECTORY_SEPARATOR . $cleanRelative);
            if ($candidate && is_file($candidate) && $this->isWithinAllowedBases($candidate, $allowedBases)) {
                return $candidate;
            }
        }

        // 2. Cek jalur absolut langsung bila pemanggil memberikan path lengkap
        $candidateDirect = realpath($path);
        if ($candidateDirect && is_file($candidateDirect) && $this->isWithinAllowedBases($candidateDirect, $allowedBases)) {
            return $candidateDirect;
        }

        return null;
    }

    /**
     * Mengonversi berkas gambar terverifikasi ke Base64 Data URI untuk DomPDF.
     */
    public function imageToBase64(?string $path): ?string
    {
        $targetFile = $this->resolvePath($path);
        if (!$targetFile) {
            return null;
        }

        $ext = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));
        $mimeMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ];

        $mime = $mimeMap[$ext] ?? null;
        if (!$mime) {
            return null;
        }

        $content = @file_get_contents($targetFile);
        if ($content === false) {
            return null;
        }

        return 'data:' . $mime . ';base64,' . base64_encode($content);
    }

    /**
     * Memeriksa apakah user berwenang melihat atau mengunduh lampiran pengajuan.
     */
    public function isUserAuthorizedForSubmission(User $user, object $submission, string $module): bool
    {
        $isOwner = ((int) ($submission->user_id ?? 0) === (int) $user->id);
        $isAdmin = $user->isLevel1();
        $isMonitorOrApprover = $user->isLevel2()
            || ((int) ($submission->approver_tahap_1_id ?? 0) === (int) $user->id)
            || ((int) ($submission->approver_tahap_2_id ?? 0) === (int) $user->id);

        if ($isOwner || $isAdmin || $isMonitorOrApprover) {
            return true;
        }

        if (strtolower((string) ($submission->status_akhir ?? '')) === 'pending') {
            $authCheck = $this->approvalRouting->isUserAuthorizedToApprove($user, $submission, $module);
            if (!empty($authCheck['authorized'])) {
                return true;
            }
        }

        return false;
    }

    protected function isWithinAllowedBases(string $candidate, array $allowedBases): bool
    {
        foreach ($allowedBases as $base) {
            $normalizedBase = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (str_starts_with($candidate, $normalizedBase) || $candidate === rtrim($base, DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
