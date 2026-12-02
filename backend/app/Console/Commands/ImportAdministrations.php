<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Loads the CSV exported from "Administration .xlsx" into the administrations table.
// Columns: excel_row,section,category,province,district,ds (optional),ccode,code,name_si,name_en,name_ta,geo_level,level,parent,extra_1..extra_4
class ImportAdministrations extends Command
{
    protected $signature = 'administrations:import {file : Path to the CSV file} {--replace : Delete existing rows first}';
    protected $description = 'Import the Administration reference list from CSV';

    public function handle(): int
    {
        $file = $this->argument('file');
        if (!is_readable($file)) { $this->error("Cannot read $file"); return self::FAILURE; }

        $existing = DB::table('administrations')->count();
        if ($existing > 0 && !$this->option('replace')) {
            $this->error("The table already has $existing rows. Use --replace to delete them and import again.");
            return self::FAILURE;
        }

        $handle = fopen($file, 'r');
        $header = fgetcsv($handle);
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $now = now();
        $count = 0;

        DB::transaction(function () use ($handle, $header, $now, &$count) {
            if ($this->option('replace')) DB::table('administrations')->delete();
            $batch = [];
            while (($line = fgetcsv($handle)) !== false) {
                $row = array_combine($header, array_pad($line, count($header), ''));
                $row = array_map(fn ($v) => ($v = trim((string) $v)) === '' ? null : $v, $row);
                $row['excel_row'] = $row['excel_row'] !== null ? (int) $row['excel_row'] : null;
                $row['created_at'] = $now;
                $row['updated_at'] = $now;
                $batch[] = $row;
                if (count($batch) === 1000) { DB::table('administrations')->insert($batch); $count += 1000; $batch = []; }
            }
            if ($batch) { DB::table('administrations')->insert($batch); $count += count($batch); }
        });
        fclose($handle);

        $this->info("Imported $count rows.");
        return self::SUCCESS;
    }
}
