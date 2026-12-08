<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CashRequestResource;
use App\Models\Branch;
use App\Models\CashRequest;
use App\Models\Team;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\Audit;
use App\Support\CompletionWindow;
use App\Support\DeliveryNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Http\Resources\MobileAssignmentResource;

/**
 * Cash requests: list, show, create, edit, cancel, approve, reject, assign.
 * Business rules copied from src/services/mockApi.ts in the frontend.
 */
class CashRequestController extends Controller
{

/** GET /api/requests — branch-scoped request list. */
    public function index()
    {
        $user = auth()->user();

        $query = CashRequest::with([
            'branch',
            'creator',
            'trip',
            'auditLogs.user',
            'verifiedHandoverOtps.attemptLogs' => fn ($query) => $query
                ->where('is_success', true)->latest('attempted_at')->latest('id')->with('user'),
            'handoverProofs' => fn ($query) => $query->where('stage', 'dropoff')->latest('id')->limit(1)->with('submittedBy'),
        ]);

        $isGlobal = $user->role?->name === 'Super Admin'
            || $user->branch?->is_hq;

        if (!$isGlobal) {
            abort_if(
                !$user->branch_id,
                403,
                'Your account has no assigned branch.'
            );

            $query->where('branch_id', $user->branch_id);
        }

        return CashRequestResource::collection(
            $query->orderByDesc('id')->get()
        );
    }
  
/** GET /api/requests/{reference} — branch-scoped request detail. */
    public function show(string $reference)
    {
        $user = auth()->user();

        $r = $this->find($reference);

        // Super Admin and HQ staff can view requests from all branches.
        $isGlobal = $user->role?->name === 'Super Admin'
            || $user->branch?->is_hq;

        // Other portal users can only view requests from their own branch.
        if (!$isGlobal) {
            abort_if(
                !$user->branch_id,
                403,
                'Your account has no assigned branch.'
            );

            abort_unless(
                (int) $r->branch_id === (int) $user->branch_id,
                403,
                'You are not authorized to view this request.'
            );
        }

        return new CashRequestResource($r);
    }

    /** POST /api/requests — Makers only (Super Admin counts). */
    public function store(Request $request)
    {
        $me = $request->user();
        $this->ensureMaker($me);
        $data = $this->validated($request);
        $this->ensureBranch($me, Branch::where('code', $data['branchId'])->value('id'), 'create');

        $r = DB::transaction(function () use ($data, $me) {
            $r = CashRequest::create([
                'reference' => $this->nextReference(),
                'type' => strtolower($data['type']),
                'branch_id' => Branch::where('code', $data['branchId'])->value('id'),
                'amount' => $data['amount'],
                'currency' => $data['currency'] ?? 'MMK',
                'requested_date' => $data['date'],
                'complete_within' => CompletionWindow::toEnum($data['slot']),
                'due_at' => CompletionWindow::dueAt($data['date'], CompletionWindow::toEnum($data['slot'])),
                'remarks' => $data['remarks'] ?? null,
                'status' => 'pending',
                'created_by' => $me->id,
            ]);
            Audit::log('create', $r);

            // Ping every Checker (except the creator) that there's something to review.
            $this->notifyCheckers($r, $me, 'request.new', 'New request to review', "{$r->reference} needs your approval.");

            return $r;
        });

        return (new CashRequestResource($r->fresh(['branch', 'creator', 'trip', 'auditLogs.user'])))
            ->response()->setStatusCode(201);
    }

    /** PUT /api/requests/{reference} — the Maker who created it, while Pending. */
    public function update(Request $request, string $reference)
    {
        $r = $this->find($reference);
        $me = $request->user();
        abort_unless($r->created_by === $me->id, 403, 'You can only edit your own request.');
        abort_if($r->status !== 'pending', 409, "{$r->reference} is {$r->status} and can no longer be edited.");

        $data = $this->validated($request);
        $this->ensureBranch($me, Branch::where('code', $data['branchId'])->value('id'), 'create');
        $enum = CompletionWindow::toEnum($data['slot']);

        $r->update([
            'type' => strtolower($data['type']),
            'branch_id' => Branch::where('code', $data['branchId'])->value('id'),
            'amount' => $data['amount'],
            'currency' => $data['currency'] ?? $r->currency,
            'requested_date' => $data['date'],
            'complete_within' => $enum,
            'due_at' => CompletionWindow::dueAt($data['date'], $enum),
            'remarks' => $data['remarks'] ?? null,
        ]);
        Audit::log('edit', $r);

        return new CashRequestResource($r->fresh(['branch', 'creator', 'trip', 'auditLogs.user']));
    }

    /**
     * POST /api/requests/{reference}/cancel
     * Maker: withdraw own Pending request (reason optional).
     * Checker: cancel Approved or Assigned request (reason required, frees the team).
     */
    public function cancel(Request $request, string $reference)
    {
        $r = $this->find($reference);
        $me = $request->user();
        $byChecker = in_array($r->status, ['approved', 'assigned', 'reassigned', 'in_transit'], true);

        if ($byChecker) {
            abort_unless($me->hasPermission('requests.cancel_approved'), 403, 'Only Checkers can cancel an approved request.');
            $this->ensureBranch($me, $r->branch_id, 'cancel');
            $reason = trim((string) $request->input('reason'));
            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reason' => 'Enter why this approved request is being cancelled.',
                ]);
            }
        } else {
            abort_unless($r->created_by === $me->id, 403, 'You can only cancel your own request.');
            abort_if($r->status !== 'pending', 409, "{$r->reference} is {$r->status} and can no longer be cancelled.");
            $reason = trim((string) $request->input('reason'));
        }

        DB::transaction(function () use ($r, $me, $byChecker, $reason) {
            $r = CashRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            $cancellable = $byChecker ? ['approved', 'assigned', 'reassigned', 'in_transit'] : ['pending'];
            abort_unless(in_array($r->status, $cancellable, true), 409, 'This request can no longer be cancelled.');

            // Checker cancel frees the assigned team (and ends the trip, if any).
            if ($byChecker && $r->trip) {
                $assignedTeam = Team::with('members')->find($r->trip->team_id);
            
                // Notify every member of the assigned team.
                if ($assignedTeam) {
                    DeliveryNotifications::send($assignedTeam->members->modelKeys(), [
                        'cash_request_id' => $r->id,
                        'type' => 'request.cancelled',
                        'title' => "Delivery cancelled · {$r->reference}",
                        'body' => "{$r->reference} has been cancelled. You no longer need to deliver this request.",
                        'link' => null,
                    ]);
                }
            
                Trip::where('id', $r->trip->id)->update([
                    'status' => 'cancelled',
                ]);
                $assignedTeam?->releaseIfIdle();
            }

            $r->update([
                'status' => 'cancelled',
                'cancelled_by' => $me->id,
                'cancelled_by_role' => $byChecker ? 'checker' : 'maker',
                'cancelled_at' => now(),
                'cancel_reason' => $reason ?: null,
            ]);

            Audit::log('cancel', $r, array_filter([
                'by' => $byChecker ? 'checker' : 'maker',
                'reason' => $reason ?: null,
            ]));

            // When the Checker cancels an approved/assigned request the Maker
            // needs to know their trip went away.
            if ($byChecker) {
                $this->notifyMaker(
                    $r,
                    'request.cancelled',
                    'Request cancelled by Checker',
                    "{$r->reference} was cancelled" . ($reason ? " — {$reason}" : '.'),
                );
            }
        });

        return new CashRequestResource($r->fresh(['branch', 'creator', 'trip', 'auditLogs.user']));
    }

    /** POST /api/requests/{reference}/approve — Checker, not own, Pending only. */
    public function approve(Request $request, string $reference)
    {
        $r = $this->find($reference);
        $me = $request->user();
        $this->ensureChecker($me);
        $this->ensureNotOwn($r, $me, 'approve');
        $this->ensureBranch($me, $r->branch_id, 'approve');
        abort_if($r->status !== 'pending', 409, "{$r->reference} is already {$r->status}.");

        $r->update(['status' => 'approved', 'approved_by' => $me->id, 'approved_at' => now()]);
        Audit::log('approve', $r);
        $this->notifyMaker($r, 'request.approved', 'Request approved', "{$r->reference} was approved by {$me->name}.");

        return new CashRequestResource($r->fresh(['branch', 'creator', 'trip', 'auditLogs.user']));
    }

    /** POST /api/requests/{reference}/reject — reason required. */
    public function reject(Request $request, string $reference)
    {
        $r = $this->find($reference);
        $me = $request->user();
        $this->ensureChecker($me);
        $this->ensureNotOwn($r, $me, 'reject');
        $this->ensureBranch($me, $r->branch_id, 'reject');
        abort_if($r->status !== 'pending', 409, "{$r->reference} is already {$r->status}.");

        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Required — submission is blocked until a reason is entered.',
            ]);
        }

        $r->update([
            'status' => 'rejected',
            'rejected_by' => $me->id,
            'rejected_at' => now(),
            'reject_reason' => $reason,
        ]);
        Audit::log('reject', $r, ['reason' => $reason]);
        $this->notifyMaker($r, 'request.rejected', 'Request rejected', "{$r->reference} was rejected — {$reason}");

        return new CashRequestResource($r->fresh(['branch', 'creator', 'trip', 'auditLogs.user']));
    }

    /**
     * POST /api/requests/{reference}/assign  { team_id }
     * Checker only. First-time assign on an Approved request, OR reassign on
     * an Assigned request whose driver hasn't accepted the push yet.
     */
    public function assign(Request $request, string $reference)
    {
        $r = $this->find($reference);
        $me = $request->user();
        abort_unless($me->hasPermission('requests.assign'), 403, 'You are not allowed to assign teams.');
        $this->ensureBranch($me, $r->branch_id, 'assign');

        $reassigning = in_array($r->status, ['assigned', 'reassigned'], true);
        if (!in_array($r->status, ['approved', 'assigned', 'reassigned'], true)) { 
            abort(409, "{$r->reference} can't be assigned in state {$r->status}.");
        }
        // Can't reassign once the driver has accepted — the trip is already on the road.
        if ($reassigning && $r->trip?->accepted_at) {
            abort(409, "{$r->reference} has already been accepted by the delivery team. Cancel it instead.");
        }

        $data = $request->validate([
            'team_id' => ['required', Rule::exists('teams', 'id')],
        ]);
        $team = Team::findOrFail($data['team_id']);

        // Picking the same team is a no-op; call it out explicitly.
        if ($reassigning && $r->trip?->team_id === $team->id) {
            abort(409, "{$team->name} is already assigned to {$r->reference}.");
        }
        abort_if($team->status !== 'available', 409, "{$team->name} is on a trip.");
        abort_unless($team->is_confirmed, 409, "{$team->name} isn't confirmed yet. Confirm it in Delivery Teams first.");
        abort_unless($team->eligibleLeader()->exists(), 422, 'Select a custodian as this team’s leader before assigning a request.');
        // All members share one branch, so any member's branch is the team's.
        $teamBranch = $team->members()->value('users.branch_id');
        abort_unless($teamBranch !== null && (int) $teamBranch === (int) $r->branch_id, 422, "{$team->name} is not from {$r->branch->name}. Assign a team from the request's branch.");

        DB::transaction(function () use ($r, $team, $me) {
            $r = CashRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            $trip = $r->trip()->lockForUpdate()->first();
            $reassigning = in_array($r->status, ['assigned', 'reassigned'], true);
            abort_unless($r->status === 'approved' || ($reassigning && $trip && !$trip->accepted_at), 409,
                'This request is no longer available for assignment.');

            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            abort_if($team->status !== 'available', 409, 'This team is already on a trip.');
            abort_unless($team->is_confirmed && $team->eligibleLeader()->exists(), 422,
                'Confirm this team and select a custodian as its leader before assigning a request.');
            $team->load('members.role');
            abort_unless($team->members->isNotEmpty() && $team->members->every(
                fn ($member) => (int) $member->branch_id === (int) $r->branch_id
            ), 422, 'Assign a team from the same branch as the request.');

            $roster = [
                'team_id' => (int) $team->id,
                'team_name' => $team->name,
                'members' => $team->members->map(fn ($member) => [
                    'employee_id' => $member->employee_id,
                    'name' => $member->name,
                    'role' => $member->role?->name,
                    'is_leader' => (int) $member->id === (int) $team->leader_user_id,
                ])->values()->all(),
            ];

            if ($reassigning) {
                $oldTeam = Team::with('members')->find($trip->team_id);
                $oldTeamName = $oldTeam?->name ?? 'previous team';
                // Tell the previous team that the assignment has been removed.
                if ($oldTeam) {
                    DeliveryNotifications::send($oldTeam->members->modelKeys(), [
                        'cash_request_id' => $r->id,
                        'type' => 'team.assignment_removed',
                        'title' => "Assignment removed · {$r->reference}",
                        'body' => "{$r->reference} has been reassigned to another delivery team.",
                        'link' => null,
                    ]);
                    // Release the previously assigned team.
                    $oldTeam?->update(['status' => 'available']);
                }
                
                // Update the existing trip instead of creating a duplicate.
                $trip->update([
                    'team_id' => $team->id,
                    'assigned_by' => $me->id,
                    'status' => 'assigned',
                    'assigned_at' => now(),
                ]);
            
                $r->update([
                    'status' => 'reassigned',
                ]);
                // Mark the newly assigned team as occupied.
                $team->update(['status' => 'on_trip']);
                
                Audit::log('reassign', $r, [
                    'from' => $oldTeamName,
                    'to' => $team->name,
                    'roster' => $roster,
                ]);
            
                $this->notifyMaker(
                    $r,
                    'request.reassigned',
                    "{$team->name} assigned (reassigned)",
                    "{$r->reference} was reassigned from {$oldTeamName} to {$team->name}.",
                );
            } else {
                Trip::create([
                    'cash_request_id' => $r->id,
                    'team_id' => $team->id,
                    'assigned_by' => $me->id,
                    'status' => 'assigned',
                    'assigned_at' => now(),
                ]);
                $r->update(['status' => 'assigned']);
                $team->update(['status' => 'on_trip']);

                Audit::log('assign', $r, ['team' => $team->name, 'roster' => $roster]);
                $this->notifyMaker(
                    $r,
                    'request.assigned',
                    "{$team->name} assigned",
                    "{$team->name} picked up {$r->reference}.",
                );
            }

            // Ping every member of the newly-assigned team.
            DeliveryNotifications::send($team->members->modelKeys(), [
                'cash_request_id' => $r->id,
                'type' => $reassigning ? 'team.reassigned' : 'team.assigned',
                'title' => $reassigning ? "Delivery reassigned to your team · {$r->reference}" : "New delivery · {$r->reference}",
                'body' => "You've been assigned to {$r->reference}.",
                'link' => "/approvals/{$r->reference}",
            ]);
        });

        return new CashRequestResource($r->fresh(['branch', 'creator', 'trip', 'auditLogs.user']));
    }


    /** POST /api/requests/{reference}/accept — Delivery team accepts an assignment. */
    public function accept(Request $request, string $reference)
    {
        $me = $request->user();

        // Only delivery team members can accept assignments.
        abort_unless(
            $me->is_delivery_member,
            403,
            'Only delivery team members can accept assignments.'
        );

        $trip = DB::transaction(function () use ($me, $reference) {

            $r = CashRequest::where('reference', $reference)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                in_array($r->status, ['assigned', 'reassigned'], true),
                409,
                'This request is not available for acceptance.'
            );

            $trip = Trip::where('cash_request_id', $r->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $trip->accepted_at !== null,
                409,
                'This assignment has already been accepted.'
            );

            // Verify that the logged-in user belongs to the assigned team.
            $isTeamMember = DB::table('team_members')
                ->where('team_id', $trip->team_id)
                ->where('user_id', $me->id)
                ->exists();

            abort_unless(
                $isTeamMember,
                403,
                'You do not belong to the team assigned to this request.'
            );

            $team = Team::whereKey($trip->team_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $team->leader_user_id === (int) $me->id && $team->eligibleLeader()->exists(), 403,
                'Only the assigned team leader can accept this request.');

            $acceptedAt = now();
            $trip->update(['accepted_at' => $acceptedAt, 'status' => 'in_transit']);
            $r->update(['status' => 'in_transit']);
            Audit::log('accept', $r, ['leader' => $me->name, 'at' => $acceptedAt->toIso8601String()], 'mobile');
            $body = "{$me->name} accepted {$r->reference} for {$team->name}.";
            DeliveryNotifications::send($team->members()->where('users.id', '!=', $me->id)->pluck('users.id'), [
                'cash_request_id' => $r->id,
                'type' => 'team.accepted',
                'title' => "Assignment accepted · {$r->reference}",
                'body' => $body,
            ]);

            $this->notifyMaker($r, 'request.accepted', 'Delivery accepted', $body);
            if ($trip->assigned_by && (int) $trip->assigned_by !== (int) $r->created_by) {
                UserNotification::create([
                    'user_id' => $trip->assigned_by,
                    'cash_request_id' => $r->id,
                    'type' => 'request.accepted',
                    'title' => 'Delivery accepted',
                    'body' => $body,
                    'link' => "/approvals/{$r->reference}",
                ]);
            }

            return $trip->fresh();
        });

        return response()->json([
            'message' => 'Assignment accepted successfully.',
            'requestReference' => $reference,
            'trip' => [
                'id' => $trip->id,
                'status' => $trip->status,
                'accepted_at' => $trip->accepted_at?->toIso8601String(),
            ],
        ]);
    }


    /* ------------------------------------------------------------------ helpers */

    private function find(string $reference): CashRequest
    {
        return CashRequest::with(['branch', 'creator', 'trip', 'auditLogs.user'])
            ->where('reference', $reference)
            ->firstOrFail();
    }

    private function ensureMaker($user): void
    {
        abort_unless($user->hasPermission('requests.create'), 403, 'Only Makers can create requests.');
    }

    private function ensureChecker($user): void
    {
        abort_unless($user->hasPermission('requests.approve'), 403, 'Only Checkers can review requests.');
    }

    /** Branch Makers/Checkers only act on their own branch's requests; Super Admin and HQ staff act on all. */
    private function ensureBranch($user, ?int $branchId, string $what): void
    {
        $home = $user->role?->name === 'Super Admin' ? null : $user->branch;
        if ($home && ! $home->is_hq && (int) $home->id !== (int) $branchId) {
            abort(403, "You can only {$what} requests for your own branch ({$home->name}).");
        }
    }

    private function ensureNotOwn(CashRequest $r, $me, string $what): void
    {
        if ($r->created_by === $me->id) {
            abort(403, "Maker-Checker rule: you cannot {$what} a request you created.");
        }
    }

    /** Notify the Maker who created this request. No-op when creator was deleted. */
    private function notifyMaker(CashRequest $r, string $type, string $title, string $body): void
    {
        if (!$r->created_by) return;

        UserNotification::create([
            'user_id' => $r->created_by,
            'cash_request_id' => $r->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'link' => "/requests/{$r->reference}",
        ]);
    }

    /** Notify every user who can approve requests (minus `$except`, usually the author). */
    private function notifyCheckers(CashRequest $r, $except, string $type, string $title, string $body): void
    {
        $checkerIds = User::whereHas('role.permissions', fn ($q) => $q->where('code', 'requests.approve'))
            ->where('is_active', true)
            ->when($except, fn ($q) => $q->where('id', '!=', $except->id))
            ->pluck('id');

        foreach ($checkerIds as $uid) {
            UserNotification::create([
                'user_id' => $uid,
                'cash_request_id' => $r->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'link' => "/approvals/{$r->reference}",
            ]);
        }
    }

    
public function myAssignments()
{
    $user = auth()->user();

    // Only delivery-team members can view assignments.
    if (!$user || !$user->is_delivery_member) {
        return response()->json([
            'message' => 'Only delivery team members can view assignments.',
        ], 403);
    }

    // Find the HQ branch for deposit/withdrawal routing.
    $hq = Branch::where('is_hq', true)->first();

    if (!$hq) {
        return response()->json([
            'message' => 'HQ branch has not been configured.',
        ], 500);
    }

    // Return only requests assigned to teams this user belongs to.
    // Do not filter by the user's registered branch.
    $requests = \App\Models\CashRequest::query()
        ->with(['branch', 'trip.team.members.role', 'verifiedHandoverOtps'])
        ->whereIn('status', [
            'assigned',
            'reassigned',
            'in_transit',
        ])
        ->whereHas('trip', function ($tripQuery) use ($user) {
            $tripQuery
                ->whereIn('status', ['assigned', 'in_transit'])
                ->whereHas('team.members', function ($memberQuery) use ($user) {
                    $memberQuery->where('users.id', $user->id);
                });
        })
        ->orderByDesc('id')
        ->get();

    // Make HQ branch available to MobileAssignmentResource.
    $requests->each(function ($cashRequest) use ($hq) {
        $cashRequest->setRelation('hqBranch', $hq);
    });

    return MobileAssignmentResource::collection($requests);
}

    /** Next REQ-#### (reference is unique in the DB). */
    private function nextReference(): string
    {
        $max = CashRequest::pluck('reference')
            ->map(fn ($r) => (int) preg_replace('/\D/', '', $r))
            ->max() ?? 1000;

        return 'REQ-' . ($max + 1);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'type' => ['required', Rule::in(['Deposit', 'Withdrawal'])],
            'branchId' => ['required', Rule::exists('branches', 'code')],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'date' => ['required', 'date_format:Y-m-d'],
            'slot' => ['required', Rule::in(CompletionWindow::labels())],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
