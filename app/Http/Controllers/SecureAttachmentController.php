<?php

namespace App\Http\Controllers;

use App\Models\Car\PengajuanCar;
use App\Models\Car\PengajuanCarDetail;
use App\Models\Cuti\PengajuanCuti;
use App\Models\Mpr\PengajuanMpr;
use App\Services\SecureFileService;
use App\Services\SecurityTelemetryService;
use Illuminate\Http\Request;

class SecureAttachmentController extends Controller
{
    public function __construct(
        protected SecureFileService $fileService,
        protected SecurityTelemetryService $telemetry
    ) {}

    /**
     * Menyajikan berkas lampiran (Cuti, CAR, MPR) secara aman melalui pemeriksaan otorisasi.
     */
    public function show(Request $request, string $module, int $id, ?int $detailId = null)
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Autentikasi diperlukan.');
        }

        $module = strtolower($module);
        $submission = null;
        $relativePath = null;
        $targetType = null;
        $targetId = $id;

        if ($module === 'cuti') {
            $submission = PengajuanCuti::findOrFail($id);
            $relativePath = $submission->dokumen_pendukung;
            $targetType = PengajuanCuti::class;
        } elseif ($module === 'mpr') {
            $submission = PengajuanMpr::findOrFail($id);
            $relativePath = $submission->dokumen_pendukung;
            $targetType = PengajuanMpr::class;
        } elseif ($module === 'car') {
            if ($detailId !== null) {
                $submission = PengajuanCar::with('details')->findOrFail($id);
                $detail = $submission->details->where('id', $detailId)->firstOrFail();
            } else {
                $detail = PengajuanCarDetail::with('pengajuanCar')->findOrFail($id);
                $submission = $detail->pengajuanCar;
            }

            if (!$submission) {
                abort(404, 'Data pengajuan CAR tidak ditemukan.');
            }

            $relativePath = $detail->dokumen_nota_or_proposal;
            $targetType = PengajuanCar::class;
            $targetId = $submission->id;
        } else {
            abort(404, 'Modul lampiran tidak valid.');
        }

        if (!$this->fileService->isUserAuthorizedForSubmission($user, $submission, $module)) {
            $this->telemetry->record(
                'idor_attachment_blocked',
                'high',
                "Percobaan akses lampiran ilegal ({$module} ID {$targetId}) oleh User ID {$user->id}.",
                [
                    'request' => $request,
                    'user_id' => $user->id,
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                    'status_code' => 403,
                    'soar_action' => 'blocked_403',
                ]
            );

            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk membuka lampiran ini.');
        }

        $fullPath = $this->fileService->resolvePath($relativePath);
        if (!$fullPath || !is_file($fullPath)) {
            abort(404, 'Berkas lampiran tidak ditemukan.');
        }

        return response()->file($fullPath, [
            'Content-Disposition' => 'inline; filename="' . basename($fullPath) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
