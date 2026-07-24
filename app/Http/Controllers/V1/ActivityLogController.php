<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class ActivityLogController extends Controller implements HasMiddleware
{
    /**
     * Define the middleware for the controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:ActivityLog Index', only: ['index']),
            new Middleware('permission:ActivityLog Show', only: ['show']),
        ];
    }

    /**
     * Display a listing of activity logs (Get All).
     */
    public function index(Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 15);
            $sortBy = $request->get('sort_by', 'created_at');
            $order = strtolower($request->get('order', 'desc')) === 'asc' ? 'asc' : 'desc';

            $query = ActivityLog::with([
                'user:id,name,username,email,employee_id',
                'user.employee:id,f_name,l_name,employee_code'
            ]);

            // Full-text search across columns & user relationships
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('action', 'like', "%{$search}%")
                      ->orWhere('module', 'like', "%{$search}%")
                      ->orWhere('description', 'like', "%{$search}%")
                      ->orWhere('level', 'like', "%{$search}%")
                      ->orWhere('ip_address', 'like', "%{$search}%")
                      ->orWhereHas('user', function ($uq) use ($search) {
                          $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%");
                      });
                });
            }

            // Direct filter by user ID
            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            // Direct filter by action
            if ($request->filled('action')) {
                $query->where('action', strtoupper($request->action));
            }

            // Direct filter by module
            if ($request->filled('module')) {
                $query->where('module', $request->module);
            }

            // Direct filter by level
            if ($request->filled('level')) {
                $query->where('level', strtolower($request->level));
            }

            // Direct filter by IP address
            if ($request->filled('ip_address')) {
                $query->where('ip_address', $request->ip_address);
            }

            // Date range filtering
            if ($request->filled('start_date')) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }

            if ($request->filled('end_date')) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }

            $logs = $query->orderBy($sortBy, $order)->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'message' => 'Activity logs retrieved successfully',
                'data' => $logs
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve activity logs',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error'
            ], 500);
        }
    }

    /**
     * Display the specified activity log by ID (Get By ID).
     */
    public function show(string $id)
    {
        try {
            $log = ActivityLog::with([
                'user:id,name,username,email,employee_id',
                'user.employee:id,f_name,l_name,employee_code,designation_id',
                'user.employee.designation:id,name'
            ])->find($id);

            if (!$log) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Activity log not found'
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Activity log retrieved successfully',
                'data' => $log
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve activity log',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error'
            ], 500);
        }
    }
}
