<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TripResource;
use App\Models\CashRequest;
use App\Models\Trip;
use App\Models\Branch;
use Illuminate\Http\Request;

/** Trip history + aggregate numbers used by the Reports page. */
class ReportController extends Controller
{
    /** GET /api/trips — Trip History: only finished runs with a real start→end to measure. */
    // public function trips(Request $request)
    // {
    //     $request->attributes->set(
    //         'hqBranch',
    //         Branch::where('is_hq', true)->firstOrFail()
    //     );
    //     $q = Trip::with(['cashRequest.branch', 'team'])
    //         ->whereNotNull('completed_at')
    //         ->orderByDesc('created_at');

    //     if ($request->filled('status')) {
    //         $q->where('status', $request->status);
    //     }
    //     if ($request->filled('team_id')) {
    //         $q->where('team_id', $request->team_id);
    //     }
    //     if ($request->filled('date_from')) {
    //         $q->whereDate('created_at', '>=', $request->date_from);
    //     }
    //     if ($request->filled('date_to')) {
    //         $q->whereDate('created_at', '<=', $request->date_to);
    //     }
    //     if ($request->filled('branch_id')) {
    //         $q->whereHas('cashRequest', fn ($cr) => $cr->where('branch_id', $request->branch_id));
    //     }

    //     return TripResource::collection($q->get());
    // }

/** GET /api/trips — Trip History */
public function trips(Request $request)
{
    $request->attributes->set(
        'hqBranch',
        Branch::where('is_hq', true)->firstOrFail()
    );

    $user = $request->user();

    $q = Trip::with(['cashRequest.branch', 'cashRequest.verifiedHandoverOtps', 'team'])
        ->orderByDesc('created_at');

    if ($user->is_delivery_member) {
        $team = $user->teams()->first();

        if (!$team) {
            return TripResource::collection(collect());
        }

        $q->where('team_id', $team->id);

        if ($request->boolean('include_cancelled')) {
            $q->where(function ($query) {
                $query->whereNotNull('completed_at')
                    ->orWhere('status', 'cancelled');
            });
        } else {
            $q->whereNotNull('completed_at');
        }
    } else {
        $q->whereNotNull('completed_at');
        if ($user->role?->name !== 'Super Admin' && !$user->branch?->is_hq) {
            abort_if(!$user->branch_id, 403, 'Your account has no assigned branch.');
            $q->whereHas('cashRequest', fn ($query) => $query->where('branch_id', $user->branch_id));
        }
    }

    if ($request->filled('status')) {
        $q->where('status', $request->status);
    }

    if (!$user->is_delivery_member && $request->filled('team_id')) {
        $q->where('team_id', $request->team_id);
    }

    if ($request->filled('date_from')) {
        $q->whereDate('created_at', '>=', $request->date_from);
    }

    if ($request->filled('date_to')) {
        $q->whereDate('created_at', '<=', $request->date_to);
    }

    if ($request->filled('branch_id')) {
        $q->whereHas('cashRequest', fn ($cr) =>
            $cr->where('branch_id', $request->branch_id)
        );
    }

    return TripResource::collection($q->get());
}

/** GET /api/trips/live — active trips for Admin Portal live monitoring. */
/** GET /api/trips/live — branch-scoped live monitoring. */
public function liveTrips(Request $request)
{
    $user = $request->user();

    // Mobile delivery users cannot access portal monitoring.
    abort_if(
        $user->is_delivery_member,
        403,
        'This endpoint is for Admin Portal users.'
    );

    $request->attributes->set(
        'hqBranch',
        Branch::where('is_hq', true)->firstOrFail()
    );

    $query = Trip::with([
        'cashRequest.branch',
        'team',
    ])
        ->whereIn('status', ['assigned', 'in_transit']);

    $isGlobal = $user->role?->name === 'Super Admin'
        || $user->branch?->is_hq;

    if (!$isGlobal) {
        abort_if(!$user->branch_id, 403, 'Your account has no assigned branch.');

        $query->whereHas('cashRequest', function ($q) use ($user) {
            $q->where('branch_id', $user->branch_id);
        });
    }

    $trips = $query
        ->orderByDesc('last_ping_at')
        ->get();

    return TripResource::collection($trips);
}

/** GET /api/trips/{reference} — detail by request reference. */
public function showTrip(string $reference)
{
    request()->attributes->set(
        'hqBranch',
        Branch::where('is_hq', true)->firstOrFail()
    );

    $trip = Trip::with([
        'cashRequest.branch',
        'cashRequest.verifiedHandoverOtps',
        'team',
        'locations',
    ])
        ->whereHas('cashRequest', fn ($cr) =>
            $cr->where('reference', $reference)
        )
        ->firstOrFail();

    $user = request()->user();

    // Delivery team members can only access their assigned trips.
    abort_if(
        $user->is_delivery_member && !$trip->hasDeliveryMember($user),
        403,
        'You are not authorized to view this trip.'
    );

    // Super Admin and HQ staff can access all branches.
    $isGlobal = $user->role?->name === 'Super Admin'
        || $user->branch?->is_hq;

    // Other portal users can only access their own branch.
    if (!$user->is_delivery_member && !$isGlobal) {
        abort_if(
            !$user->branch_id,
            403,
            'Your account has no assigned branch.'
        );

        abort_unless(
            (int) $trip->cashRequest->branch_id === (int) $user->branch_id,
            403,
            'You are not authorized to view this trip.'
        );
    }

    // Preserve existing Admin Portal detail information.
    if (!$user->is_delivery_member) {
        $trip->load('assignedBy');

        $trip->cashRequest->load([
            'creator',
            'approver',
            'canceller',
            'auditLogs' => fn ($query) => $query
                ->whereIn('action', [
                    'assign',
                    'reassign',
                    'accept',
                    'arrival.pickup',
                    'arrival.dropoff',
                ])
                ->orderBy('id')
                ->with('user'),

            'verifiedHandoverOtps.attemptLogs' => fn ($query) =>
                $query
                    ->where('is_success', true)
                    ->orderByDesc('attempted_at')
                    ->orderByDesc('id')
                    ->with('user'),
        ]);
    }

    // Preserve existing handover proof authorization.
    if ($trip->canViewHandoverProof($user)) {
        $trip->cashRequest->load([
            'handoverProofs' => fn ($query) =>
                $query
                    ->where('stage', 'dropoff')
                    ->latest('id')
                    ->limit(1)
                    ->with(
                        $user->is_delivery_member
                            ? ['photos']
                            : ['photos', 'submittedBy']
                    ),
        ]);
    }

    return new TripResource($trip);
}


    /** GET /api/reports/summary — totals and status breakdown. */
    public function summary(Request $request)
    {
        $q = CashRequest::query();

        if ($request->filled('date_from')) {
            $q->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $q->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('branch_id')) {
            $q->where('branch_id', $request->branch_id);
        }
        if ($request->filled('type')) {
            $q->where('type', $request->type);
        }

        return [
            'total'       => (clone $q)->count(),
            'totalAmount' => (float) (clone $q)->sum('amount'),
            'byStatus' => [
                'pending'   => (clone $q)->where('status', 'pending')->count(),
                'approved'  => (clone $q)->where('status', 'approved')->count(),
                'rejected'  => (clone $q)->where('status', 'rejected')->count(),
                'assigned'  => (clone $q)->where('status', 'assigned')->count(),
                'inTransit' => (clone $q)->where('status', 'in_transit')->count(),
                'completed' => (clone $q)->where('status', 'completed')->count(),
                'cancelled' => (clone $q)->where('status', 'cancelled')->count(),
            ],
        ];
    }
}
