<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Models\Employee;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class EmployeeController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Employee Index', ['only' => ['index', 'show']]),
            new Middleware('permission:Employee Create', ['only' => ['store']]),
            new Middleware('permission:Employee Update', ['only' => ['update']]),
            new Middleware('permission:Employee Delete', ['only' => ['destroy']]),
            new Middleware('permission:Employee Toggle Status', ['only' => ['toggleStatus']]),
        ];
    }

    /**
     * Display a listing of employees.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $query = Employee::with([
                'reportingManager',
                'province',
                'region',
                'zonal',
                'branch',
                'department',
                'designation',
            ]);

            if ($request->has('search') && $request->search != '') {
                $query->search($request->search);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            if ($request->filled('department_id')) {
                $query->where('department_id', $request->department_id);
            }

            if ($request->filled('designation_id')) {
                $query->where('designation_id', $request->designation_id);
            }

            if ($request->filled('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            $employees = $query->orderBy('full_name', 'asc')->paginate($perPage);

            $this->logActivity('INDEX', 'Employee', 'Retrieved employees list', [
                'search' => $request->get('search'),
                'page' => $request->get('page', 1),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Employees retrieved successfully',
                'data' => $employees,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employees',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Store a newly created employee in storage.
     */
    public function store(CreateEmployeeRequest $request)
    {
        try {
            $data = $request->validated();
            $employee = Employee::create($data);

            $this->logActivity('CREATE', 'Employee', "Created employee: {$employee->full_name}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee created successfully',
                'data' => $employee->load([
                    'reportingManager',
                    'province',
                    'region',
                    'zonal',
                    'branch',
                    'department',
                    'designation',
                ]),
            ], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Display the specified employee.
     */
    public function show(string $id)
    {
        try {
            $employee = Employee::with([
                'user',
                'reportingManager',
                'subordinates',
                'province',
                'region',
                'zonal',
                'branch',
                'department',
                'designation',
            ])->find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $this->logActivity('SHOW', 'Employee', "Viewed employee details for: {$employee->full_name}", ['id' => $employee->id]);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee retrieved successfully',
                'data' => $employee,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Update the specified employee in storage.
     */
    public function update(UpdateEmployeeRequest $request, string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $data = $request->validated();
            $employee->update($data);

            $this->logActivity('UPDATE', 'Employee', "Updated employee: {$employee->full_name}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee updated successfully',
                'data' => $employee->load([
                    'reportingManager',
                    'province',
                    'region',
                    'zonal',
                    'branch',
                    'department',
                    'designation',
                ]),
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Remove the specified employee from storage.
     */
    public function destroy(string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $employeeName = $employee->full_name;
            $employee->delete();

            $this->logActivity('DELETE', 'Employee', "Deleted employee: {$employeeName}");

            return response()->json([
                'status' => 'success',
                'message' => 'Employee deleted successfully',
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Get a list of active employees (lightweight list).
     */
    public function getEmployeeList()
    {
        try {
            $employees = Employee::active()
                ->orderBy('full_name', 'asc')
                ->get([
                    'id',
                    'f_name',
                    'l_name',
                    'full_name',
                    'name_with_initials',
                    'employee_code',
                    'designation_id',
                    'department_id',
                    'email',
                ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Employees retrieved successfully',
                'data' => $employees,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employees',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Toggle the active status of an employee.
     */
    public function toggleStatus(string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $employee->is_active = ! $employee->is_active;
            $employee->save();

            $this->logActivity('TOGGLE_STATUS', 'Employee', "Toggled employee status: {$employee->full_name} (".($employee->is_active ? 'Active' : 'Inactive').')');

            return response()->json([
                'status' => 'success',
                'message' => 'Employee status updated successfully',
                'data' => [
                    'id' => $employee->id,
                    'is_active' => $employee->is_active,
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle employee status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
