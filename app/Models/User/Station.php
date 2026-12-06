<?php

namespace App\Models\User;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Station extends Model
{
    use Auditable;

    protected $table = 'stations';

    protected $fillable = [
        'name',
        'type',
        'kode_stasiun',
    ];

    public function supervisors(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'station_supervisor',
            'station_id',
            'supervisor_id'
        )->withTimestamps();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'station_id', 'id');
    }

    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'station_user',
            'station_id',
            'user_id'
        )->withTimestamps();
    }
}
