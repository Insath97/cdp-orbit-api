<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateLeadRequest;
use App\Http\Requests\UpdateLeadRequest;
use App\Http\Requests\ChangeLeadStatusRequest;
use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Traits\ActivityLogTrait;
use App\Models\LeadStage;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;

class LeadController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Lead Index', ['only' => ['index', 'show', 'getMetrics']]),
            new Middleware('permission:Lead Create', ['only' => ['store']]),
            new Middleware('permission:Lead Update', ['only' => ['update']]),
            new Middleware('permission:Lead Delete', ['only' => ['destroy']]),
            new Middleware('permission:Lead Change Status', ['only' => ['changeStatus']]),
            new Middleware('permission:Lead Export', ['only' => ['exportByEmployee']]),
        ];
    }

    /**
     * Scope query helper to check if a user is allowed to access/modify a specific lead.
     */
    private function checkLeadAccess(Lead $lead): bool
    {
        $user = auth('api')->user();

        // If staff, strict ownership check (can only access their own leads)
        if ($user->user_type === 'staff') {
            return $lead->created_by === $user->id;
        }

        // Super Admin or Lead View All/Index bypasses all scoping
        if ($user->hasRole('Super Admin') || $user->hasPermissionTo('Lead Index') || $user->hasPermissionTo('Lead View All')) {
            return true;
        }

        // Otherwise, user must own the lead or the lead creator must be one of their descendants
        if ($lead->created_by === $user->id) {
            return true;
        }

        $descendantIds = $user->getAllDescendantIds();
        return in_array($lead->created_by, $descendantIds);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $user = auth('api')->user();

            $query = Lead::with(['status', 'group', 'creator', 'updater']);

            // Scoping based on user type and permissions
            if ($user->user_type === 'staff') {
                $query->where('created_by', $user->id);
            } elseif (!$user->hasRole('Super Admin') && !$user->hasPermissionTo('Lead View All')) {
                $descendantIds = $user->getAllDescendantIds();
                $allowedUserIds = array_merge([$user->id], $descendantIds);
                $query->whereIn('created_by', $allowedUserIds);
            }

            // Optional search filter
            if ($request->has('search') && $request->search != '') {
                $query->search($request->search);
            }

            // Optional filters
            if ($request->has('status_id')) {
                $query->where('status_id', $request->status_id);
            }

            if ($request->has('group_id')) {
                $query->where('group_id', $request->group_id);
            }

            $leads = $query->orderBy('created_at', 'desc')->paginate($perPage);

            $this->logActivity('INDEX', 'Lead', 'Retrieved leads list', [
                'search' => $request->get('search'),
                'status_id' => $request->get('status_id'),
                'group_id' => $request->get('group_id'),
                'page' => $request->get('page', 1),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Leads retrieved successfully',
                'data' => $leads,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve leads',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Get lead metrics grouped by Stage and Status.
     */
    public function getMetrics(Request $request)
    {
        try {
            $user = auth('api')->user();
            $query = Lead::query();

            // Scope leads based on user type for metrics
            if ($user->user_type === 'staff') {
                // Only count leads of subordinates/children
                $descendantIds = $user->getAllDescendantIds();
                $query->whereIn('created_by', $descendantIds);
            } elseif (!$user->hasRole('Super Admin') && !$user->hasPermissionTo('Lead View All')) {
                $descendantIds = $user->getAllDescendantIds();
                $allowedUserIds = array_merge([$user->id], $descendantIds);
                $query->whereIn('created_by', $allowedUserIds);
            }

            // Get counts grouped by status_id
            $leadCounts = $query->select('status_id', DB::raw('count(*) as count'))
                ->groupBy('status_id')
                ->pluck('count', 'status_id');

            // Load active lead stages with ordered active statuses
            $stages = LeadStage::active()
                ->ordered()
                ->with(['statuses' => function ($q) {
                    $q->active()->ordered();
                }])
                ->get();

            // Map metrics onto stages and statuses structure
            $stagesWithMetrics = $stages->map(function ($stage) use ($leadCounts) {
                $stageCount = 0;
                $statusesWithCount = $stage->statuses->map(function ($status) use ($leadCounts, &$stageCount) {
                    $count = $leadCounts->get($status->id, 0);
                    $stageCount += $count;
                    
                    return [
                        'id' => $status->id,
                        'name' => $status->name,
                        'color_code' => $status->color_code,
                        'sort_order' => $status->sort_order,
                        'is_need_sms' => $status->is_need_sms,
                        'lead_count' => $count
                    ];
                });

                return [
                    'id' => $stage->id,
                    'name' => $stage->name,
                    'sort_order' => $stage->sort_order,
                    'lead_count' => $stageCount,
                    'statuses' => $statusesWithCount
                ];
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Lead metrics retrieved successfully',
                'data' => $stagesWithMetrics
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve lead metrics',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(CreateLeadRequest $request)
    {
        DB::beginTransaction();
        try {
            $user = auth('api')->user();
            $data = $request->validated();

            // Automatically resolve group_id from user's employee branch
            $groupId = $user->employee?->branch?->group_id;

            // Prepare creation data
            $data['group_id'] = $groupId;
            $data['created_by'] = $user->id;

            // Create lead
            $lead = Lead::create($data);

            // Log initial status history
            LeadStatusHistory::create([
                'lead_id' => $lead->id,
                'old_status_id' => null,
                'new_status_id' => $lead->status_id,
                'changed_by' => $user->id,
                'reason' => $data['reason'] ?? 'Lead created',
            ]);

            DB::commit();

            $this->logActivity('CREATE', 'Lead', "Created lead: {$lead->name}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Lead created successfully',
                'data' => $lead->load(['status', 'group', 'creator', 'statusHistories.oldStatus', 'statusHistories.newStatus', 'statusHistories.changer']),
            ], 201);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create lead',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $lead = Lead::with(['status', 'group', 'creator', 'updater', 'statusHistories.oldStatus', 'statusHistories.newStatus', 'statusHistories.changer'])->find($id);

            if (!$lead) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->checkLeadAccess($lead)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access to this lead',
                ], 403);
            }

            $this->logActivity('SHOW', 'Lead', "Viewed lead details for: {$lead->name}", ['lead_id' => $lead->id]);

            return response()->json([
                'status' => 'success',
                'message' => 'Lead retrieved successfully',
                'data' => $lead,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve lead',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateLeadRequest $request, string $id)
    {
        try {
            $lead = Lead::find($id);

            if (!$lead) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->checkLeadAccess($lead)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized update attempt on this lead',
                ], 403);
            }

            $data = $request->validated();
            $data['updated_by'] = auth('api')->id();

            $lead->update($data);

            $this->logActivity('UPDATE', 'Lead', "Updated lead: {$lead->name}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Lead updated successfully',
                'data' => $lead->load(['status', 'group', 'creator', 'updater']),
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update lead',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        try {
            $lead = Lead::find($id);

            if (!$lead) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->checkLeadAccess($lead)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized delete attempt on this lead',
                ], 403);
            }

            $leadName = $lead->name;
            $lead->delete();

            $this->logActivity('DELETE', 'Lead', "Deleted lead: {$leadName}");

            return response()->json([
                'status' => 'success',
                'message' => 'Lead deleted successfully',
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete lead',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Dedicated method to change a lead's status.
     */
    public function changeStatus(ChangeLeadStatusRequest $request, string $id)
    {
        DB::beginTransaction();
        try {
            $lead = Lead::find($id);

            if (!$lead) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->checkLeadAccess($lead)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized status update attempt on this lead',
                ], 403);
            }

            $data = $request->validated();
            $newStatusId = $data['status_id'];
            $oldStatusId = $lead->status_id;

            // Optional: check if status actually changed
            if ($newStatusId == $oldStatusId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The lead is already in this status.',
                ], 422);
            }

            // Update lead status
            $lead->update([
                'status_id' => $newStatusId,
                'updated_by' => auth('api')->id(),
            ]);

            // Create status history log
            LeadStatusHistory::create([
                'lead_id' => $lead->id,
                'old_status_id' => $oldStatusId,
                'new_status_id' => $newStatusId,
                'changed_by' => auth('api')->id(),
                'reason' => $data['reason'],
            ]);

            DB::commit();

            // Trigger status change SMS if needed
            $newStatus = \App\Models\Status::find($newStatusId);
            if ($newStatus && $newStatus->is_need_sms) {
                try {
                    $smsService = app(\App\Services\SmsService::class);
                    $smsService->sendStatusChangeSms($lead, $newStatus, $data['reason'] ?? '');
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Failed to send Lead Status change SMS: " . $e->getMessage());
                }
            }

            $this->logActivity('STATUS_CHANGE', 'Lead', "Changed lead status: {$lead->name} from status ID {$oldStatusId} to {$newStatusId}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Lead status updated successfully',
                'data' => $lead->load(['status', 'group', 'creator', 'updater', 'statusHistories.oldStatus', 'statusHistories.newStatus', 'statusHistories.changer']),
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to change lead status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Export leads by employee search (staff code, RT code / NIC, name) or export ALL leads for ALL employees if no search is provided.
     */
    public function exportByEmployee(Request $request)
    {
        try {
            $user = auth('api')->user();

            $search = $request->get('employee_search') ?? $request->get('search') ?? $request->get('employee_code') ?? $request->get('id_number');
            $employeeId = $request->get('employee_id');
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');
            $format = strtolower($request->get('format', 'csv'));

            $leadQuery = Lead::with([
                'status:id,name,color_code',
                'group:id,name',
                'creator:id,name,username,email,employee_id',
                'creator.employee:id,f_name,l_name,employee_code,id_number,branch_id',
                'creator.employee.branch:id,name',
            ]);

            $searchedEmployees = collect();

            // If a specific employee search or ID is provided, filter by employee(s)
            if ($search || $employeeId) {
                $employeeQuery = \App\Models\Employee::query();

                if ($employeeId) {
                    $employeeQuery->where('id', $employeeId);
                } else {
                    $employeeQuery->where(function (Builder $q) use ($search) {
                        $q->where('employee_code', $search)
                          ->orWhere('id_number', $search)
                          ->orWhere('full_name', 'like', "%{$search}%")
                          ->orWhere('f_name', 'like', "%{$search}%")
                          ->orWhere('l_name', 'like', "%{$search}%")
                          ->orWhere('email', $search)
                          ->orWhereHas('user', function ($uq) use ($search) {
                              $uq->where('username', $search)
                                ->orWhere('email', $search)
                                ->orWhere('name', 'like', "%{$search}%");
                          });
                    });
                }

                $searchedEmployees = $employeeQuery->with(['user', 'branch', 'department', 'designation'])->get();

                if ($searchedEmployees->isEmpty()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "No employee found matching search: '{$search}'",
                    ], 404);
                }

                $userIds = $searchedEmployees->map(function ($emp) {
                    return $emp->user?->id;
                })->filter()->toArray();

                if (empty($userIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'The searched employee does not have an active user account associated with them.',
                    ], 404);
                }

                $leadQuery->whereIn('created_by', $userIds);
            }

            // Staff hierarchy scoping (if staff user without Lead View All / Super Admin)
            if ($user->user_type === 'staff' && ! $user->hasRole('Super Admin') && ! $user->hasPermissionTo('Lead View All')) {
                $allowedIds = array_merge([$user->id], $user->getAllDescendantIds());
                $leadQuery->whereIn('created_by', $allowedIds);
            }

            // Date range filtering
            if ($startDate) {
                $leadQuery->where('created_at', '>=', \Carbon\Carbon::parse($startDate)->startOfDay());
            }

            if ($endDate) {
                $leadQuery->where('created_at', '<=', \Carbon\Carbon::parse($endDate)->endOfDay());
            }

            $leads = $leadQuery->orderBy('created_at', 'desc')->get();

            // Calculate per-employee breakdown summary
            $employeeSummary = $leads->groupBy(function ($lead) {
                return $lead->creator?->employee?->employee_code ?? ('USER_'.$lead->created_by);
            })->map(function ($employeeLeads, $code) {
                $firstLead = $employeeLeads->first();
                $creatorEmp = $firstLead->creator?->employee;

                return [
                    'employee_code' => $creatorEmp?->employee_code ?? $code,
                    'employee_name' => $creatorEmp ? trim($creatorEmp->f_name.' '.$creatorEmp->l_name) : ($firstLead->creator?->name ?? 'Unknown'),
                    'id_number' => $creatorEmp?->id_number ?? 'N/A',
                    'branch' => $creatorEmp?->branch?->name ?? 'N/A',
                    'leads_count' => $employeeLeads->count(),
                ];
            })->values();

            $logSearchContext = $search ? "for employee search '{$search}'" : "for all employees";
            $this->logActivity('EXPORT', 'Lead', "Exported {$leads->count()} leads {$logSearchContext}", [
                'employee_search' => $search ?? 'ALL',
                'start_date' => $startDate,
                'end_date' => $endDate,
                'leads_count' => $leads->count(),
                'employees_count' => $employeeSummary->count(),
                'format' => $format,
            ]);

            if ($format === 'json') {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Leads exported successfully',
                    'data' => [
                        'filter' => [
                            'employee_search' => $search ?? 'ALL',
                            'start_date' => $startDate,
                            'end_date' => $endDate,
                        ],
                        'total_leads_count' => $leads->count(),
                        'total_employees_count' => $employeeSummary->count(),
                        'employee_summary' => $employeeSummary,
                        'leads' => $leads,
                    ],
                ], 200);
            }

            // Return Streamed CSV Download
            $slug = $search ? preg_replace('/[^A-Za-z0-9_-]/', '', $search) : 'all_employees';
            $csvFileName = "leads_export_{$slug}_".now()->format('Ymd_His').'.csv';

            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename=\"{$csvFileName}\"",
                'Pragma' => 'no-cache',
                'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
                'Expires' => '0',
            ];

            $callback = function () use ($leads) {
                $file = fopen('php://output', 'w');
                // UTF-8 BOM for Excel
                fputs($file, "\xEF\xBB\xBF");

                // CSV Headers
                fputcsv($file, [
                    'Lead ID',
                    'Lead Name',
                    'Phone',
                    'Email',
                    'Status',
                    'Group/Branch',
                    'Employee Name',
                    'Employee Code',
                    'RT Code / NIC',
                    'Employee Branch',
                    'Created At',
                ]);

                foreach ($leads as $lead) {
                    $creatorEmp = $lead->creator?->employee;
                    fputcsv($file, [
                        $lead->id,
                        $lead->name ?? '',
                        $lead->phone ?? '',
                        $lead->email ?? '',
                        $lead->status?->name ?? '',
                        $lead->group?->name ?? '',
                        $creatorEmp ? trim($creatorEmp->f_name.' '.$creatorEmp->l_name) : ($lead->creator?->name ?? ''),
                        $creatorEmp?->employee_code ?? '',
                        $creatorEmp?->id_number ?? '',
                        $creatorEmp?->branch?->name ?? '',
                        $lead->created_at ? $lead->created_at->format('Y-m-d H:i:s') : '',
                    ]);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to export leads',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
