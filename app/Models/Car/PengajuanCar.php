<?php

namespace App\Models\Car;

use App\Models\User\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PengajuanCar extends Model
{
    use HasFactory, Auditable;

    protected $table = 'procurements';

    protected $fillable = [
        'tipe',
        'user_id',
        'nomor_car',
        'tanggal_pengajuan',
        'alasan_pembelian',
        'note_explanation',
        'receiving_account',
        'total_approval_levels',
        'status_tahap_1',
        'approver_tahap_1_id',
        'status_tahap_2',
        'approver_tahap_2_id',
        'status_akhir',
        'catatan_penolakan',
        'last_notified_at',
    ];

    protected $casts = [
        'last_notified_at'  => 'datetime',
        'tanggal_pengajuan' => 'date',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('is_car', function (Builder $builder) {
            $builder->where('tipe', 'CAR');
        });

        static::creating(function ($model) {
            $model->tipe = 'CAR';
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approverTahap1(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_tahap_1_id');
    }

    public function approverTahap2(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_tahap_2_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(PengajuanCarDetail::class, 'procurement_id');
    }
}
