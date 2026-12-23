<?php

namespace App\Domains\Integration\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Reads a customer's Delivery Order with Google Cloud Vision (user, 24 Dec 2026: to read scans, stamps and writing
 * better than PaddleOCR). On when OG_OCR_GOOGLE_VISION_KEY is set. It answers in seconds, so the reading is done at
 * once; its result is written in the same form as PaddleOCR's (read_do.py): <output>.jpg, the page as a picture, and
 * <output>.json with every line of text, its place on the page and a score. Which line is the customer, the
 * consignee or the DO number is still decided by DeliveryOrderLayout.
 *
 * The document is sent to Google. When Google does not answer and PaddleOCR is set up, PaddleOCR reads it.
 */
class GoogleVisionReader extends PaddleOcrReader
{
    // a page at 300 dots an inch: at 150 the small figures of a table column were read as one sideways word
    private const MAX_SIDE = 3600;

    public static function active(): bool
    {
        return filled(config('og.ocr.google_vision_key'));
    }

    public function start(string $input, string $output): void
    {
        @unlink($output.'.json');

        try {
            $this->write($output, $this->read($input, $output));
        } catch (Throwable $error) {
            if (filled(config('og.ocr.paddle_command'))) {
                report($error);
                parent::start($input, $output);

                return;
            }

            $this->write($output, ['error' => $error->getMessage()]);
        }
    }

    public function run(string $input, string $output, int $seconds = 240): array
    {
        try {
            $result = $this->read($input, $output);
            $this->write($output, $result);

            return $result;
        } catch (Throwable $error) {
            if (filled(config('og.ocr.paddle_command'))) {
                report($error);

                return parent::run($input, $output, $seconds);
            }

            throw $error;
        }
    }

    /**
     * @return array{width: int, height: int, image: string, lines: list<array{text: string, score: float, box: list<float>}>}
     */
    protected function read(string $input, string $output): array
    {
        $picture = $output.'.jpg';
        $isPdf = str_starts_with((string) @file_get_contents($input, false, null, 0, 5), '%PDF');

        // a PDF: its first page as a picture (what the box of the check screen is drawn on), when the server can make one
        $asPicture = $isPdf ? $this->pdfPage($input, $picture) : $this->picture($input, $picture);

        if ($asPicture) {
            $page = $this->ask('images:annotate', ['image' => ['content' => base64_encode((string) file_get_contents($picture))]])['fullTextAnnotation']['pages'][0] ?? null;
        } else {
            $answer = $this->ask('files:annotate', ['inputConfig' => ['content' => base64_encode((string) file_get_contents($input)), 'mimeType' => 'application/pdf'], 'pages' => [1]]);
            $page = $answer['responses'][0]['fullTextAnnotation']['pages'][0] ?? null;
        }

        $width = (int) round((float) ($page['width'] ?? 0)) ?: 1654;
        $height = (int) round((float) ($page['height'] ?? 0)) ?: 2339;

        if (! $asPicture) {
            $this->blankPage($picture, $width, $height);
        }

        return ['width' => $width, 'height' => $height, 'image' => basename($picture), 'lines' => $page ? static::lines($page, $width, $height) : []];
    }

    /** One request to Google Vision; its first answer. */
    protected function ask(string $method, array $request): array
    {
        $response = Http::timeout(60)
            ->withHeaders(['X-Goog-Api-Key' => (string) config('og.ocr.google_vision_key')])
            ->post('https://vision.googleapis.com/v1/'.$method, ['requests' => [$request + [
                'features' => [['type' => 'DOCUMENT_TEXT_DETECTION']],
                'imageContext' => ['languageHints' => ['en', 'ms']],
            ]]]);
        $answer = (array) ($response->json('responses.0') ?? []);
        $error = $answer['error']['message'] ?? $response->json('error.message');

        if ($response->failed() || filled($error)) {
            throw new RuntimeException('Google Vision did not read the document: '.($error ?: 'HTTP '.$response->status()));
        }

        return $answer;
    }

    /**
     * The words of a page put together as lines, as PaddleOCR gives them: a line ends where Google ends it, and at a
     * wide gap (two columns of a table on the same height are two lines).
     *
     * @return list<array{text: string, score: float, box: list<float>}>
     */
    public static function lines(array $page, int $width, int $height): array
    {
        $lines = [];
        $upright = [];
        $line = null;
        $close = function () use (&$lines, &$line): void {
            if ($line !== null && trim($line['text']) !== '') {
                $lines[] = ['text' => trim($line['text']), 'score' => round(array_sum($line['scores']) / max(1, count($line['scores'])), 3), 'box' => array_map(fn ($v) => round(max(0, min(1, $v)), 4), $line['box'])];
            }
            $line = null;
        };

        foreach ((array) ($page['blocks'] ?? []) as $block) {
            foreach ((array) ($block['paragraphs'] ?? []) as $paragraph) {
                foreach ((array) ($paragraph['words'] ?? []) as $word) {
                    $box = static::box((array) ($word['boundingBox'] ?? []), $width, $height);
                    $text = '';
                    $break = '';

                    foreach ((array) ($word['symbols'] ?? []) as $symbol) {
                        $text .= (string) ($symbol['text'] ?? '');
                        $break = (string) ($symbol['property']['detectedBreak']['type'] ?? '') ?: $break;
                    }

                    if ($text === '' || $box === null) {
                        continue;
                    }

                    // a narrow column of figures (the QTY of a table) is sometimes read as one word written downwards,
                    // far taller than wide: each of its letters is taken on its own, where it stands
                    if (count((array) $word['symbols']) >= 2 && ($box[3] - $box[1]) * $height > 2.2 * ($box[2] - $box[0]) * $width) {
                        $close();

                        foreach ((array) $word['symbols'] as $symbol) {
                            $at = static::box((array) ($symbol['boundingBox'] ?? []), $width, $height);

                            // a letter Google is fairly sure of only (a guess is left out); it then counts as printed
                            // text for the layout rules, whose line between print and handwriting is PaddleOCR's 0.90
                            if ($at !== null && trim((string) ($symbol['text'] ?? '')) !== '' && (float) ($symbol['confidence'] ?? 0) >= 0.8) {
                                $upright[] = ['text' => trim((string) $symbol['text']), 'score' => max(0.91, round((float) $symbol['confidence'], 3)), 'box' => array_map(fn ($v) => round(max(0, min(1, $v)), 4), $at)];
                            }
                        }

                        continue;
                    }

                    // a gap wider than two and a half times the height of the writing: another column
                    if ($line !== null && ($box[0] - $line['box'][2]) * $width > 2.5 * max(1, ($box[3] - $box[1]) * $height)) {
                        $close();
                    }

                    $line ??= ['text' => '', 'scores' => [], 'box' => $box];
                    $line['text'] .= $text.(in_array($break, ['SPACE', 'SURE_SPACE', 'EOL_SURE_SPACE'], true) ? ' ' : '');
                    $line['scores'][] = (float) ($word['confidence'] ?? 1);
                    $line['box'] = [min($line['box'][0], $box[0]), min($line['box'][1], $box[1]), max($line['box'][2], $box[2]), max($line['box'][3], $box[3])];

                    if (in_array($break, ['EOL_SURE_SPACE', 'LINE_BREAK'], true)) {
                        $close();
                    }
                }

                $close();
            }
        }

        // ... kept only where nothing else was read at that place (the same figure is usually read a second time, well)
        foreach ($upright as $letter) {
            $middle = ($letter['box'][1] + $letter['box'][3]) / 2;
            $taken = false;

            foreach ($lines as $other) {
                if ($middle >= $other['box'][1] && $middle <= $other['box'][3] && $letter['box'][0] < $other['box'][2] + 0.01 && $letter['box'][2] > $other['box'][0] - 0.01) {
                    $taken = true;
                    break;
                }
            }

            if (! $taken) {
                $lines[] = $letter;
            }
        }

        return $lines;
    }

    /** left, top, right, bottom as fractions of the page, from Google's corners (pixels, or fractions for a PDF). */
    private static function box(array $bounds, int $width, int $height): ?array
    {
        $fractions = filled($bounds['normalizedVertices'] ?? null);
        $corners = (array) ($fractions ? $bounds['normalizedVertices'] : ($bounds['vertices'] ?? []));

        if ($corners === []) {
            return null;
        }

        $xs = array_map(fn ($c) => (float) ($c['x'] ?? 0) / ($fractions ? 1 : max(1, $width)), $corners);
        $ys = array_map(fn ($c) => (float) ($c['y'] ?? 0) / ($fractions ? 1 : max(1, $height)), $corners);

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /** The uploaded photo as the page picture: a JPEG, made smaller when very large. */
    protected function picture(string $input, string $picture): bool
    {
        $bytes = (string) file_get_contents($input);
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;

        if ($image === false) {
            // no picture tools on this server: the file as it is
            return file_put_contents($picture, $bytes) !== false;
        }

        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, self::MAX_SIDE / max($w, $h));

        if ($scale < 1) {
            $image = imagescale($image, (int) round($w * $scale), (int) round($h * $scale)) ?: $image;
        }

        // a PNG with a clear background on white
        $page = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));
        imagecopy($page, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return imagejpeg($page, $picture, 88);
    }

    /** A PDF's first page as a picture, with what the server has: pdftoppm, Ghostscript or Imagick. */
    protected function pdfPage(string $input, string $picture): bool
    {
        @unlink($picture);
        $in = escapeshellarg($input);
        $base = substr($picture, 0, -4);

        $commands = [
            'pdftoppm -jpeg -r 300 -f 1 -l 1 -singlefile '.$in.' '.escapeshellarg($base),
            'gs -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=jpeg -r300 -dFirstPage=1 -dLastPage=1 -sOutputFile='.escapeshellarg($picture).' '.$in,
        ];
        // the Python that runs PaddleOCR has PyMuPDF (tools/ocr/pdf_page.py): the server needs nothing more installed
        $python = strtok(trim((string) config('og.ocr.paddle_command')), ' ');

        if (is_string($python) && str_contains(strtolower(basename($python)), 'python')) {
            $commands[] = $python.' '.escapeshellarg(base_path('tools/ocr/pdf_page.py')).' '.$in.' '.escapeshellarg($picture);
        }

        foreach ($commands as $command) {
            try {
                Process::timeout(40)->run($command);
            } catch (Throwable) {
                // that tool is not on this server
            }

            if (is_file($picture) && filesize($picture) > 0) {
                return $this->picture($picture, $picture);
            }
        }

        if (class_exists(\Imagick::class)) {
            try {
                $page = new \Imagick();
                $page->setResolution(300, 300);
                $page->readImage($input.'[0]');
                $page->setImageBackgroundColor('white');
                $page = $page->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
                $page->setImageFormat('jpeg');

                return $page->writeImage($picture);
            } catch (Throwable) {
                // Imagick cannot read a PDF here
            }
        }

        return false;
    }

    /** No picture could be made of the PDF: a white page of its shape, so the check screen still opens. */
    protected function blankPage(string $picture, int $width, int $height): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            return;
        }

        $scale = min(1, 1200 / max($width, $height));
        $page = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));
        imagestring($page, 5, 20, 20, 'The PDF was read. Its page cannot be shown as a picture on this server.', imagecolorallocate($page, 90, 90, 90));
        imagejpeg($page, $picture, 80);
    }

    private function write(string $output, array $data): void
    {
        file_put_contents($output.'.json.tmp', json_encode($data, JSON_UNESCAPED_UNICODE));
        rename($output.'.json.tmp', $output.'.json');
    }
}
