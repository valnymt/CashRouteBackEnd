<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One delivery run for a request. status: assigned | in_transit | completed | cancelled. Table: trips */
class Trip extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'current_lat' => 'float',
            'current_lng' => 'float',
            'last_ping_at' => 'datetime',
            'assigned_at' => 'datetime',
            'accepted_at' => 'datetime',
            'arrived_pickup_at' => 'datetime',
            'arrived_dropoff_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'is_on_time' => 'boolean',
        ];
    }

    public function cashRequest()
    {
        return $this->belongsTo(CashRequest::class);
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function canHandoverAt(string $stage): bool
    {
        if (!$this->accepted_at || !in_array($this->status, ['assigned', 'in_transit'], true)) {
            return false;
        }

        return $stage === 'pickup' ? $this->started_at === null : $this->started_at !== null;
    }

    public function hasDeliveryMember(User $user): bool
    {
        return $user->is_delivery_member && $user->teams()->whereKey($this->team_id)->exists();
    }

    public function canViewHandoverProof(User $user): bool
    {
        if ($user->is_delivery_member) {
            return $this->status === 'completed' && $this->hasDeliveryMember($user);
        }

        return $user->hasPermission('reports.view') && $user->canAccessBranch($this->cashRequest?->branch_id);
    }

    public function locations()
    {
        return $this->hasMany(TripLocation::class)->orderBy('recorded_at');
    }
}
