<?php

namespace App\Domains\Integration\Services;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Runs the PaddleOCR reader (tools/ocr/read_do.py) on a customer's Delivery Order (user, 2 Dec 2026): a scanned PDF or
 * a photo gives the page as a picture and every line of text on it with its position and a score.
 *
 * The command is a setting (OG_OCR_PADDLE_COMMAND), so the server runs its own Python and a developer's computer may
 * run it in Docker. Its words in braces are filled in:
 *   {script} {script_dir}   tools/ocr/read_do.py and its folder
 *   {input} {input_name}    the uploaded file and its name
 *   {output} {output_name}  where the result goes, without extension: <output>.json and <output>.jpg
 *   {dir}                   the folder of the upload and its result
 * The server:  /home/<user>/ocr-venv/bin/python {script} {input} {output}
 */
class PaddleOcrReader
{
    public static function enabled(): bool
    {
        // Google Vision (GoogleVisionReader) reads in its place when its key is set
        return filled(config('og.ocr.paddle_command')) || filled(config('og.ocr.google_vision_key'));
    }

    /**
     * Starts the reading and returns at once: a page takes about a minute, longer than a web request may wait. The
     * result is picked up with result() when its file is there.
     */
    public function start(string $input, string $output): void
    {
        @unlink($output.'.json');
        $command = $this->command($input, $output);
        $log = escapeshellarg($output.'.log');

        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start /B "" '.$command.' > '.$log.' 2>&1', 'r'));

            return;
        }

        exec('nohup '.$command.' > '.$log.' 2>&1 &');
    }

    /** Reads and waits for the result: a small piece of the page (the box) takes some seconds. */
    public function run(string $input, string $output, int $seconds = 240): array
    {
        @unlink($output.'.json');
        @set_time_limit($seconds + 30);
        $process = Process::timeout($seconds)->run($this->command($input, $output));
        $result = $this->result($output);

        if ($result === null) {
            throw new RuntimeException('The reader did not answer. '.mb_substr(trim($process->errorOutput() ?: $process->output()), -300));
        }

        return $result;
    }

    /**
     * The result of a reading, when it is there.
     *
     * @return array{width: int, height: int, image: string, lines: list<array{text: string, score: float, box: list<float>}>}|null
     */
    public function result(string $output): ?array
    {
        if (! is_file($output.'.json')) {
            return null;
        }

        $data = json_decode((string) file_get_contents($output.'.json'), true);

        if (! is_array($data)) {
            return null;
        }

        if (filled($data['error'] ?? null)) {
            throw new RuntimeException('The document could not be read: '.$data['error']);
        }

        return $data;
    }

    protected function command(string $input, string $output): string
    {
        $script = base_path('tools/ocr/read_do.py');

        return strtr((string) config('og.ocr.paddle_command'), [
            '{script_dir}' => escapeshellarg(dirname($script)),
            '{script}' => escapeshellarg($script),
            '{input_name}' => escapeshellarg(basename($input)),
            '{input}' => escapeshellarg($input),
            '{output_name}' => escapeshellarg(basename($output)),
            '{output}' => escapeshellarg($output),
            '{dir}' => escapeshellarg(dirname($input)),
        ]);
    }
}
