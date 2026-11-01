<?php

namespace Hooey\Residences\Console;

use Hooey\Residences\Residence;
use Illuminate\Console\Command;

class ImportHousesCommand extends Command
{
    protected $signature = 'hooey:import-houses {--file= : Path to houses CSV (default: storage/hooey-houses.csv under the site root)}';

    protected $description = 'Import houses from CSV (idempotent: existing community+building+unit+room_no rows are skipped)';

    public function handle(): int
    {
        $file = $this->option('file') ?: getcwd().'/storage/hooey-houses.csv';

        if (! is_file($file)) {
            $this->error("CSV file not found: $file");
            return 1;
        }

        $fh = fopen($file, 'r');

        if ($fh === false) {
            $this->error("Cannot open CSV file: $file");
            return 1;
        }

        $header = fgetcsv($fh);

        if ($header === false) {
            $this->error('Empty CSV file.');
            fclose($fh);
            return 1;
        }

        // Strip UTF-8 BOM if present.
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);

        $inserted = 0;
        $skipped = 0;

        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) < 4) {
                continue;
            }

            $data = array_combine($header, array_pad($row, count($header), ''));

            $community = trim((string) ($data['community'] ?? ''));
            $building = trim((string) ($data['building'] ?? ''));
            $unit = trim((string) ($data['unit'] ?? ''));
            $roomNo = trim((string) ($data['room_no'] ?? ''));

            if ($community === '' || $building === '' || $unit === '' || $roomNo === '') {
                $skipped++;
                continue;
            }

            $exists = Residence::where('community', $community)
                ->where('building', $building)
                ->where('unit', $unit)
                ->where('room_no', $roomNo)
                ->exists();

            if ($exists) {
                $skipped++;
                continue;
            }

            Residence::create([
                'community' => $community,
                'building' => $building,
                'unit' => $unit,
                'room_no' => $roomNo,
                'layout_name' => $this->nullableString($data['layout_name'] ?? null),
                'forecast_area' => $this->nullableFloat($data['forecast_area'] ?? null),
                'inner_area' => $this->nullableFloat($data['inner_area'] ?? null),
                'shared_area' => $this->nullableFloat($data['shared_area'] ?? null),
                'unit_price' => $this->nullableFloat($data['unit_price'] ?? null),
                'sale_total_price' => $this->nullableFloat($data['sale_total_price'] ?? null),
                'remark' => $this->nullableString($data['remark'] ?? null),
            ]);

            $inserted++;
        }

        fclose($fh);

        $this->info("inserted: $inserted, skipped: $skipped, total in DB: ".Residence::count());

        return 0;
    }

    private function nullableString($value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function nullableFloat($value): ?float
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' || ! is_numeric($value) ? null : (float) $value;
    }
}
