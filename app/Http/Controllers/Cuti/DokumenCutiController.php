<?php

namespace App\Http\Controllers\Cuti;

use App\Http\Controllers\Controller;
use App\Models\Cuti\PengajuanCuti;
use App\Services\SecureFileService;
use App\Services\SecurityTelemetryService;
use Barryvdh\DomPDF\Facade\Pdf;

class DokumenCutiController extends Controller
{
    // Menampilkan halaman pratinjau surat cuti
    public function viewSuratCuti(int $id)
    {
        $pengajuan = PengajuanCuti::with(['user'])->findOrFail($id);
        $user = auth()->user();

        if (!app(SecureFileService::class)->isUserAuthorizedForSubmission($user, $pengajuan, 'cuti')) {
            app(SecurityTelemetryService::class)->record(
                'idor_access_blocked',
                'high',
                "Percobaan akses surat cuti ID {$pengajuan->id} ilegal oleh User ID {$user->id}.",
                ['user_id' => $user->id, 'target_type' => PengajuanCuti::class, 'target_id' => $pengajuan->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            abort(403, 'Akses ditolak: Anda tidak memiliki hak untuk melihat surat cuti ini.');
        }

        if ($pengajuan->status_akhir !== 'approved') {
            return redirect()->back()->with('error', 'Surat cuti belum dapat dicetak karena belum disetujui sepenuhnya.');
        }

        return view('cuti.pembungkus_pdf', [
            'id' => $id,
            'title' => 'Surat Cuti - ' . $pengajuan->user->name,
        ]);
    }

    // Menghasilkan dan mengunduh berkas PDF surat cuti resmi
    public function cetakSuratCuti(int $id)
    {
        $pengajuan = PengajuanCuti::with([
            'user.role',
            'jenisCuti',
            'subCuti',
            'approverTahap1.role',
            'approverTahap2.role'
        ])->findOrFail($id);
        $user = auth()->user();

        if (!app(SecureFileService::class)->isUserAuthorizedForSubmission($user, $pengajuan, 'cuti')) {
            app(SecurityTelemetryService::class)->record(
                'idor_access_blocked',
                'high',
                "Percobaan cetak surat cuti ID {$pengajuan->id} ilegal oleh User ID {$user->id}.",
                ['user_id' => $user->id, 'target_type' => PengajuanCuti::class, 'target_id' => $pengajuan->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            abort(403, 'Akses ditolak: Anda tidak memiliki hak untuk mencetak surat cuti ini.');
        }

        if ($pengajuan->status_akhir !== 'approved') {
            return redirect()->back()->with('error', 'Surat cuti belum dapat dicetak karena belum disetujui sepenuhnya.');
        }

        // Data approver tahap 1
        $approverLevel1 = $pengajuan->approverTahap1;

        // Jika hanya 1 level approval, atasan 2 disamakan dengan atasan 1
        if ($pengajuan->status_tahap_2 === 'not_required' || empty($pengajuan->approver_tahap_2_id)) {
            $approverLevel2 = $approverLevel1;
        } else {
            $approverLevel2 = $pengajuan->approverTahap2;
        }

        $pdf = Pdf::loadView('cuti.cetak', compact('pengajuan', 'approverLevel1', 'approverLevel2'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream('Surat_Cuti_' . str_replace(' ', '_', $pengajuan->user->name) . '.pdf');
    }
}
