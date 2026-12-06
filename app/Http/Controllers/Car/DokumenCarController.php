<?php

namespace App\Http\Controllers\Car;

use App\Http\Controllers\Controller;
use App\Models\Car\PengajuanCar;
use App\Models\User\User;
use App\Services\SecureFileService;
use App\Services\SecurityTelemetryService;
use Barryvdh\DomPDF\Facade\Pdf;

class DokumenCarController extends Controller
{
    // Menghasilkan dokumen PDF cetak untuk pengajuan CAR yang telah disetujui penuh
    public function print(int $id)
    {
        $car = PengajuanCar::with([
            'user.role',
            'details',
            'approverTahap1.role',
            'approverTahap2.role'
        ])->findOrFail($id);

        $user = auth()->user();
        if (!app(SecureFileService::class)->isUserAuthorizedForSubmission($user, $car, 'car')) {
            app(SecurityTelemetryService::class)->record(
                'idor_access_blocked',
                'high',
                "Percobaan akses cetak CAR ID {$car->id} ilegal oleh User ID {$user->id}.",
                ['user_id' => $user->id, 'target_type' => PengajuanCar::class, 'target_id' => $car->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            abort(403, 'Akses ditolak: Anda tidak memiliki hak untuk mencetak dokumen CAR ini.');
        }

        if ($car->status_akhir !== 'approved') {
            return redirect()->back()->with('error', 'Dokumen CAR belum disetujui secara penuh.');
        }

        $approverLevel1 = $car->approverTahap1;

        // Jika 1 level approval, samakan penandatangan Tahap 2 dengan Tahap 1
        if ($car->status_tahap_2 === 'not_required' || empty($car->approver_tahap_2_id)) {
            $approverLevel2 = $approverLevel1;
        } else {
            $approverLevel2 = $car->approverTahap2;
        }

        $director = User::whereHas('roles', function ($q) {
            $q->where('role_name', 'LIKE', '%PRESIDENT%')
              ->orWhere('role_name', 'LIKE', '%EXECUTIVE%')
              ->orWhere('role_name', 'LIKE', '%DIRECTOR%');
        })->first();

        // Konversi berkas logo dan tanda tangan digital ke Base64 Data URI untuk DomPDF
        $logoBase64   = $this->imageToBase64(public_path('images/logo.png')) ?? $this->imageToBase64(public_path('images/iconfav.png'));
        $sigRequester = $car->user && $car->user->signature ? $this->imageToBase64(storage_path('app/public/' . $car->user->signature)) : null;
        $sigApprover1 = $approverLevel1 && $approverLevel1->signature ? $this->imageToBase64(storage_path('app/public/' . $approverLevel1->signature)) : null;
        $sigApprover2 = $approverLevel2 && $approverLevel2->signature ? $this->imageToBase64(storage_path('app/public/' . $approverLevel2->signature)) : null;
        $sigDirector  = $director && $director->signature ? $this->imageToBase64(storage_path('app/public/' . $director->signature)) : null;

        $pdf = Pdf::loadView('car.carcetak', compact(
            'car',
            'approverLevel1',
            'approverLevel2',
            'director',
            'logoBase64',
            'sigRequester',
            'sigApprover1',
            'sigApprover2',
            'sigDirector'
        ));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream('CAR_' . sprintf('%03d', $car->id) . '.pdf');
    }

    // [SEC-07 FIX] Mengonversi path file gambar menjadi Base64 via SecureFileService
    private function imageToBase64(?string $path): ?string
    {
        return app(SecureFileService::class)->imageToBase64($path);
    }
}
