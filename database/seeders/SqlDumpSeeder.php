<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class SqlDumpSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $path = database_path('database.sql');
        
        if (!File::exists($path)) {
            $this->command->error("Cannot find database.sql at {$path}");
            return;
        }

        $lines = file($path);
        $insertBlocks = [];
        $currentInsert = '';
        $inInsert = false;
        $tablesSeeded = [];

        // 1. Extract only the INSERT INTO statements block-by-block
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), 'INSERT INTO')) {
                $inInsert = true;
                if (preg_match('/INSERT INTO `(.*?)`/i', $line, $matches)) {
                    $tablesSeeded[$matches[1]] = true;
                }
            }
            
            if ($inInsert) {
                $currentInsert .= $line;
                // Standard SQL dump INSERT statements end with );
                if (preg_match('/\);\s*$/', $line)) {
                    $insertBlocks[] = $currentInsert;
                    $currentInsert = '';
                    $inInsert = false;
                }
            }
        }

        $this->command->info('Truncating old data and importing from database.sql...');

        // Disable foreign key checks to prevent insertion/truncation order errors
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        foreach (array_keys($tablesSeeded) as $table) {
            try {
                if (Schema::hasTable($table)) {
                    DB::table($table)->truncate();
                }
            } catch (\Exception $e) {
                // Ignore if the table hasn't been migrated yet
            }
        }

        $successCount = 0;
        $failCount = 0;
        foreach ($insertBlocks as $block) {
            if (preg_match('/INSERT INTO `(.*?)`/i', $block, $matches)) {
                $table = $matches[1];
                try {
                    $this->cleanAndExecuteInsert($block, $table);
                    $successCount++;
                } catch (\Exception $e) {
                    $failCount++;
                    $this->command->warn("Failed statement import for table '{$table}': " . substr($e->getMessage(), 0, 150));
                }
            } else {
                try {
                    DB::unprepared($block);
                    $successCount++;
                } catch (\Exception $e) {
                    $failCount++;
                    $this->command->warn('Failed statement import: ' . substr(trim($block), 0, 120) . '... Error: ' . $e->getMessage());
                }
            }
        }

        if ($failCount === 0) {
            $this->command->info("All {$successCount} statements imported successfully!");
        } else {
            $this->command->info("Seeding completed: {$successCount} succeeded, {$failCount} failed.");
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1;');
    }

    /**
     * Parse INSERT statement, filter out non-existent columns, dynamically supply safe defaults
     * for missing NOT NULL columns, and run chunks of inserts.
     */
    protected function cleanAndExecuteInsert($block, $table)
    {
        if (!Schema::hasTable($table)) {
            $this->command->warn("Skipping table {$table} - does not exist in schema.");
            return;
        }

        // Parse INSERT statement
        if (preg_match('/^INSERT\s+INTO\s+`([^`]+)`\s*\((.*?)\)\s*VALUES\s*(.*)$/is', trim($block), $matches)) {
            $tableName = $matches[1];
            $columnsString = $matches[2];
            $valuesString = $matches[3];

            // Clean columns
            $columns = array_map(function($col) {
                return trim(str_replace('`', '', $col));
            }, explode(',', $columnsString));

            // Get actual schema columns
            $schemaColumns = Schema::getColumnListing($tableName);
            $schemaColumnsSet = array_flip($schemaColumns);

            // Get actual column details to supply safe defaults for missing NOT NULL columns
            $tableColumns = Schema::getColumns($tableName);
            $missingDefaults = [];
            foreach ($tableColumns as $colInfo) {
                $colName = $colInfo['name'];
                if (!$colInfo['nullable'] && $colInfo['default'] === null && empty($colInfo['auto_increment']) && !in_array($colName, $columns)) {
                    $typeName = strtolower($colInfo['type_name']);
                    $safeDefault = '""';
                    if (str_contains($typeName, 'int') || str_contains($typeName, 'decimal') || str_contains($typeName, 'float') || str_contains($typeName, 'double')) {
                        $safeDefault = '0';
                    }
                    $missingDefaults[$colName] = $safeDefault;
                }
            }

            // Determine which columns to keep and their indexes
            $keepIndexes = [];
            $keepColumns = [];
            foreach ($columns as $idx => $col) {
                if (isset($schemaColumnsSet[$col])) {
                    $keepIndexes[] = $idx;
                    $keepColumns[] = "`{$col}`";
                }
            }

            // Append the missing NOT NULL columns to our keep list
            foreach ($missingDefaults as $colName => $defaultValue) {
                $keepColumns[] = "`{$colName}`";
            }

            if (count($keepColumns) === 0) {
                return;
            }

            // Parse the values row-by-row
            $rows = $this->parseSqlValues($valuesString);
            if (count($rows) === 0) {
                return;
            }

            // Reconstruct SQL statements (inserting in chunks of 500 rows to be fast and safe)
            $chunks = array_chunk($rows, 500);
            foreach ($chunks as $chunk) {
                $valueStrings = [];
                foreach ($chunk as $row) {
                    $filteredRow = [];
                    foreach ($keepIndexes as $idx) {
                        $filteredRow[] = isset($row[$idx]) ? $row[$idx] : 'NULL';
                    }
                    // Append the default values for the missing NOT NULL columns
                    foreach ($missingDefaults as $colName => $defaultValue) {
                        $filteredRow[] = $defaultValue;
                    }
                    $valueStrings[] = '(' . implode(', ', $filteredRow) . ')';
                }

                $newSql = 'INSERT INTO `' . $tableName . '` (' . implode(', ', $keepColumns) . ') VALUES ' . implode(', ', $valueStrings) . ';';
                DB::unprepared($newSql);
            }
        } else {
            // Fallback to direct execution if regex mismatch
            DB::unprepared($block);
        }
    }

    /**
     * Character-by-character robust parser for SQL VALUES literals
     */
    protected function parseSqlValues($valuesString)
    {
        $rows = [];
        $currentRow = [];
        $currentField = '';
        $inString = false;
        $stringChar = '';
        $escaped = false;
        $parenLevel = 0;
        
        // Remove trailing semicolon if present
        $valuesString = rtrim(trim($valuesString), ';');
        
        $len = strlen($valuesString);
        for ($i = 0; $i < $len; $i++) {
            $char = $valuesString[$i];
            
            if ($escaped) {
                $currentField .= $char;
                $escaped = false;
                continue;
            }
            
            if ($char === '\\') {
                $currentField .= $char;
                $escaped = true;
                continue;
            }
            
            if ($inString) {
                $currentField .= $char;
                if ($char === $stringChar) {
                    $inString = false;
                }
                continue;
            }
            
            if ($char === "'" || $char === '"') {
                $currentField .= $char;
                $inString = true;
                $stringChar = $char;
                continue;
            }
            
            if ($char === '(') {
                $parenLevel++;
                if ($parenLevel === 1) {
                    $currentRow = [];
                    $currentField = '';
                } else {
                    $currentField .= $char;
                }
                continue;
            }
            
            if ($char === ')') {
                $parenLevel--;
                if ($parenLevel === 0) {
                    $currentRow[] = trim($currentField);
                    $rows[] = $currentRow;
                    $currentField = '';
                } else {
                    $currentField .= $char;
                }
                continue;
            }
            
            if ($char === ',' && $parenLevel === 1) {
                $currentRow[] = trim($currentField);
                $currentField = '';
                continue;
            }
            
            if ($parenLevel > 0) {
                $currentField .= $char;
            }
        }
        return $rows;
    }
}