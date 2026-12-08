<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\HandoverProof;
use App\Models\OtpAttempt;
use Illuminate\Http\Request;

/** AP-09 Audit Trail: read-only list of every action, newest first. */
class AuditLogController extends Controller
{
    /** GET /api/audit-logs */
    public function index(Request $request)
    {
        abort_unless(
            $request->user()->hasPermission('audit.view'),
            403,
            'You are not allowed to view the audit trail.'
        );

        $limit = 1000;
        $actions = AuditLog::with(['user', 'cashRequest'])->latest('created_at')->latest('id')
            ->limit($limit)->get()
            ->map(fn ($log) => (new AuditLogResource($log))->resolve($request));

        // These records are already written during verification and completion.
        // Read them here to include older deliveries without inventing audit data.
        $verifications = OtpAttempt::with(['otp.cashRequest', 'user'])
            ->where('is_success', true)->latest('attempted_at')->latest('id')->limit($limit)->get()
            ->map(fn ($attempt) => [
                'id' => 'OTP-'.$attempt->id,
                'at' => $attempt->attempted_at->toIso8601String(),
                'event' => $attempt->otp->stage === 'pickup' ? 'Pickup OTP verified' : 'Drop-off OTP verified',
                'requestId' => $attempt->otp->cashRequest->reference,
                'userId' => $attempt->user?->employee_id ?? '',
                'actor' => $attempt->user?->name,
                'source' => 'Mobile app',
                'gps' => AuditLogResource::coordinates($attempt->lat, $attempt->lng),
            ]);

        $deliveries = HandoverProof::with(['cashRequest', 'submittedBy'])
            ->where('stage', 'dropoff')->whereNotNull('submitted_at')
            ->latest('submitted_at')->latest('id')->limit($limit)->get()
            ->map(fn ($proof) => [
                'id' => 'POD-'.$proof->id,
                'at' => $proof->submitted_at->toIso8601String(),
                'event' => 'Proof of delivery submitted',
                'requestId' => $proof->cashRequest->reference,
                'userId' => $proof->submittedBy?->employee_id ?? '',
                'actor' => $proof->submittedBy?->name,
                'source' => 'Mobile app',
                'gps' => AuditLogResource::coordinates($proof->lat, $proof->lng),
            ]);

        return response()->json(['data' => $actions->concat($verifications)->concat($deliveries)
            ->sortByDesc(fn ($event) => strtotime($event['at']))->take($limit)->values()]);
    }
}
