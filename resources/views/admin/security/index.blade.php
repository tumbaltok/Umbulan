@extends('layouts.app')
@section('title', 'Monitoring Keamanan SIEM & Audit Trail')

@section('content')
<div class="max-w-7xl mx-auto mt-6 px-4 space-y-6">

    {{-- HEADER --}}
    <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 shadow-xs p-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="flex items-center gap-3.5">
            <span class="w-11 h-11 rounded-xl bg-sky-100 dark:bg-sky-950/60 text-sky-600 dark:text-sky-400 flex items-center justify-center text-lg shadow-xs shrink-0">
                <i class="fa-solid fa-shield-halved"></i>
            </span>
            <div>
                <h1 class="text-xl font-bold text-slate-800 dark:text-slate-100">Monitoring Keamanan SIEM &amp; Audit Trail</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">Telemetri peristiwa autentikasi, deteksi anomali BAS/IDOR, respons SOAR, dan histori perubahan data inti.</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('admin.security.index', ['tab' => 'events']) }}"
               class="px-4 py-2 rounded-xl text-xs font-bold transition-colors {{ $tab !== 'audit' ? 'bg-sky-600 text-white shadow-xs' : 'bg-slate-100 dark:bg-slate-700 text-slate-600 dark:text-slate-300' }}">
                <i class="fa-solid fa-radar mr-1.5"></i> Event SIEM ({{ $events->total() }})
            </a>
            <a href="{{ route('admin.security.index', ['tab' => 'audit']) }}"
               class="px-4 py-2 rounded-xl text-xs font-bold transition-colors {{ $tab === 'audit' ? 'bg-sky-600 text-white shadow-xs' : 'bg-slate-100 dark:bg-slate-700 text-slate-600 dark:text-slate-300' }}">
                <i class="fa-solid fa-database mr-1.5"></i> Audit Trail ({{ $auditLogs->total() }})
            </a>
        </div>
    </div>

    @if(session('success'))
        <div class="bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 px-4 py-3 rounded-xl text-xs font-semibold flex items-center gap-2">
            <i class="fa-solid fa-circle-check text-emerald-600 dark:text-emerald-400"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    {{-- KARTU STATISTIK --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 p-5 shadow-xs">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wider">Event Keamanan (24 Jam)</span>
            <p class="text-2xl font-black text-slate-800 dark:text-slate-100 mt-1">{{ $stats['events_24h'] }}</p>
        </div>
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 p-5 shadow-xs">
            <span class="text-xs font-semibold text-rose-500 uppercase tracking-wider">High / Critical Belum Selesai</span>
            <p class="text-2xl font-black text-rose-600 dark:text-rose-400 mt-1">{{ $stats['high_unresolved'] }}</p>
        </div>
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 p-5 shadow-xs">
            <span class="text-xs font-semibold text-amber-500 uppercase tracking-wider">Akses Ditolak 403 (7 Hari)</span>
            <p class="text-2xl font-black text-amber-600 dark:text-amber-400 mt-1">{{ $stats['blocked_403_7d'] }}</p>
        </div>
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 p-5 shadow-xs">
            <span class="text-xs font-semibold text-sky-500 uppercase tracking-wider">Mutasi Audit Trail (7 Hari)</span>
            <p class="text-2xl font-black text-sky-600 dark:text-sky-400 mt-1">{{ $stats['audit_logs_7d'] }}</p>
        </div>
    </div>

    @if($tab !== 'audit')
        {{-- FILTER SIEM --}}
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 p-5 shadow-xs">
            <form method="GET" action="{{ route('admin.security.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
                <input type="hidden" name="tab" value="events">
                <div>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Tingkat Keparahan</label>
                    <select name="severity" class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-xs rounded-xl px-3 py-2.5 text-slate-800 dark:text-slate-200">
                        <option value="">Semua Level</option>
                        @foreach(['critical', 'high', 'medium', 'low', 'info'] as $sev)
                            <option value="{{ $sev }}" {{ $severity === $sev ? 'selected' : '' }}>{{ strtoupper($sev) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Tipe Event</label>
                    <select name="event_type" class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-xs rounded-xl px-3 py-2.5 text-slate-800 dark:text-slate-200">
                        <option value="">Semua Event</option>
                        @foreach($eventTypes as $type)
                            <option value="{{ $type }}" {{ $eventType === $type ? 'selected' : '' }}>{{ $type }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Status Penanganan</label>
                    <select name="status" class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-xs rounded-xl px-3 py-2.5 text-slate-800 dark:text-slate-200">
                        <option value="all" {{ $status === 'all' ? 'selected' : '' }}>Semua Status</option>
                        <option value="unresolved" {{ $status === 'unresolved' ? 'selected' : '' }}>Belum Ditangani</option>
                        <option value="resolved" {{ $status === 'resolved' ? 'selected' : '' }}>Sudah Selesai</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cari IP / Path / Ringkasan</label>
                    <input type="text" name="q" value="{{ $search }}" placeholder="Contoh: 127.0.0.1 atau idor..."
                           class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 text-xs rounded-xl px-3 py-2.5 text-slate-800 dark:text-slate-200">
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="flex-1 bg-slate-800 hover:bg-slate-900 text-white text-xs font-semibold py-2.5 px-4 rounded-xl">
                        Filter
                    </button>
                    <a href="{{ route('admin.security.index') }}" class="bg-slate-100 dark:bg-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold py-2.5 px-3 rounded-xl">
                        Reset
                    </a>
                </div>
            </form>
        </div>

        {{-- TABEL SECURITY EVENTS --}}
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 shadow-xs overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-slate-50 dark:bg-slate-900/60 text-slate-400 text-xs font-bold uppercase tracking-wider border-b border-slate-100 dark:border-slate-700">
                            <th class="px-5 py-3.5">Waktu</th>
                            <th class="px-5 py-3.5">Severity</th>
                            <th class="px-5 py-3.5">Event &amp; SOAR</th>
                            <th class="px-5 py-3.5">Aktor &amp; IP</th>
                            <th class="px-5 py-3.5">Ringkasan</th>
                            <th class="px-5 py-3.5 text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700/60 text-xs">
                        @forelse($events as $ev)
                            @php
                                $sevClass = match ($ev->severity) {
                                    'critical' => 'bg-rose-600 text-white',
                                    'high' => 'bg-rose-50 dark:bg-rose-950/60 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800',
                                    'medium' => 'bg-amber-50 dark:bg-amber-950/60 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-800',
                                    'low' => 'bg-sky-50 dark:bg-sky-950/60 text-sky-700 dark:text-sky-300 border border-sky-200 dark:border-sky-800',
                                    default => 'bg-slate-100 dark:bg-slate-700 text-slate-600 dark:text-slate-300',
                                };
                            @endphp
                            <tr class="hover:bg-slate-50/70 dark:hover:bg-slate-700/40">
                                <td class="px-5 py-3.5 whitespace-nowrap text-slate-500 dark:text-slate-400">
                                    <div class="font-semibold text-slate-700 dark:text-slate-200">{{ $ev->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i:s') }}</div>
                                    <div class="text-[10px] font-mono text-slate-400">{{ $ev->request_id ? substr($ev->request_id, 0, 8) : '-' }}</div>
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <span class="inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase {{ $sevClass }}">
                                        {{ $ev->severity }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="font-mono font-bold text-slate-800 dark:text-slate-100">{{ $ev->event_type }}</div>
                                    @if($ev->soar_action)
                                        <span class="inline-block mt-1 text-[10px] font-semibold px-2 py-0.5 rounded bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300">
                                            SOAR: {{ $ev->soar_action }}
                                        </span>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <div class="font-semibold text-slate-800 dark:text-slate-200">{{ $ev->user->name ?? 'Guest / Unknown' }}</div>
                                    <div class="text-[11px] font-mono text-slate-400">{{ $ev->ip_address ?? '-' }} &bull; {{ $ev->method }} {{ $ev->path }}</div>
                                </td>
                                <td class="px-5 py-3.5 text-slate-700 dark:text-slate-300 max-w-md">
                                    {{ $ev->summary }}
                                </td>
                                <td class="px-5 py-3.5 text-center whitespace-nowrap">
                                    @if($ev->resolved_at)
                                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-600 dark:text-emerald-400">
                                            <i class="fa-solid fa-check-double"></i> Selesai
                                        </span>
                                    @elseif(Auth::user()->isLevel1() && in_array($ev->severity, ['medium', 'high', 'critical']))
                                        <form method="POST" action="{{ route('admin.security.resolve', $ev->id) }}">
                                            @csrf
                                            <button type="submit" class="px-3 py-1 bg-sky-600 hover:bg-sky-700 text-white rounded-lg text-[11px] font-semibold cursor-pointer">
                                                Tandai Selesai
                                            </button>
                                        </form>
                                    @else
                                        <span class="text-[11px] text-slate-400">Tercatat</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-10 text-center text-slate-400">Belum ada event keamanan yang sesuai filter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($events->hasPages())
                <div class="p-4 border-t border-slate-100 dark:border-slate-700">{{ $events->links() }}</div>
            @endif
        </div>
    @else
        {{-- TABEL AUDIT LOGS MODEL --}}
        <div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-100 dark:border-slate-700/80 shadow-xs overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-slate-50 dark:bg-slate-900/60 text-slate-400 text-xs font-bold uppercase tracking-wider border-b border-slate-100 dark:border-slate-700">
                            <th class="px-5 py-3.5">Waktu</th>
                            <th class="px-5 py-3.5">Pengubah</th>
                            <th class="px-5 py-3.5">Objek Model</th>
                            <th class="px-5 py-3.5">Aksi</th>
                            <th class="px-5 py-3.5">IP Address</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700/60 text-xs">
                        @forelse($auditLogs as $log)
                            <tr class="hover:bg-slate-50/70 dark:hover:bg-slate-700/40">
                                <td class="px-5 py-3.5 whitespace-nowrap text-slate-500 dark:text-slate-400">
                                    {{ $log->created_at?->timezone('Asia/Jakarta')->format('d M Y H:i:s') }}
                                </td>
                                <td class="px-5 py-3.5 font-semibold text-slate-800 dark:text-slate-200">
                                    {{ $log->user->name ?? 'Sistem / CLI' }}
                                </td>
                                <td class="px-5 py-3.5 font-mono text-slate-700 dark:text-slate-300">
                                    {{ class_basename($log->auditable_type) }} #{{ $log->auditable_id }}
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-700 font-bold uppercase text-[10px]">
                                        {{ $log->event }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-slate-400">{{ $log->ip_address ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-5 py-10 text-center text-slate-400">Belum ada catatan audit trail model.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($auditLogs->hasPages())
                <div class="p-4 border-t border-slate-100 dark:border-slate-700">{{ $auditLogs->links() }}</div>
            @endif
        </div>
    @endif
</div>
@endsection
