<?php

namespace Tests\Feature;

use App\Domains\Integration\Services\GoogleVisionReader;
use App\Domains\Integration\Services\PaddleOcrReader;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Upload Delivery Order read with Google Cloud Vision (user, 24 Dec 2026): on with its API key; its answer becomes the
 * same lines PaddleOCR gives (text, place on the page, score), so the rest of the page works as before.
 */
class GoogleVisionReaderTest extends TestCase
{
    /** A word as Google gives it: its letters, its corners in pixels, and how its last letter ends. */
    private function word(string $text, int $x, int $y, int $w, string $break = 'SPACE', int $h = 20): array
    {
        $symbols = array_map(fn (string $letter) => ['text' => $letter], mb_str_split($text));
        $symbols[count($symbols) - 1]['property'] = ['detectedBreak' => ['type' => $break]];

        return ['confidence' => 0.9, 'symbols' => $symbols, 'boundingBox' => ['vertices' => [['x' => $x, 'y' => $y], ['x' => $x + $w, 'y' => $y], ['x' => $x + $w, 'y' => $y + $h], ['x' => $x, 'y' => $y + $h]]]];
    }

    public function test_the_reader_is_google_when_its_key_is_set(): void
    {
        config(['og.ocr.paddle_command' => null, 'og.ocr.google_vision_key' => null]);
        $this->assertFalse(PaddleOcrReader::enabled());
        $this->assertNotInstanceOf(GoogleVisionReader::class, app(PaddleOcrReader::class));

        config(['og.ocr.google_vision_key' => 'test-key']);
        $this->assertTrue(PaddleOcrReader::enabled());
        $this->assertInstanceOf(GoogleVisionReader::class, app(PaddleOcrReader::class));
    }

    public function test_a_photo_is_sent_to_google_and_comes_back_as_lines(): void
    {
        config(['og.ocr.paddle_command' => null, 'og.ocr.google_vision_key' => 'test-key']);

        $page = ['width' => 1000, 'height' => 1400, 'blocks' => [['paragraphs' => [
            // two lines of one paragraph
            ['words' => [
                $this->word('ACME', 100, 100, 80), $this->word('INDUSTRIES', 190, 100, 160, 'EOL_SURE_SPACE'),
                $this->word('12', 100, 130, 30), $this->word('Jalan', 140, 130, 70), $this->word('Contoh', 220, 130, 90, 'LINE_BREAK'),
            ]],
            // a label and its value far to the right on the same height: two lines, as two columns
            ['words' => [$this->word('D/O', 100, 300, 50), $this->word('No.', 160, 300, 40), $this->word('DO-5521', 700, 300, 110, 'LINE_BREAK')]],
        ]]]];
        Http::fake(['vision.googleapis.com/*' => Http::response(['responses' => [['fullTextAnnotation' => ['pages' => [$page]]]]])]);

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'og-vision-'.uniqid();
        mkdir($dir);
        $photo = imagecreatetruecolor(1000, 1400);
        imagepng($photo, $dir.DIRECTORY_SEPARATOR.'do.png');

        $reader = app(PaddleOcrReader::class);
        $reader->start($dir.DIRECTORY_SEPARATOR.'do.png', $dir.DIRECTORY_SEPARATOR.'read-1');
        $result = $reader->result($dir.DIRECTORY_SEPARATOR.'read-1');

        // the key travels in a header, not in the address; the document as a picture; the document reading asked for
        Http::assertSent(fn ($request) => $request->url() === 'https://vision.googleapis.com/v1/images:annotate'
            && $request->hasHeader('X-Goog-Api-Key', 'test-key')
            && $request['requests'][0]['features'][0]['type'] === 'DOCUMENT_TEXT_DETECTION'
            && filled($request['requests'][0]['image']['content']));

        $this->assertSame(['ACME INDUSTRIES', '12 Jalan Contoh', 'D/O No.', 'DO-5521'], array_column($result['lines'], 'text'));
        $this->assertSame([0.1, 0.0714, 0.35, 0.0857], $result['lines'][0]['box']);
        $this->assertSame(0.9, $result['lines'][0]['score']);
        $this->assertSame([1000, 1400, 'read-1.jpg'], [$result['width'], $result['height'], $result['image']]);
        // the page picture the check screen shows
        $this->assertFileExists($dir.DIRECTORY_SEPARATOR.'read-1.jpg');

        // the lines are what the layout rules read: the DO number beside its label
        $data = app(\App\Domains\Integration\Services\DeliveryOrderLayout::class)->parse($result['lines'], 'do.png');
        $this->assertSame('DO-5521', $data['do_number']);

        array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*'));
        rmdir($dir);
    }

    public function test_a_column_of_figures_read_as_one_sideways_word_is_put_back_in_its_rows(): void
    {
        // the QTY column of a table: "15" and "20" read well, and a word "3526" running down the column - its 3 stands
        // on a row nothing else was read on, its 5 and 2 where 15 and 20 are, its 6 is a guess
        $letter = fn (string $text, int $y, float $sure) => ['text' => $text, 'confidence' => $sure, 'boundingBox' => ['vertices' => [['x' => 100, 'y' => $y], ['x' => 120, 'y' => $y], ['x' => 120, 'y' => $y + 20], ['x' => 100, 'y' => $y + 20]]]];
        $page = ['width' => 1000, 'height' => 1400, 'blocks' => [['paragraphs' => [
            ['words' => [$this->word('15', 100, 440, 25, 'LINE_BREAK')]],
            ['words' => [$this->word('20', 100, 480, 25, 'LINE_BREAK')]],
            ['words' => [[
                'confidence' => 0.7,
                'boundingBox' => ['vertices' => [['x' => 100, 'y' => 400], ['x' => 120, 'y' => 400], ['x' => 120, 'y' => 560], ['x' => 100, 'y' => 560]]],
                'symbols' => [$letter('3', 400, 0.87), $letter('5', 440, 0.6), $letter('2', 480, 0.85), $letter('6', 540, 0.4)],
            ]]],
        ]]]];

        $lines = GoogleVisionReader::lines($page, 1000, 1400);

        $this->assertSame(['15', '20', '3'], array_column($lines, 'text'));
        // on its own row, and counted as printed text by the layout rules
        $this->assertSame([0.1, 0.2857, 0.12, 0.3], $lines[2]['box']);
        $this->assertGreaterThan(0.9, $lines[2]['score']);
    }

    public function test_a_refusal_from_google_is_told_to_the_user(): void
    {
        config(['og.ocr.paddle_command' => null, 'og.ocr.google_vision_key' => 'bad-key']);
        Http::fake(['vision.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid.']], 400)]);

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'og-vision-'.uniqid();
        mkdir($dir);
        imagepng(imagecreatetruecolor(50, 50), $dir.DIRECTORY_SEPARATOR.'do.png');

        $reader = app(PaddleOcrReader::class);
        $reader->start($dir.DIRECTORY_SEPARATOR.'do.png', $dir.DIRECTORY_SEPARATOR.'read-2');

        try {
            $reader->result($dir.DIRECTORY_SEPARATOR.'read-2');
            $this->fail('The refusal was not reported.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('API key not valid.', $error->getMessage());
        }

        array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*'));
        rmdir($dir);
    }
}
