<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\LeadStage;
use App\Models\SystemSetting;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('auth:api'),
            new Middleware('permission:Report Hierarchy', only: ['employeeHierarchy', 'employeeHierarchyTree']),
            new Middleware('permission:Report Points Achievement Matrix', only: ['pointsAchievementMatrix']),
        ];
    }

    /**
     * Display a report of employee hierarchy with total and stage-wise lead counts.
     */
    public function employeeHierarchy(Request $request): JsonResponse
    {
        try {
            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access',
                ], 401);
            }

            // Validate search and advanced filter options
            $request->validate([
                'start_date' => 'nullable|date_format:Y-m-d',
                'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
                'branch_id' => 'nullable|integer|exists:branches,id',
                'department_id' => 'nullable|integer|exists:departments,id',
                'designation_id' => 'nullable|integer|exists:designations,id',
                'province_id' => 'nullable|integer|exists:provinces,id',
                'region_id' => 'nullable|integer|exists:regions,id',
                'zonal_id' => 'nullable|integer|exists:zonals,id',
                'search' => 'nullable|string',
            ]);

            // Fetch active lead stages and their active statuses
            $stages = LeadStage::active()
                ->ordered()
                ->with(['statuses' => function ($q) {
                    $q->active()->ordered();
                }])
                ->get();

            // Determine which employees to include in the report
            if ($user->user_type === 'admin') {
                // Admins see active staff users
                $employeesQuery = Employee::active()
                    ->whereHas('user', function ($q) {
                        $q->where('user_type', 'staff')
                          ->where('is_active', true);
                    });
            } else {
                // Staff see their active subordinates or themselves if they have none
                $employee = $user->employee;

                if (! $employee) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'The logged-in user does not have an employee profile associated with their account.',
                    ], 404);
                }

                $descendantIds = $employee->getAllDescendantEmployees()->pluck('id')->toArray();
                $allowedIds = array_merge([$employee->id], $descendantIds);

                $employeesQuery = Employee::active()
                    ->whereIn('id', $allowedIds)
                    ->whereHas('user', function ($q) {
                        $q->where('is_active', true);
                    });
            }

            // Apply Advanced Filters
            if ($request->filled('branch_id')) {
                $employeesQuery->where('branch_id', $request->input('branch_id'));
            }
            if ($request->filled('department_id')) {
                $employeesQuery->where('department_id', $request->input('department_id'));
            }
            if ($request->filled('designation_id')) {
                $employeesQuery->where('designation_id', $request->input('designation_id'));
            }
            if ($request->filled('province_id')) {
                $employeesQuery->where('province_id', $request->input('province_id'));
            }
            if ($request->filled('region_id')) {
                $employeesQuery->where('region_id', $request->input('region_id'));
            }
            if ($request->filled('zonal_id')) {
                $employeesQuery->where('zonal_id', $request->input('zonal_id'));
            }

            // Apply Search Filter
            if ($request->filled('search')) {
                $search = $request->input('search');
                $employeesQuery->where(function ($q) use ($search) {
                    $q->where('f_name', 'like', "%{$search}%")
                      ->orWhere('l_name', 'like', "%{$search}%")
                      ->orWhere('full_name', 'like', "%{$search}%")
                      ->orWhere('employee_code', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhereHas('designation', function ($dq) use ($search) {
                          $dq->where('name', 'like', "%{$search}%");
                      });
                });
            }

            $employeesToReport = $employeesQuery->with(['designation', 'user', 'branch', 'province', 'region', 'zonal', 'reportingManager'])->get();

            // If staff has no subordinates and filters didn't exclude them, fall back
            if ($user->user_type !== 'admin' && $employeesToReport->isEmpty() && !$request->filled('branch_id') && !$request->filled('department_id') && !$request->filled('designation_id') && !$request->filled('province_id') && !$request->filled('region_id') && !$request->filled('zonal_id') && !$request->filled('search')) {
                $employeesToReport = collect([$employee]);
            }

            $data = [];

            // Collect user IDs to query lead counts in batch
            $reportUserIds = $employeesToReport->map(function ($emp) {
                return $emp->user?->id;
            })->filter()->toArray();

            $leadsGrouped = collect();
            if (! empty($reportUserIds)) {
                $leadsQuery = Lead::whereIn('created_by', $reportUserIds)
                    ->select('created_by', 'status_id', DB::raw('count(*) as count'))
                    ->groupBy('created_by', 'status_id');

                if ($request->filled('start_date')) {
                    $leadsQuery->where('created_at', '>=', Carbon::parse($request->input('start_date'))->startOfDay());
                }
                if ($request->filled('end_date')) {
                    $leadsQuery->where('created_at', '<=', Carbon::parse($request->input('end_date'))->endOfDay());
                }

                $leadsGrouped = $leadsQuery->get()->groupBy('created_by');
            }

            foreach ($employeesToReport as $emp) {
                $empUser = $emp->user;
                $userLeads = collect();
                $leadsCount = 0;

                if ($empUser && isset($leadsGrouped[$empUser->id])) {
                    $userLeadsGrouped = $leadsGrouped[$empUser->id];
                    $userLeadsGrouped = $userLeadsGrouped instanceof \stdClass
                        ? collect([$userLeadsGrouped])
                        : collect($userLeadsGrouped);
                    $userLeads = $userLeadsGrouped->pluck('count', 'status_id');
                    $leadsCount = $userLeadsGrouped->sum('count');
                }

                // Format stage-wise details for the employee
                $stageDetails = $stages->map(function ($stage) use ($userLeads) {
                    $stageCount = 0;
                    foreach ($stage->statuses as $status) {
                        $stageCount += $userLeads->get($status->id, 0);
                    }

                    return [
                        'stage_id' => $stage->id,
                        'stage_name' => $stage->name,
                        'leads_count' => (int) $stageCount,
                    ];
                });

                $data[] = [
                    'id' => $emp->id,
                    'reporting_manager_id' => $emp->reporting_manager_id,
                    'employee_name' => $emp->f_name.' '.$emp->l_name,
                    'designation' => $emp->designation?->name,
                    'id_type' => $emp->id_type,
                    'id_number' => $emp->id_number,
                    'employee_code' => $emp->employee_code,
                    'leads_count' => (int) $leadsCount,
                    'personal_leads_count' => (int) $leadsCount,
                    'subordinate_leads_count' => 0, // Computed below
                    'stage_details' => $stageDetails->values()->toArray(),
                    'branch_name' => $emp->branch?->name,
                    'province_name' => $emp->province?->name,
                    'region_name' => $emp->region?->name,
                    'zonal_name' => $emp->zonal?->name,
                    'reporting_manager_name' => $emp->reportingManager ? ($emp->reportingManager->f_name . ' ' . $emp->reportingManager->l_name) : null,
                ];
            }

            // Build key-value map for fast lookup
            $employeeMap = [];
            foreach ($data as &$empItem) {
                $employeeMap[$empItem['id']] = &$empItem;
            }
            unset($empItem);

            // Establish temporary children references
            foreach ($employeeMap as $id => &$empItem) {
                $parentId = $empItem['reporting_manager_id'];
                if ($parentId && isset($employeeMap[$parentId])) {
                    $employeeMap[$parentId]['temp_children'][] = &$empItem;
                }
            }
            unset($empItem);

            // Recursive closure to calculate subordinate counts (post-order traversal)
            $calculateSubordinateCounts = function (&$node) use (&$calculateSubordinateCounts) {
                $subCount = 0;
                if (isset($node['temp_children'])) {
                    foreach ($node['temp_children'] as &$child) {
                        $calculateSubordinateCounts($child);
                        $subCount += $child['personal_leads_count'] + $child['subordinate_leads_count'];
                    }
                }
                $node['subordinate_leads_count'] = $subCount;
            };

            // Run computation for all root nodes (nodes without a parent in the current map)
            foreach ($employeeMap as $id => &$empItem) {
                $parentId = $empItem['reporting_manager_id'];
                if (! $parentId || ! isset($employeeMap[$parentId])) {
                    $calculateSubordinateCounts($empItem);
                }
            }
            unset($empItem);

            // Clean up temporary children links
            foreach ($data as &$empItem) {
                unset($empItem['temp_children']);
            }
            unset($empItem);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee hierarchy report retrieved successfully',
                'data' => $data,
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employee hierarchy report',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Display a report of employee hierarchy in a tree structure.
     */
    public function employeeHierarchyTree(Request $request): JsonResponse
    {
        try {
            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access',
                ], 401);
            }

            // Validate search and advanced filter options
            $request->validate([
                'start_date' => 'nullable|date_format:Y-m-d',
                'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
                'branch_id' => 'nullable|integer|exists:branches,id',
                'department_id' => 'nullable|integer|exists:departments,id',
                'designation_id' => 'nullable|integer|exists:designations,id',
                'province_id' => 'nullable|integer|exists:provinces,id',
                'region_id' => 'nullable|integer|exists:regions,id',
                'zonal_id' => 'nullable|integer|exists:zonals,id',
                'search' => 'nullable|string',
            ]);

            // Fetch active lead stages and their active statuses
            $stages = LeadStage::active()
                ->ordered()
                ->with(['statuses' => function ($q) {
                    $q->active()->ordered();
                }])
                ->get();

            // Determine which employees to include in the report
            if ($user->user_type === 'admin') {
                // Admins see active staff users
                $employeesQuery = Employee::active()
                    ->whereHas('user', function ($q) {
                        $q->where('user_type', 'staff')
                          ->where('is_active', true);
                    });
            } else {
                // Staff see their active subordinates or themselves if they have none
                $employee = $user->employee;

                if (! $employee) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'The logged-in user does not have an employee profile associated with their account.',
                    ], 404);
                }

                $descendantIds = $employee->getAllDescendantEmployees()->pluck('id')->toArray();
                $allowedIds = array_merge([$employee->id], $descendantIds);

                $employeesQuery = Employee::active()
                    ->whereIn('id', $allowedIds)
                    ->whereHas('user', function ($q) {
                        $q->where('is_active', true);
                    });
            }

            // Apply Advanced Filters
            if ($request->filled('branch_id')) {
                $employeesQuery->where('branch_id', $request->input('branch_id'));
            }
            if ($request->filled('department_id')) {
                $employeesQuery->where('department_id', $request->input('department_id'));
            }
            if ($request->filled('designation_id')) {
                $employeesQuery->where('designation_id', $request->input('designation_id'));
            }
            if ($request->filled('province_id')) {
                $employeesQuery->where('province_id', $request->input('province_id'));
            }
            if ($request->filled('region_id')) {
                $employeesQuery->where('region_id', $request->input('region_id'));
            }
            if ($request->filled('zonal_id')) {
                $employeesQuery->where('zonal_id', $request->input('zonal_id'));
            }

            // Apply Search Filter
            if ($request->filled('search')) {
                $search = $request->input('search');
                $employeesQuery->where(function ($q) use ($search) {
                    $q->where('f_name', 'like', "%{$search}%")
                      ->orWhere('l_name', 'like', "%{$search}%")
                      ->orWhere('full_name', 'like', "%{$search}%")
                      ->orWhere('employee_code', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhereHas('designation', function ($dq) use ($search) {
                          $dq->where('name', 'like', "%{$search}%");
                      });
                });
            }

            $employeesToReport = $employeesQuery->with(['designation', 'user', 'branch', 'province', 'region', 'zonal', 'reportingManager'])->get();

            // If staff has no subordinates and filters didn't exclude them, fall back
            if ($user->user_type !== 'admin' && $employeesToReport->isEmpty() && !$request->filled('branch_id') && !$request->filled('department_id') && !$request->filled('designation_id') && !$request->filled('province_id') && !$request->filled('region_id') && !$request->filled('zonal_id') && !$request->filled('search')) {
                $employeesToReport = collect([$employee]);
            }

            $data = [];

            // Collect user IDs to query lead counts in batch
            $reportUserIds = $employeesToReport->map(function ($emp) {
                return $emp->user?->id;
            })->filter()->toArray();

            $leadsGrouped = collect();
            if (! empty($reportUserIds)) {
                $leadsQuery = Lead::whereIn('created_by', $reportUserIds)
                    ->select('created_by', 'status_id', DB::raw('count(*) as count'))
                    ->groupBy('created_by', 'status_id');

                if ($request->filled('start_date')) {
                    $leadsQuery->where('created_at', '>=', Carbon::parse($request->input('start_date'))->startOfDay());
                }
                if ($request->filled('end_date')) {
                    $leadsQuery->where('created_at', '<=', Carbon::parse($request->input('end_date'))->endOfDay());
                }

                $leadsGrouped = $leadsQuery->get()->groupBy('created_by');
            }

            foreach ($employeesToReport as $emp) {
                $empUser = $emp->user;
                $userLeads = collect();
                $leadsCount = 0;

                if ($empUser && isset($leadsGrouped[$empUser->id])) {
                    $userLeadsGrouped = $leadsGrouped[$empUser->id];
                    $userLeadsGrouped = $userLeadsGrouped instanceof \stdClass
                        ? collect([$userLeadsGrouped])
                        : collect($userLeadsGrouped);
                    $userLeads = $userLeadsGrouped->pluck('count', 'status_id');
                    $leadsCount = $userLeadsGrouped->sum('count');
                }

                // Format stage-wise details for the employee
                $stageDetails = $stages->map(function ($stage) use ($userLeads) {
                    $stageCount = 0;
                    foreach ($stage->statuses as $status) {
                        $stageCount += $userLeads->get($status->id, 0);
                    }

                    return [
                        'stage_id' => $stage->id,
                        'stage_name' => $stage->name,
                        'leads_count' => (int) $stageCount,
                    ];
                });

                $data[] = [
                    'id' => $emp->id,
                    'reporting_manager_id' => $emp->reporting_manager_id,
                    'employee_name' => $emp->f_name.' '.$emp->l_name,
                    'designation' => $emp->designation?->name,
                    'id_type' => $emp->id_type,
                    'id_number' => $emp->id_number,
                    'employee_code' => $emp->employee_code,
                    'leads_count' => (int) $leadsCount,
                    'personal_leads_count' => (int) $leadsCount,
                    'subordinate_leads_count' => 0, // Computed below
                    'stage_details' => $stageDetails->values()->toArray(),
                    'branch_name' => $emp->branch?->name,
                    'province_name' => $emp->province?->name,
                    'region_name' => $emp->region?->name,
                    'zonal_name' => $emp->zonal?->name,
                    'reporting_manager_name' => $emp->reportingManager ? ($emp->reportingManager->f_name . ' ' . $emp->reportingManager->l_name) : null,
                ];
            }

            // Build key-value map for fast lookup and initialize children array
            $employeeMap = [];
            foreach ($data as &$empItem) {
                $empItem['children'] = [];
                $employeeMap[$empItem['id']] = &$empItem;
            }
            unset($empItem);

            // Establish temporary children references
            foreach ($employeeMap as $id => &$empItem) {
                $parentId = $empItem['reporting_manager_id'];
                if ($parentId && isset($employeeMap[$parentId])) {
                    $employeeMap[$parentId]['temp_children'][] = &$empItem;
                }
            }
            unset($empItem);

            // Recursive closure to calculate subordinate counts (post-order traversal)
            $calculateSubordinateCounts = function (&$node) use (&$calculateSubordinateCounts) {
                $subCount = 0;
                if (isset($node['temp_children'])) {
                    foreach ($node['temp_children'] as &$child) {
                        $calculateSubordinateCounts($child);
                        $subCount += $child['personal_leads_count'] + $child['subordinate_leads_count'];
                    }
                }
                $node['subordinate_leads_count'] = $subCount;
            };

            // Run computation for all root nodes (nodes without a parent in the current map)
            foreach ($employeeMap as $id => &$empItem) {
                $parentId = $empItem['reporting_manager_id'];
                if (! $parentId || ! isset($employeeMap[$parentId])) {
                    $calculateSubordinateCounts($empItem);
                }
            }
            unset($empItem);

            // Build hierarchical tree using references
            $tree = [];
            foreach ($employeeMap as $id => &$empItem) {
                $parentId = $empItem['reporting_manager_id'];
                if ($parentId && isset($employeeMap[$parentId])) {
                    $employeeMap[$parentId]['children'][] = &$empItem;
                } else {
                    $tree[] = &$empItem;
                }
            }
            unset($empItem);

            // Clean up temporary children links
            foreach ($employeeMap as $id => &$empItem) {
                unset($empItem['temp_children']);
            }
            unset($empItem);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee hierarchy tree report retrieved successfully',
                'data' => $tree,
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employee hierarchy tree report',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Display a points and daily achievement matrix report for employees.
     */
    public function pointsAchievementMatrix(Request $request): JsonResponse
    {
        try {
            $user = auth('api')->user();

            if (! $user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access',
                ], 401);
            }

            // Default to current date if dates are not provided
            if (! $request->filled('start_date')) {
                $request->merge(['start_date' => Carbon::now()->toDateString()]);
            }
            if (! $request->filled('end_date')) {
                $request->merge(['end_date' => Carbon::now()->toDateString()]);
            }

            // Validate start and end dates
            $request->validate([
                'start_date' => 'required|date_format:Y-m-d',
                'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
                'branch_id' => 'nullable|integer|exists:branches,id',
            ]);

            $startDate = $request->input('start_date');
            $endDate = $request->input('end_date');

            // Retrieve settings
            $dailyTarget = (int) SystemSetting::getValue('daily_lead_count_target', 2);
            $pointsTarget = (float) SystemSetting::getValue('points_for_target_achievement', 2.0);
            $pointsHalf = (float) SystemSetting::getValue('points_for_half_achievement', 0.5);
            $pointsZero = (float) SystemSetting::getValue('minus_points_for_no_leads', -1.0);

            // Determine which employees to include in the report
            if ($user->user_type === 'admin') {
                $query = Employee::active()
                    ->whereHas('user', function ($q) {
                        $q->where('user_type', 'staff');
                    })->with(['designation', 'user', 'branch']);

                if ($request->filled('branch_id')) {
                    $query->where('branch_id', $request->input('branch_id'));
                }
                $employeesToReport = $query->get();
            } else {
                $employee = $user->employee;

                if (! $employee) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'The logged-in user does not have an employee profile associated with their account.',
                    ], 404);
                }

                // Get all direct and indirect subordinate employees recursively
                $subordinates = $employee->getAllDescendantEmployees();

                // Filter to only active employees
                $subordinates = $subordinates->filter(function ($emp) {
                    return $emp->is_active;
                });

                // Prepend the logged-in employee themselves so they form the single root node of the tree
                $employeesToReport = collect([$employee])->merge($subordinates);

                if ($request->filled('branch_id')) {
                    $branchId = $request->input('branch_id');
                    $employeesToReport = $employeesToReport->filter(function ($emp) use ($branchId) {
                        return $emp->branch_id == $branchId;
                    });
                }
            }

            // Extract employee user IDs
            $reportUserIds = $employeesToReport->map(function ($emp) {
                return $emp->user?->id;
            })->filter()->toArray();

            // Fetch lead counts per day per user
            $leadsGrouped = collect();
            if (! empty($reportUserIds)) {
                $leadsGrouped = Lead::whereIn('created_by', $reportUserIds)
                    ->whereBetween('created_at', [
                        Carbon::parse($startDate)->startOfDay(),
                        Carbon::parse($endDate)->endOfDay(),
                    ])
                    ->select('created_by', DB::raw('DATE(created_at) as date'), DB::raw('count(*) as count'))
                    ->groupBy('created_by', DB::raw('DATE(created_at)'))
                    ->get();
            }

            // Map data for fast lookup: [user_id => [date => count]]
            $leadsLookup = [];
            foreach ($leadsGrouped as $row) {
                $leadsLookup[$row->created_by][$row->date] = $row->count;
            }

            // Generate period dates
            $period = new \DatePeriod(
                new \DateTime($startDate),
                new \DateInterval('P1D'),
                (new \DateTime($endDate))->modify('+1 day')
            );

            $dateList = [];
            foreach ($period as $date) {
                $dateList[] = $date->format('Y-m-d');
            }

            $mappedEmployees = [];

            foreach ($employeesToReport as $emp) {
                $empUser = $emp->user;
                $matrix = [];
                $totalCompletedLeads = 0;
                $totalPoints = 0.0;
                $daysAchieved = 0;
                $daysHalfAchieved = 0;
                $daysNotAchieved = 0;

                foreach ($dateList as $date) {
                    $completedCount = 0;
                    if ($empUser && isset($leadsLookup[$empUser->id][$date])) {
                        $completedCount = (int) $leadsLookup[$empUser->id][$date];
                    }

                    $status = 'Not Achieved';
                    $points = $pointsZero;

                    if ($completedCount >= $dailyTarget) {
                        $status = 'Achieved';
                        $points = $pointsTarget;
                        $daysAchieved++;
                    } elseif ($completedCount > 0) {
                        $status = 'Half Achieved';
                        $points = $pointsHalf;
                        $daysHalfAchieved++;
                    } else {
                        $daysNotAchieved++;
                    }

                    $totalCompletedLeads += $completedCount;
                    $totalPoints += $points;

                    $matrix[$date] = [
                        'completed_leads' => $completedCount,
                        'target_leads' => $dailyTarget,
                        'status' => $status,
                        'points' => $points,
                    ];
                }

                $mappedEmployees[$emp->id] = [
                    'id' => $emp->id,
                    'reporting_manager_id' => $emp->reporting_manager_id,
                    'employee_name' => $emp->f_name.' '.$emp->l_name,
                    'employee_code' => $emp->employee_code,
                    'designation' => $emp->designation?->name,
                    'branch' => $emp->branch?->name,
                    'total_completed_leads' => $totalCompletedLeads,
                    'total_points' => $totalPoints,
                    'days_achieved' => $daysAchieved,
                    'days_half_achieved' => $daysHalfAchieved,
                    'days_not_achieved' => $daysNotAchieved,
                    'matrix' => $matrix,
                    'children' => [],
                ];
            }

            // Build hierarchical tree using references
            $tree = [];
            foreach ($mappedEmployees as $id => &$emp) {
                $parentId = $emp['reporting_manager_id'];
                if ($parentId && isset($mappedEmployees[$parentId])) {
                    $mappedEmployees[$parentId]['children'][] = &$emp;
                } else {
                    $tree[] = &$emp;
                }
            }
            unset($emp); // break the reference

            return response()->json([
                'status' => 'success',
                'message' => 'Points and daily achievement matrix report retrieved successfully',
                'data' => $tree,
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve points achievement matrix report',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
