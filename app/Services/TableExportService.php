<?php

namespace App\Services;

use App\Traits\ActivityLogTrait;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TableExportService
{
    use ActivityLogTrait;

    protected BulkImportService $importService;

    public function __construct(BulkImportService $importService)
    {
        $this->importService = $importService;
    }

    /**
     * Get all exportable tables (whitelisted via import config).
     */
    public function getExportableTables(): array
    {
        $configs = $this->importService->getImportableConfig();

        return array_map(function ($table) {
            return [
                'id' => $table,
                'name' => ucwords(str_replace('_', ' ', $table)),
            ];
        }, array_keys($configs));
    }

    /**
     * Check if the table is exportable (whitelist check).
     */
    public function isExportable(string $table): bool
    {
        return array_key_exists($table, $this->importService->getImportableConfig());
    }

    /**
     * Get the actual database columns for an exportable table.
     */
    public function getTableColumns(string $table): ?array
    {
        if (! $this->isExportable($table)) {
            return null;
        }

        return $this->resolveColumns($table);
    }

    /**
     * Get the total row count for an exportable table.
     */
    public function getRowCount(string $table): ?int
    {
        if (! $this->isExportable($table)) {
            return null;
        }

        return DB::table($table)->count();
    }

    /**
     * Export full table data as a streamed CSV download.
     * Returns null when the table is not exportable.
     */
    public function export(string $table): ?StreamedResponse
    {
        if (! $this->isExportable($table)) {
            return null;
        }

        $columns = $this->resolveColumns($table);
        $filename = $table.'_export_'.now()->format('Ymd_His').'.csv';

        $response = new StreamedResponse(function () use ($table, $columns) {
            $handle = fopen('php://output', 'w');

            // Add UTF-8 BOM for proper Excel compatibility
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($handle, $columns);

            foreach (DB::table($table)->cursor() as $row) {
                $record = [];
                foreach ($columns as $column) {
                    $value = $row->{$column} ?? null;

                    if (is_bool($value)) {
                        $value = $value ? '1' : '0';
                    } elseif (is_array($value) || is_object($value)) {
                        $value = json_encode($value);
                    }

                    $record[] = $value;
                }

                fputcsv($handle, $record);
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Cache-Control', 'must-revalidate, post-check=0, pre-check=0');
        $response->headers->set('Expires', '0');

        return $response;
    }

    /**
     * Resolve the actual column listing for a table from the database schema.
     */
    protected function resolveColumns(string $table): array
    {
        $config = $this->importService->getImportableConfig()[$table];
        $model = new $config['model'];

        return $model->getConnection()
            ->getSchemaBuilder()
            ->getColumnListing($table);
    }
}
