<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * Get dashboard metrics and analytics reports.
     */
    public function index(): JsonResponse
    {
        try {
            $user = auth('api')->user();

            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access'
                ], 401);
            }

            // 1. Determine user scoping (Admin sees all leads, staff sees only their own)
            $isAdmin = $user->user_type === 'admin';

            // Base query for leads based on user role
            $leadsQuery = Lead::query();
            if (!$isAdmin) {
                $leadsQuery->where('created_by', $user->id);
            }

            // 2. Fetch active stages with their active statuses to calculate stage-wise counts
            $stages = LeadStage::active()
                ->ordered()
                ->with(['statuses' => function ($q) {
                    $q->active();
                }])
                ->get();

            // Fetch status-wise count in one query to optimize performance
            $statusCountsQuery = clone $leadsQuery;
            $statusCounts = $statusCountsQuery->select('status_id', DB::raw('count(*) as count'))
                ->groupBy('status_id')
                ->pluck('count', 'status_id');

            $stageWiseCounts = $stages->map(function ($stage) use ($statusCounts) {
                $leadCount = $stage->statuses->sum(function ($status) use ($statusCounts) {
                    return $statusCounts->get($status->id, 0);
                });

                return [
                    'stage_id' => $stage->id,
                    'stage_name' => $stage->name,
                    'lead_count' => (int) $leadCount,
                ];
            })->values();

            // Total leads count
            $totalLeadsQuery = clone $leadsQuery;
            $totalLeads = $totalLeadsQuery->count();

            // 3. Analytics: Day-wise (Last 7 Days, including today)
            $dayWise = [];
            for ($i = 6; $i >= 0; $i--) {
                $date = Carbon::today()->subDays($i);
                $dayQuery = clone $leadsQuery;
                $count = $dayQuery->whereDate('created_at', $date->toDateString())->count();
                $dayWise[] = [
                    'label' => $date->format('D'), // e.g. Mon, Tue
                    'date' => $date->toDateString(),
                    'count' => $count,
                ];
            }

            // 4. Analytics: Week-wise (Last 4 Weeks)
            $weekWise = [];
            for ($i = 3; $i >= 0; $i--) {
                $date = Carbon::today()->subWeeks($i);
                $startOfWeek = $date->copy()->startOfWeek();
                $endOfWeek = $date->copy()->endOfWeek();

                $weekQuery = clone $leadsQuery;
                $count = $weekQuery->whereBetween('created_at', [
                    $startOfWeek->copy()->startOfDay(),
                    $endOfWeek->copy()->endOfDay()
                ])->count();

                $weekWise[] = [
                    'label' => 'Wk ' . $startOfWeek->format('d M'),
                    'start_date' => $startOfWeek->toDateString(),
                    'end_date' => $endOfWeek->toDateString(),
                    'count' => $count,
                ];
            }

            // 5. Analytics: Monthly-wise (Last 6 Months)
            $monthlyWise = [];
            for ($i = 5; $i >= 0; $i--) {
                $date = Carbon::today()->subMonths($i);
                $startOfMonth = $date->copy()->startOfMonth();
                $endOfMonth = $date->copy()->endOfMonth();

                $monthQuery = clone $leadsQuery;
                $count = $monthQuery->whereBetween('created_at', [
                    $startOfMonth->copy()->startOfDay(),
                    $endOfMonth->copy()->endOfDay()
                ])->count();

                $monthlyWise[] = [
                    'label' => $date->format('M Y'),
                    'year' => (int) $date->format('Y'),
                    'month' => (int) $date->format('m'),
                    'count' => $count,
                ];
            }

            // 6. Analytics: Year-wise (Last 3 Years)
            $yearWise = [];
            for ($i = 2; $i >= 0; $i--) {
                $date = Carbon::today()->subYears($i);
                $startOfYear = $date->copy()->startOfYear();
                $endOfYear = $date->copy()->endOfYear();

                $yearQuery = clone $leadsQuery;
                $count = $yearQuery->whereBetween('created_at', [
                    $startOfYear->copy()->startOfDay(),
                    $endOfYear->copy()->endOfDay()
                ])->count();

                $yearWise[] = [
                    'label' => $date->format('Y'),
                    'year' => (int) $date->format('Y'),
                    'count' => $count,
                ];
            }

            return response()->json([
                'status' => 'success',
                'data' => [
                    'summary' => [
                        'stage_wise_counts' => $stageWiseCounts,
                        'total_leads' => $totalLeads,
                    ],
                    'analytics' => [
                        'day_wise' => $dayWise,
                        'week_wise' => $weekWise,
                        'monthly_wise' => $monthlyWise,
                        'year_wise' => $yearWise,
                    ]
                ]
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve dashboard data',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
