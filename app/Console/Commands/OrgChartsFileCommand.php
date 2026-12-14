<?php

namespace App\Console\Commands;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\OrgChart;
use Illuminate\Console\Command;

/**
 * The organisation charts carry staff names, so they are never in the repository. They are moved from one site to
 * another with a file kept in storage/app (not in git): export on one site, copy the file, import on the other.
 */
class OrgChartsFileCommand extends Command
{
    protected $signature = 'og:org-charts {action : export or import} {--file= : the file, default storage/app/org-charts.json}';

    protected $description = 'Write the organisation charts of every company to a file, or read them from that file (by company code)';

    public function handle(): int
    {
        $file = $this->option('file') ?: storage_path('app/org-charts.json');

        if ($this->argument('action') === 'export') {
            $charts = [];
            foreach (OrgChart::query()->get() as $chart) {
                $code = Company::query()->whereKey($chart->company_id)->value('code');
                if ($code) {
                    $charts[$code] = $chart->data;
                }
            }
            file_put_contents($file, json_encode($charts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->info(count($charts).' chart(s) written to '.$file.' ('.implode(', ', array_keys($charts)).')');

            return self::SUCCESS;
        }

        if ($this->argument('action') !== 'import') {
            $this->error('The action is export or import.');

            return self::FAILURE;
        }

        if (! is_file($file) || ! is_array($charts = json_decode((string) file_get_contents($file), true))) {
            $this->error('No chart file at '.$file);

            return self::FAILURE;
        }

        foreach ($charts as $code => $data) {
            $company = Company::query()->where('code', $code)->first();
            if (! $company || ! is_array($data)) {
                $this->warn($code.': no such company, left out');

                continue;
            }
            OrgChart::query()->updateOrCreate(['company_id' => $company->id], ['data' => OrgChart::clean($data)]);
            $this->info($code.': chart saved');
        }

        return self::SUCCESS;
    }
}
