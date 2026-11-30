<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Services\TableExportService;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TableExportController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    protected TableExportService $exportService;

    public function __construct(TableExportService $exportService)
    {
        $this->exportService = $exportService;
    }

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Table Export', only: ['index', 'columns', 'export']),
        ];
    }

    /**
     * List all exportable tables for a frontend select box.
     */
    public function index(): JsonResponse
    {
        try {
            $tables = $this->exportService->getExportableTables();

            $this->logActivity('INDEX', 'Table Export', 'Retrieved exportable tables list');

            return response()->json([
                'status' => 'success',
                'message' => 'Exportable tables retrieved successfully',
                'data' => $tables,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve exportable tables',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Get columns and row count for the selected table.
     */
    public function columns(string $table): JsonResponse
    {
        try {
            $columns = $this->exportService->getTableColumns($table);

            if ($columns === null) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Table '{$table}' not found or not exportable",
                ], 404);
            }

            $rowCount = $this->exportService->getRowCount($table);

            $this->logActivity('SHOW', 'Table Export', "Viewed columns for table: {$table}", [
                'table' => $table,
                'columns_count' => count($columns),
                'rows_count' => $rowCount,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Table columns retrieved successfully',
                'data' => [
                    'table' => $table,
                    'name' => ucwords(str_replace('_', ' ', $table)),
                    'columns' => $columns,
                    'rows_count' => $rowCount,
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve table columns',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Export full table data as a CSV download.
     */
    public function export(Request $request, string $table): StreamedResponse|JsonResponse
    {
        try {
            $response = $this->exportService->export($table);

            if (! $response) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Table '{$table}' not found or not exportable",
                ], 404);
            }

            $rowCount = $this->exportService->getRowCount($table);

            $this->logActivity('EXPORT', 'Table Export', "Exported table: {$table} ({$rowCount} rows)", [
                'table' => $table,
                'rows_count' => $rowCount,
            ]);

            return $response;
        } catch (\Throwable $th) {
            $this->logActivity('Error', 'Table Export', "Table export failure for {$table}: ".$th->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => "Failed to export table '{$table}'",
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
