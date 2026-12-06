<?php

namespace App\Http\Controllers\Cuti;

use App\Http\Controllers\Controller;
use App\Models\Cuti\JenisCuti;
use App\Models\Cuti\PengajuanCuti;
use App\Models\Cuti\SaldoCuti;
use App\Models\Cuti\SubCuti;
use App\Models\User\User;
use App\Services\CalendarScheduleService;
use App\Services\ScheduleService;
use App\Traits\CutiHelperTrait;
use App\Jobs\SendPushNotification;
use App\Services\ApprovalRoutingService;
use App\Services\SecureFileService;
use App\Services\SecurityTelemetryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PengajuanCutiController extends Controller
{
    use CutiHelperTrait;

    protected ScheduleService $scheduleService;
    protected CalendarScheduleService $calendarScheduleService;

    public function __construct(ScheduleService $scheduleService, CalendarScheduleService $calendarScheduleService)
    {
        $this->scheduleService = $scheduleService;
        $this->calendarScheduleService = $calendarScheduleService;
    }

    // Menghitung jumlah hari kerja efektif (mengecualikan hari libur normal / roster)
    private function hitungHariKerjaEfektif(User $user, Carbon $tanggalMulai, Carbon $tanggalSelesai): int
    {
        $totalHariKerja = 0;
        $currentDate = $tanggalMulai->copy();

        $holidays = $this->calendarScheduleService->getNationalHolidays($tanggalMulai->year);

        while ($currentDate->lte($tanggalSelesai)) {
            $dateString = $currentDate->format('Y-m-d');
            $daySchedule = $this->scheduleService->getTodaySchedule($user, $dateString);

            if ($user->schedule_type !== 'roster') {
                // Jadwal Normal (Senin - Jumat): Hari libur dan tanggal merah nasional tidak dihitung
                $isNationalHoliday = isset($holidays[$dateString]);
                if (!$daySchedule['is_day_off'] && !$isNationalHoliday) {
                    $totalHariKerja++;
                }
            } else {
                // Jadwal Roster: Hanya hari kerja aktif yang dihitung (libur roster dilewati)
                if (!$daySchedule['is_day_off'] && ($daySchedule['shift_type'] ?? '') !== 'libur') {
                    $totalHariKerja++;
                }
            }

            $currentDate->addDay();
        }

        return $totalHariKerja;
    }

    // Menampilkan formulir pengajuan cuti/izin baru
    public function create()
    {
        $user = Auth::user();
        if (!$user->isAccountComplete()) {
            return redirect()->route('dashboard')->with('error', 'Akses Ditolak: Anda wajib melengkapi verifikasi email, tanda tangan digital (TTD), dan jadwal kerja sebelum dapat membuat pengajuan.');
        }

        $jenisCuti = JenisCuti::with(['subCutis' => function ($q) use ($user) {
            $q->orderBy('id');
            if (!$user->isPerempuan()) {
                $q->whereRaw('LOWER(name_cuti) NOT LIKE ?', ['%haid%'])
                    ->whereRaw('LOWER(name_cuti) NOT LIKE ?', ['%bersalin%'])
                    ->whereRaw('LOWER(name_cuti) NOT LIKE ?', ['%gugur%'])
                    ->where(function ($sub) {
                        $sub->whereRaw('LOWER(name_cuti) NOT LIKE ?', ['%melahirkan%'])
                            ->orWhereRaw('LOWER(name_cuti) LIKE ?', ['%istri%']);
                    });
            } else {
                $q->whereRaw('LOWER(name_cuti) NOT LIKE ?', ['%istri melahirkan%']);
            }
        }])
            ->whereNull('parent_id')
            ->orderBy('id')
            ->get();

        $cutiTahunan = JenisCuti::where('kode_cuti', 'CT')
            ->orWhere('name_cuti', 'LIKE', '%Tahunan%')
            ->first();

        $tahunSekarang = Carbon::now()->year;
        $saldoTahunan = null;
        if ($cutiTahunan) {
            $saldoTahunan = SaldoCuti::where('user_id', $user->id)
                ->where('jenis_cuti_id', $cutiTahunan->id)
                ->where('tahun', $tahunSekarang)
                ->first();
        }

        $sisaSaldo = $saldoTahunan ? $saldoTahunan->sisa_saldo : 0;
        $kuotaAwal = $saldoTahunan ? $saldoTahunan->kuota_awal : ($cutiTahunan->kuota_default ?? 12);
        $cutiTerpakai = max(0, $kuotaAwal - $sisaSaldo);

        // Pengajuan cuti tahunan yang masih berstatus pending
        $pendingHari = (int) DB::table('pengajuan_cutis')
            ->where('user_id', $user->id)
            ->where('jenis_cuti_id', $cutiTahunan?->id ?? 4)
            ->where('status_akhir', 'pending')
            ->sum('total_hari');

        // Kalender hari libur nasional tahun ini dan tahun depan
        $holidays = $this->calendarScheduleService->getNationalHolidays($tahunSekarang);
        try {
            $nextYearHolidays = $this->calendarScheduleService->getNationalHolidays($tahunSekarang + 1);
            if (is_array($nextYearHolidays)) {
                $holidays = array_merge($holidays, $nextYearHolidays);
            }
        } catch (\Throwable $th) {
            // Abaikan jika kalender tahun depan belum tersedia
        }

        // Tanggal libur roster jika user memiliki pola shift roster
        $rosterOffDates = [];
        if ($user->schedule_type === 'roster' && !empty($user->roster_start_date)) {
            $startDate = Carbon::now()->startOfMonth();
            $endDate = Carbon::now()->addMonths(2)->endOfMonth();
            $curr = $startDate->copy();
            while ($curr->lte($endDate)) {
                $sched = $this->scheduleService->getTodaySchedule($user, $curr->format('Y-m-d'));
                if ($sched['is_day_off'] || ($sched['shift_type'] ?? '') === 'libur') {
                    $rosterOffDates[] = $curr->format('Y-m-d');
                }
                $curr->addDay();
            }
        }

        // 3 riwayat pengajuan cuti terakhir untuk intisari di sidebar
        $recentLeaves = PengajuanCuti::with(['jenisCuti', 'subCuti'])
            ->where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->limit(3)
            ->get();

        $approvalRoute = app(ApprovalRoutingService::class)->resolveApprovalRoute($user, 'cuti');

        return view('cuti.cuticreate', compact(
            'jenisCuti',
            'sisaSaldo',
            'cutiTahunan',
            'saldoTahunan',
            'kuotaAwal',
            'cutiTerpakai',
            'pendingHari',
            'holidays',
            'rosterOffDates',
            'recentLeaves',
            'approvalRoute'
        ));
    }

    // Menyimpan pengajuan cuti/izin baru dari antarmuka web
    public function storeWeb(Request $request)
    {
        $user = Auth::user();
        if (!$user->isAccountComplete()) {
            return redirect()->route('dashboard')->with('error', 'Akses Ditolak: Anda wajib melengkapi verifikasi email, tanda tangan digital (TTD), dan jadwal kerja sebelum dapat membuat pengajuan.');
        }

        $aturanDokumen = 'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048';
        $request->validate([
            'jenis_cuti_id' => 'required|exists:jenis_cutis,id',
            'sub_cuti_id'   => 'nullable|exists:jenis_cutis,id',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date|after_or_equal:tanggal_mulai',
            'alasan_cuti'   => 'nullable|string',
        ]);

        if ($request->sub_cuti_id) {
            $subCuti = SubCuti::find($request->sub_cuti_id);
            if ($subCuti && $subCuti->apakah_wajib_dokumen) {
                $aturanDokumen = 'required|file|mimes:pdf,jpg,jpeg,png|max:2048';
            }
        }

        $request->validate([
            'dokumen_pendukung' => $aturanDokumen,
        ], [
            'dokumen_pendukung.required' => 'Dokumen pendukung wajib diunggah untuk jenis cuti yang Anda pilih.',
        ]);

        /** @var User $user */
        $user = Auth::user();
        $tanggalMulaiBaru = Carbon::parse($request->tanggal_mulai)->format('Y-m-d');
        $tanggalSelesaiBaru = Carbon::parse($request->tanggal_selesai)->format('Y-m-d');

        $mulai = Carbon::parse($request->tanggal_mulai);
        $selesai = Carbon::parse($request->tanggal_selesai);

        $totalHari = $this->hitungHariKerjaEfektif($user, $mulai, $selesai);

        if ($totalHari === 0) {
            $pesanPeringatan = ($user->schedule_type === 'roster')
                ? '⚠️ Rentang tanggal yang Anda pilih bertepatan dengan Hari Libur Roster (Off Day) Anda dan tidak memotong kuota.'
                : '⚠️ Rentang tanggal yang Anda pilih bertepatan dengan Hari Libur Resmi / Tanggal Merah dan tidak memotong kuota.';

            return back()->withErrors(['error' => $pesanPeringatan])->withInput();
        }

        $jenisCutiId = $request->jenis_cuti_id;
        $subCutiId = $request->sub_cuti_id;
        $tahunSekarang = Carbon::parse($request->tanggal_mulai)->year;
        $bulanSekarang = Carbon::parse($request->tanggal_mulai)->month;

        $jenisDb = JenisCuti::find($jenisCutiId);
        $namaJenis = strtolower($jenisDb?->name_cuti ?? '');
        $subDb = $subCutiId ? SubCuti::find($subCutiId) : null;
        $namaSub = strtolower($subDb?->nama_sub_cuti ?? '');

        $isKhususPerempuan = static function (string $name): bool {
            return str_contains($name, 'haid')
                || str_contains($name, 'bersalin')
                || str_contains($name, 'gugur')
                || (str_contains($name, 'melahirkan') && !str_contains($name, 'istri'));
        };

        if (($isKhususPerempuan($namaJenis) || $isKhususPerempuan($namaSub)) && !$user->isPerempuan()) {
            $label = $subDb?->nama_sub_cuti ?? $jenisDb?->name_cuti ?? 'Cuti Khusus Perempuan';
            return back()->withErrors(['error' => 'Pengajuan ' . $label . ' hanya diperuntukkan bagi karyawan perempuan.'])->withInput();
        }

        if ((str_contains($namaJenis, 'istri melahirkan') || str_contains($namaSub, 'istri melahirkan')) && $user->isPerempuan()) {
            return back()->withErrors(['error' => 'Pengajuan Cuti Istri Melahirkan hanya diperuntukkan bagi karyawan laki-laki.'])->withInput();
        }

        if ($subCutiId && $subDb) {
            if (str_contains($namaSub, 'haid')) {
                // [SEC-06 FIX] Validasi Lintas Bulan Kalender (Cross-Month Boundary Guard)
                $mulaiBulan = Carbon::parse($request->tanggal_mulai)->month;
                $selesaiBulan = Carbon::parse($request->tanggal_selesai)->month;
                if ($mulaiBulan !== $selesaiBulan) {
                    return back()->withErrors(['error' => 'Pengajuan Cuti Haid tidak boleh melintasi pergantian bulan kalender. Silakan buat pengajuan terpisah untuk masing-masing bulan.'])->withInput();
                }
            }
        }

        $namaDokumen = null;
        if ($request->hasFile('dokumen_pendukung')) {
            $namaDokumen = $request->file('dokumen_pendukung')->store('dokumen_cuti', 'local');
        }

        // PENENTUAN STATUS AWAL BERDASARKAN DYNAMIC APPROVAL RULES DI ROLE PEMOHON
        $approvalService = app(ApprovalRoutingService::class);
        $route = $approvalService->resolveApprovalRoute($user, 'cuti');

        if (!$route['success']) {
            return back()->withErrors([
                'error' => $route['error'] ?? 'Alur persetujuan cuti untuk jabatan Anda belum dikonfigurasi oleh Administrator. Silakan hubungi admin HRD.'
            ])->withInput();
        }

        $levels          = $route['levels'];
        $approver1RoleId = $route['approver_1_role_id'];
        $approver2RoleId = $route['approver_2_role_id'];
        $statusTahap1    = $route['status_tahap_1'];
        $statusTahap2    = $route['status_tahap_2'];
        $statusAkhir     = $route['status_akhir'];

        DB::beginTransaction();
        try {
            // [SEC-06 FIX] Validasi Kuota Cuti Haid Atomik dengan Row-Locking di dalam transaksi DB
            if ($subCutiId && isset($subDb) && str_contains(strtolower($subDb->nama_sub_cuti), 'haid')) {
                $totalHaidBulanIni = DB::table('pengajuan_cutis')
                    ->where('user_id', $user->id)
                    ->where('sub_cuti_id', $subCutiId)
                    ->whereIn(DB::raw('LOWER(status_akhir)'), ['pending', 'approved'])
                    ->whereMonth('tanggal_mulai', $bulanSekarang)
                    ->whereYear('tanggal_mulai', $tahunSekarang)
                    ->lockForUpdate()
                    ->sum('total_hari');

                if (((int)$totalHaidBulanIni + $totalHari) > 2) {
                    DB::rollBack();
                    return back()->withErrors(['error' => 'Batas jatah kuota Cuti Haid maksimal adalah 2 hari per bulan. Sisa kuota tidak mencukupi.'])->withInput();
                }
            }
            // [C-02 FIX] Validasi kuota saldo DI DALAM transaksi DB dengan pessimistic row-locking
            if ($this->alurPotongSaldo($jenisCutiId, $subCutiId)) {
                $cutiTahunanId = $this->getCutiTahunanId();
                $saldo = SaldoCuti::where('user_id', $user->id)
                    ->where('jenis_cuti_id', $cutiTahunanId)
                    ->where('tahun', $tahunSekarang)
                    ->lockForUpdate()
                    ->first();

                if (! $saldo) {
                    DB::rollBack();
                    return redirect()->back()->withErrors(['error' => 'Sisa kuota cuti tahunan Anda belum diatur oleh admin.'])->withInput();
                }

                $this->validasiDanCekSaldo($user->id, $jenisCutiId, $subCutiId, $tahunSekarang, $totalHari);
            }

            // [C-02 FIX] Pengecekan cuti bentrok di dalam transaksi ber-lock
            $cutiBentrok = DB::table('pengajuan_cutis')
                ->where('user_id', $user->id)
                ->whereIn(DB::raw('LOWER(status_akhir)'), ['pending', 'approved'])
                ->where(function ($query) use ($tanggalMulaiBaru, $tanggalSelesaiBaru) {
                    $query->where(function ($q) use ($tanggalMulaiBaru) {
                        $q->where('tanggal_mulai', '<=', $tanggalMulaiBaru)->where('tanggal_selesai', '>=', $tanggalMulaiBaru);
                    })
                        ->orWhere(function ($q) use ($tanggalSelesaiBaru) {
                            $q->where('tanggal_mulai', '<=', $tanggalSelesaiBaru)->where('tanggal_selesai', '>=', $tanggalSelesaiBaru);
                        })
                        ->orWhere(function ($q) use ($tanggalMulaiBaru, $tanggalSelesaiBaru) {
                            $q->where('tanggal_mulai', '>=', $tanggalMulaiBaru)->where('tanggal_selesai', '<=', $tanggalSelesaiBaru);
                        });
                })
                ->lockForUpdate()
                ->first();

            if ($cutiBentrok) {
                DB::rollBack();
                return back()->withErrors(['error' => 'Ditolak! Terdapat pengajuan yang berstatus sama di tanggal tersebut.'])->withInput();
            }

            $pengajuan = PengajuanCuti::create([
                'user_id'             => $user->id,
                'jenis_cuti_id'       => $jenisCutiId,
                'sub_cuti_id'         => $subCutiId,
                'tanggal_mulai'       => $request->tanggal_mulai,
                'tanggal_selesai'     => $request->tanggal_selesai,
                'total_hari'          => $totalHari,
                'alasan_cuti'         => $request->alasan_cuti ?? '',
                'dokumen_pendukung'   => $namaDokumen,
                'status_tahap_1'      => $statusTahap1,
                'approver_tahap_1_id' => $statusTahap1 === 'approved' ? $user->id : null,
                'status_tahap_2'      => $statusTahap2,
                'approver_tahap_2_id' => $statusTahap2 === 'approved' ? $user->id : null,
                'status_akhir'        => $statusAkhir,
            ]);

            if ($statusAkhir === 'approved') {
                $this->sinkronisasiCutiDanAbsen($pengajuan);
            }

            DB::commit();

            // KIRIM PUSH NOTIFICATION KE ATASAN TAHAP 1
            if ($statusTahap1 === 'pending' && !empty($approver1RoleId)) {
                try {
                    $approvers = $approvalService->getApproversForStage($user, 'cuti', 1);

                    foreach ($approvers as $approver) {
                        SendPushNotification::sendNewSubmission('cuti', $pengajuan, $approver, 1);
                    }
                } catch (\Exception $notifEx) {
                    Log::error('Gagal mengirim push notification cuti baru: ' . $notifEx->getMessage());
                }
            }

            return redirect()->route('cuti.riwayat')->with('success', 'Pengajuan cuti/ijin berhasil dikirim!');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Gagal memproses pengajuan cuti user ID {$user->id}: " . $e->getMessage());

            // Tampilkan pesan validasi bisnis yang ramah, hindari ekspos internal SQL/sistem
            $errorMsg = ($e instanceof \Exception && $e->getCode() === 0 && !str_contains($e->getMessage(), 'SQLSTATE'))
                ? $e->getMessage()
                : 'Terjadi kesalahan sistem saat memproses pengajuan cuti Anda. Silakan coba kembali.';

            return back()->withErrors(['error' => $errorMsg])->withInput();
        }
    }

    // Menampilkan riwayat seluruh pengajuan cuti milik pengguna saat ini
    public function riwayatView(Request $request)
    {
        $pengajuanCuti = DB::table('pengajuan_cutis')
            ->leftJoin('jenis_cutis', 'pengajuan_cutis.jenis_cuti_id', '=', 'jenis_cutis.id')
            ->leftJoin('jenis_cutis as sub_cutis', 'pengajuan_cutis.sub_cuti_id', '=', 'sub_cutis.id')
            ->where('pengajuan_cutis.user_id', $request->user()->id)
            ->select('pengajuan_cutis.*', 'jenis_cutis.name_cuti', 'sub_cutis.name_cuti as nama_sub_cuti')
            ->orderBy('pengajuan_cutis.created_at', 'desc')
            ->get();

        return view('cuti.cutiriwayat', compact('pengajuanCuti'));
    }

    // Mengambil rincian data pengajuan cuti via JSON [C-03 FIX IDOR]
    public function detailCutiJSON(int $id)
    {
        $cuti = PengajuanCuti::with(['jenisCuti', 'subCuti'])->findOrFail($id);
        $user = Auth::user();

        if (!app(SecureFileService::class)->isUserAuthorizedForSubmission($user, $cuti, 'cuti')) {
            app(SecurityTelemetryService::class)->record(
                'idor_access_blocked',
                'high',
                "Percobaan akses detail cuti ID {$cuti->id} secara ilegal oleh User ID {$user->id}.",
                ['user_id' => $user->id, 'target_type' => PengajuanCuti::class, 'target_id' => $cuti->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            return response()->json([
                'status'  => 'error',
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk melihat rincian pengajuan ini.',
            ], 403);
        }

        return response()->json([
            'name_cuti' => $cuti->jenisCuti->name_cuti ?? '-',
            'nama_sub_cuti' => $cuti->subCuti->nama_sub_cuti ?? null,
            'tanggal_mulai_formatted' => Carbon::parse($cuti->tanggal_mulai)->format('d M Y'),
            'tanggal_selesai_formatted' => Carbon::parse($cuti->tanggal_selesai)->format('d M Y'),
            'total_hari' => $cuti->total_hari,
            'alasan_cuti' => $cuti->alasan_cuti,
            'status_tahap_1' => $cuti->status_tahap_1,
            'status_tahap_2' => $cuti->status_tahap_2,
            'status_akhir' => $cuti->status_akhir,
            'catatan_penolakan' => $cuti->catatan_penolakan,
            'dokumen_pendukung' => $cuti->dokumen_pendukung,
            'dokumen_url' => $cuti->dokumen_pendukung ? route('attachments.show', ['module' => 'cuti', 'id' => $cuti->id]) : null,
        ]);
    }

    // Menampilkan halaman pratinjau surat cuti
    public function viewSuratCuti(int $id)
    {
        $pengajuan = PengajuanCuti::with(['user'])->findOrFail($id);
        $user = Auth::user();

        if (!app(SecureFileService::class)->isUserAuthorizedForSubmission($user, $pengajuan, 'cuti')) {
            app(SecurityTelemetryService::class)->record(
                'idor_access_blocked',
                'high',
                "Percobaan akses pratinjau surat cuti ID {$pengajuan->id} ilegal oleh User ID {$user->id}.",
                ['user_id' => $user->id, 'target_type' => PengajuanCuti::class, 'target_id' => $pengajuan->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            abort(403, 'Akses ditolak: Anda tidak memiliki hak untuk melihat surat cuti ini.');
        }

        if ($pengajuan->status_akhir !== 'approved') {
            return redirect()->back()->with('error', 'Surat cuti belum dapat dilihat karena belum disetujui sepenuhnya.');
        }

        return view('cuti.pembungkus_pdf', [
            'id' => $id,
            'title' => 'Surat Cuti - ' . $pengajuan->user->name,
        ]);
    }

    // Menghasilkan dokumen PDF cetak surat cuti [C-04 FIX IDOR]
    public function cetakSuratCuti(int $id)
    {
        $pengajuan = PengajuanCuti::with([
            'user.role',
            'user.station',
            'jenisCuti',
            'subCuti',
            'approverTahap1.role',
            'approverTahap2.role'
        ])->findOrFail($id);

        $user = Auth::user();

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
            return redirect()->back()->with('error', 'Surat cuti belum disetujui sepenuhnya.');
        }

        $approverLevel1 = $pengajuan->approverTahap1;

        if ($pengajuan->status_tahap_2 === 'not_required' || empty($pengajuan->approver_tahap_2_id)) {
            $approverLevel2 = $approverLevel1;
        } else {
            $approverLevel2 = $pengajuan->approverTahap2;
        }

        $data = [
            'id'             => $id,
            'title'          => 'Surat Cuti - ' . $pengajuan->user->name,
            'pengajuan'      => $pengajuan,
            'approverLevel1' => $approverLevel1,
            'approverLevel2' => $approverLevel2,
        ];

        $pdf = Pdf::loadView('cuti.cuticetak', $data)->setPaper('a4', 'portrait');

        return $pdf->stream('Surat-Cuti-' . str_replace(' ', '_', $pengajuan->user->name) . '.pdf');
    }

    // Mengambil daftar sub-cuti berdasarkan ID jenis cuti induk (JSON)
    public function handleSubCuti(int $id)
    {
        $user = Auth::user();
        $jenis = JenisCuti::with(['subCutis' => fn ($q) => $q->orderBy('id')])
            ->whereNull('parent_id')
            ->findOrFail($id);

        $subs = $jenis->subCutis->filter(function ($sub) use ($user) {
            $name = strtolower($sub->nama_sub_cuti ?? $sub->name_cuti ?? '');
            if (!$user->isPerempuan()) {
                if (str_contains($name, 'haid') || str_contains($name, 'bersalin') || str_contains($name, 'gugur')) {
                    return false;
                }
                if (str_contains($name, 'melahirkan') && !str_contains($name, 'istri')) {
                    return false;
                }
                return true;
            }
            return !str_contains($name, 'istri melahirkan');
        })->values();

        return response()->json($subs);
    }
}
