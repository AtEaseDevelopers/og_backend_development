<?php

namespace App\Console\Commands;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\OrgChart;
use Illuminate\Console\Command;

/**
 * The organisation charts carry staff names, so they are never readable in the repository. They are moved from one
 * site to another in one of two ways:
 *  - a plain file kept in storage/app (not in git): export on one site, copy the file, import on the other;
 *  - a locked file in git (user, 15 Dec 2026: git pull, then one command): `export --locked` writes
 *    database/data/org-charts.enc, encrypted with a key that is not in git (storage/app/org-charts.key, made on the
 *    first locked export); `import --locked --key=...` on the other site reads it. Without the key it cannot be read.
 */
class OrgChartsFileCommand extends Command
{
    protected $signature = 'og:org-charts {action : export or import} {--file= : the file, default storage/app/org-charts.json} {--locked : the encrypted file in git, database/data/org-charts.enc} {--key= : the key of the locked file}';

    protected $description = 'Write the organisation charts of every company to a file, or read them from that file (by company code)';

    public function handle(): int
    {
        $locked = (bool) $this->option('locked');
        $file = $this->option('file') ?: ($locked ? database_path('data/org-charts.enc') : storage_path('app/org-charts.json'));
        $encrypter = null;

        if ($locked) {
            $keyFile = storage_path('app/org-charts.key');
            $key = trim((string) ($this->option('key') ?: (is_file($keyFile) ? file_get_contents($keyFile) : '')));

            if ($key === '' && $this->argument('action') === 'export') {
                file_put_contents($keyFile, $key = \Illuminate\Support\Str::random(32));
                $this->info('A new key was written to '.$keyFile.' (not in git). The other site needs it: --key=...');
            }

            if ($key === '') {
                $key = trim((string) $this->secret('The key of the locked chart file'));
            }

            if ($key === '') {
                $this->error('The locked chart file needs its key: --key=...');

                return self::FAILURE;
            }

            $encrypter = new \Illuminate\Encryption\Encrypter(hash('sha256', $key, true), 'aes-256-cbc');
        }

        if ($this->argument('action') === 'export') {
            $charts = [];
            foreach (OrgChart::query()->get() as $chart) {
                $code = Company::query()->whereKey($chart->company_id)->value('code');
                if ($code) {
                    $charts[$code] = $chart->data;
                }
            }
            $json = json_encode($charts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            file_put_contents($file, $encrypter ? $encrypter->encryptString($json) : $json);
            $this->info(count($charts).' chart(s) written to '.$file.' ('.implode(', ', array_keys($charts)).')');

            return self::SUCCESS;
        }

        if ($this->argument('action') !== 'import') {
            $this->error('The action is export or import.');

            return self::FAILURE;
        }

        if (! is_file($file)) {
            $this->error('No chart file at '.$file);

            return self::FAILURE;
        }

        $json = (string) file_get_contents($file);

        if ($encrypter) {
            try {
                $json = $encrypter->decryptString(trim($json));
            } catch (\Throwable) {
                $this->error('The key does not open the locked chart file.');

                return self::FAILURE;
            }
        }

        if (! is_array($charts = json_decode($json, true))) {
            $this->error('The chart file at '.$file.' cannot be read.');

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
