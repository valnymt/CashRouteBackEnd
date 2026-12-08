<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Audit entry in the shape the portal expects (src/types/index.ts → AuditLog). */
class AuditLogResource extends JsonResource
{
    /** DB action string → portal event label. */
    private const EVENT = [
        'create'       => 'Create',
        'edit'         => 'Edit',
        'approve'      => 'Approve',
        'reject'       => 'Reject',
        'assign'       => 'Assign',
        'cancel'       => 'Cancel',
        'in_transit'   => 'In Transit',
        'completed'    => 'Completed',
        'delivered'    => 'Completed',
        'accept'       => 'Team accepted',
        'reassign'     => 'Reassign',
        'arrival.pickup' => 'Pickup arrival',
        'arrival.dropoff' => 'Drop-off arrival',
        'otp.verified' => 'In Transit',
    ];

    public static function coordinates(?float $lat, ?float $lng): ?string
    {
        return $lat !== null && $lng !== null ? "$lat, $lng" : null;
    }

    public function toArray(Request $request): array
    {
        return [
            'id'        => 'A-' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT),
            'at'        => $this->created_at?->format('Y-m-d\TH:i:s.vP'),
            'event'     => self::EVENT[$this->action] ?? ucfirst(str_replace('.', ' ', $this->action)),
            'requestId' => $this->cashRequest?->reference ?? '',
            'userId'    => $this->user?->employee_id ?? '',
            'actor'     => $this->user?->name,
            'source'    => $this->source === 'mobile' ? 'Mobile app' : 'Web portal',
            'gps'       => self::coordinates($this->lat, $this->lng),
        ];
    }
}
