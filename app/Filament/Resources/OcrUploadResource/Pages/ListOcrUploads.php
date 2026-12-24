<?php

namespace App\Filament\Resources\OcrUploadResource\Pages;

use App\Domains\Quotation\Actions\ApproveOcrQuotation;
use App\Domains\Quotation\Actions\ProcessOcrUpload;
use App\Domains\Quotation\Models\OcrUpload;
use App\Filament\Resources\OcrUploadResource;
use App\Support\CurrentCompany;
use App\Support\OcrQuotationData;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListOcrUploads extends ListRecords
{
    use HasExcelColumnFilters;

    use WithFileUploads;

    protected static string $resource = OcrUploadResource::class;

    protected static string $view = 'filament.resources.ocr-upload-resource.pages.list-ocr-uploads';

    public $uploadFile;

    public ?int $selectedUploadId = null;

    public ?int $awaitingExtractionId = null;

    /** The upload being read with PaddleOCR (the page waits and asks every few seconds), and when it started. */
    public ?int $readingId = null;

    public ?int $readingSince = null;

    /** The upload read, shown to be checked before Create order opens: its fields, and the box of the note. */
    public ?int $reviewId = null;

    /** @var array<string, string> */
    public array $review = ['customer_name' => '', 'consignee_name' => '', 'consignee_phone' => '', 'address' => '', 'do_number' => '', 'quantity' => '', 'note' => ''];

    /**
     * The rows of the DO's item table (user, 19 Dec 2026), one item a row, to be checked: empty when no table was
     * found - then the Quantity and Description of the handwritten note are used, as before.
     *
     * @var list<array{item_name: string, quantity: string}>
     */
    public array $reviewItems = [];

    /** The consignor / consignee read off the Delivery Order that Master Data does not have: asked about before Create order opens. */
    public array $newParties = [];

    /** @var list<float> left, top, width, height of the box as fractions of the page */
    public array $reviewArea = [0.15, 0.45, 0.7, 0.22];

    public string $verifyCustomerName = '';

    public string $verifyDeliveryAddress = '';

    /** @var list<array{description: string, quantity: string, rate: string}> */
    public array $verifyLines = [];

    public function getHeading(): string
    {
        return 'OCR Quotation Processing';
    }

    public function getSubheading(): ?string
    {
        // no text under the page title (user, 28 Oct 2026)
        return null;
    }

    /** @return array<string, mixed>|null */
    public function getVerificationData(): ?array
    {
        if (! $this->selectedUploadId) {
            return null;
        }

        $upload = $this->findUpload($this->selectedUploadId);

        if (! $upload) {
            return null;
        }

        return app(OcrQuotationData::class)->verificationPanel($upload);
    }

    /** @return list<array<string, mixed>> */
    public function getQueueRows(): array
    {
        return app(OcrQuotationData::class)->queueRows()->all();
    }

    public function hasExtractingUploads(): bool
    {
        return app(OcrQuotationData::class)->hasExtractingUploads();
    }

    public function pollExtractionQueue(): void
    {
        if (! $this->awaitingExtractionId) {
            return;
        }

        $upload = $this->findUpload($this->awaitingExtractionId);

        if (! $upload) {
            $this->awaitingExtractionId = null;

            return;
        }

        if (in_array($upload->status, ['pending_review', 'draft'], true)) {
            $this->awaitingExtractionId = null;
            $this->openVerification((int) $upload->id);

            Notification::make()
                ->title('Extraction complete')
                ->body('Review the extracted fields before creating the quotation.')
                ->success()
                ->send();

            return;
        }

        if ($upload->status === 'failed') {
            Notification::make()
                ->title('Extraction failed')
                ->body($upload->extracted_data['error'] ?? $upload->review_notes ?? 'Unable to extract this document.')
                ->danger()
                ->send();

            $this->awaitingExtractionId = null;
        }
    }

    public function processUpload(): void
    {
        $this->validate([
            'uploadFile' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        try {
            /** @var TemporaryUploadedFile $file */
            $file = $this->uploadFile;
            $upload = app(ProcessOcrUpload::class)->execute(
                $file,
                auth()->user(),
                CurrentCompany::branchId() ?? auth()->user()?->defaultBranch()?->id,
                queue: false,
            );

            // with PaddleOCR (user, 2 Dec 2026): a scan or a photo is read in the background (about a minute), the
            // page waits, then shows what was read on the photo to check before Create order opens
            if (\App\Domains\Integration\Services\PaddleOcrReader::enabled()) {
                $disk = \Illuminate\Support\Facades\Storage::disk('local');
                app(\App\Domains\Integration\Services\PaddleOcrReader::class)->start($disk->path($upload->file_path), $disk->path('ocr-uploads/read-'.$upload->id));
                $this->uploadFile = null;
                $this->reviewId = null;
                $this->readingId = (int) $upload->id;
                $this->readingSince = time();

                // Google Vision has answered already: the check screen at once, without the wait
                if (\App\Domains\Integration\Services\GoogleVisionReader::active()) {
                    $this->pollReading();
                }

                return;
            }

            // the customer's Delivery Order is read at once (user, 26 Nov 2026), then Create order opens filled with
            // what was found - the customer, the consignee and address, the DO number and the goods - to check and save
            $upload = app(\App\Domains\Quotation\Actions\RunOcrExtraction::class)->execute($upload);
            $this->uploadFile = null;

            $this->redirect(\App\Filament\Pages\CreateOrder::getUrl(['from_do' => $upload->id]), navigate: false);
        } catch (Throwable $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }

    /** Asked every few seconds while a Delivery Order is being read: its result, when it is there. */
    public function pollReading(): void
    {
        $upload = $this->findUpload($this->readingId);

        if (! $upload) {
            $this->readingId = null;

            return;
        }

        try {
            $result = app(\App\Domains\Integration\Services\PaddleOcrReader::class)->result(\Illuminate\Support\Facades\Storage::disk('local')->path('ocr-uploads/read-'.$upload->id));

            if ($result === null) {
                if (time() - (int) $this->readingSince > 300) {
                    throw new \RuntimeException('The Delivery Order was not read within 5 minutes. Try again, or create the order by hand.');
                }

                return;
            }

            $data = app(\App\Domains\Integration\Services\DeliveryOrderLayout::class)->parse((array) ($result['lines'] ?? []), (string) $upload->file_path);
            $upload->update(['extracted_data' => $data + ['progress_message' => 'Read'], 'status' => 'pending_review', 'review_notes' => null]);
            $this->readingId = null;
            $this->reviewId = (int) $upload->id;
            $this->review = [
                'customer_name' => (string) $data['customer_name'], 'consignee_name' => (string) $data['consignee_name'],
                'consignee_phone' => (string) $data['consignee_phone'], 'address' => (string) $data['deliver_to_address'],
                'do_number' => (string) $data['do_number'], 'quantity' => (string) $data['quantity'], 'note' => (string) $data['note'],
            ];
            $this->reviewArea = array_map('floatval', (array) ($data['areas']['note'] ?? $this->reviewArea));
            $this->reviewItems = ($data['items_from'] ?? '') === 'table' ? static::itemRows((array) $data['lines']) : [];

            // no check screen any more (client, 24 Dec 2026): Create order opens at once, filled with what was read,
            // and is where it is checked. A consignor or consignee that is not in Master Data is asked about first
            // (client, 24 Dec 2026): add it there, or go on without
            $this->newParties = $this->partiesNotSaved();

            if ($this->newParties === []) {
                $this->openOrderFromReview();
            }
        } catch (Throwable $exception) {
            $upload->update(['status' => 'failed', 'review_notes' => $exception->getMessage()]);
            $this->readingId = null;
            Notification::make()->title($exception->getMessage())->danger()->persistent()->send();
        }
    }

    /**
     * "Read inside the box": the piece of the page inside the box, cut out by the browser, is read again - the note
     * written by hand, read better alone and larger. What is read goes in the Description, a quantity found in it in
     * the Quantity; both stay free to type.
     *
     * @param  list<float>  $area
     */
    public function readBox(string $image, array $area): void
    {
        $upload = $this->findUpload($this->reviewId);

        if (! $upload || ! preg_match('#^data:image/(jpeg|png);base64,#', $image)) {
            return;
        }

        $bytes = base64_decode((string) substr($image, strpos($image, ',') + 1), true);

        // a piece of a page is small: anything large is not what the page sends
        if ($bytes === false || strlen($bytes) > 6 * 1024 * 1024 || @getimagesizefromstring($bytes) === false) {
            Notification::make()->title('That piece of the page could not be used.')->danger()->send();

            return;
        }

        try {
            $disk = \Illuminate\Support\Facades\Storage::disk('local');
            $disk->put('ocr-uploads/box-'.$upload->id.'.jpg', $bytes);
            $result = app(\App\Domains\Integration\Services\PaddleOcrReader::class)->run($disk->path('ocr-uploads/box-'.$upload->id.'.jpg'), $disk->path('ocr-uploads/boxread-'.$upload->id));
            $layout = app(\App\Domains\Integration\Services\DeliveryOrderLayout::class);
            $text = $layout->text((array) ($result['lines'] ?? []));
            // the box put around the item table: its rows are the items
            $rows = static::itemRows($layout->tableItems((array) ($result['lines'] ?? [])));
            $this->reviewArea = array_map(fn ($v) => round(max(0, min(1, (float) $v)), 4), array_slice(array_values($area), 0, 4));

            if ($text === '') {
                Notification::make()->title('Nothing could be read inside the box. Type the quantity and description.')->warning()->send();

                return;
            }

            if ($rows !== []) {
                $this->reviewItems = $rows;
                Notification::make()->title(count($rows).' item'.(count($rows) === 1 ? '' : 's').' read from the table')->success()->send();

                return;
            }

            $this->review['note'] = $text;
            $this->review['quantity'] = $layout->quantityIn($text) ?: $this->review['quantity'];
            Notification::make()->title('Read: '.mb_substr($text, 0, 80))->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }

    /**
     * The consignor (the company of the letterhead) and the consignee read off the Delivery Order that Master Data
     * does not have: no customer and no saved consignor / consignee of that name.
     *
     * @return list<array{role: string, name: string, address: string, phone: string}>
     */
    protected function partiesNotSaved(): array
    {
        $consignor = trim((string) ($this->review['customer_name'] ?? ''));
        $consignee = trim((string) ($this->review['consignee_name'] ?? ''));
        $known = fn (string $name) => \App\Filament\Pages\CreateOrder::customerByName($name) || \App\Filament\Pages\CreateOrder::savedPartyByName($name);
        $new = [];

        if ($consignor !== '' && ! $known($consignor)) {
            $new[] = ['role' => 'consignor', 'name' => $consignor, 'address' => '', 'phone' => ''];
        }

        if ($consignee !== '' && mb_strtolower($consignee) !== mb_strtolower($consignor) && ! \App\Filament\Pages\CreateOrder::savedPartyByName($consignee)) {
            $new[] = ['role' => 'consignee', 'name' => $consignee, 'address' => trim((string) ($this->review['address'] ?? '')), 'phone' => trim((string) ($this->review['consignee_phone'] ?? ''))];
        }

        return $new;
    }

    /**
     * The answer to "add to Master Data?": yes adds each as a consignor / consignee (the consignee with the address
     * read, its postcode, city and state apart, and its telephone), then Create order opens and picks them; no opens
     * Create order with the names and the address as read.
     */
    public function answerNewParties(bool $create): void
    {
        if ($create && $this->findUpload($this->reviewId)) {
            foreach ($this->newParties as $party) {
                // someone added it meanwhile: not a second time
                if (\App\Filament\Pages\CreateOrder::savedPartyByName((string) $party['name'])) {
                    continue;
                }

                $apart = $party['address'] !== '' ? \App\Filament\Pages\CreateOrder::addressApart($party['address']) : null;

                \App\Domains\MasterData\Models\ConsignorConsignee::query()->create([
                    'company_id' => CurrentCompany::id(),
                    'name' => mb_substr((string) $party['name'], 0, 255),
                    'type' => $party['role'],
                    'address' => ($apart[0] ?? $party['address']) ?: null,
                    'postcode' => ($apart[1] ?? '') ?: null,
                    'city' => ($apart[2] ?? '') ?: null,
                    'state' => ($apart[3] ?? '') ?: null,
                    'phone' => $party['phone'] !== '' ? mb_substr((string) $party['phone'], 0, 50) : null,
                    'is_active' => true,
                ]);
            }
        }

        $this->newParties = [];
        $this->openOrderFromReview();
    }

    /** "Open Create order": what is in the boxes now (read, or corrected by the user) fills the order. */
    public function openOrderFromReview(): void
    {
        $upload = $this->findUpload($this->reviewId);

        if (! $upload) {
            return;
        }

        $review = array_map(fn ($value) => trim((string) $value), $this->review);
        $quantity = is_numeric($review['quantity']) && (float) $review['quantity'] > 0 ? (float) $review['quantity'] : null;
        // the item rows as they are now on the page (a row with no description is left out)
        $items = collect($this->reviewItems)
            ->filter(fn ($row) => is_array($row) && trim((string) ($row['item_name'] ?? '')) !== '')
            ->map(fn (array $row) => ['item_name' => trim((string) $row['item_name']), 'quantity' => is_numeric($row['quantity'] ?? null) && (float) $row['quantity'] > 0 ? (float) $row['quantity'] : 1, 'unit_price' => 0, 'line_total' => 0])
            ->values()->all();

        $upload->update(['extracted_data' => array_merge((array) $upload->extracted_data, [
            'customer_name' => $review['customer_name'],
            'consignee_name' => $review['consignee_name'],
            'consignee_phone' => $review['consignee_phone'],
            'deliver_to_address' => $review['address'],
            'delivery_address' => $review['address'],
            'do_number' => $review['do_number'],
            'quantity' => $review['quantity'],
            'note' => $review['note'],
            'areas' => ['note' => $this->reviewArea],
            'items_from' => $items !== [] ? 'table' : 'note',
            'lines' => $items !== [] ? $items : ($review['note'] !== '' || $quantity !== null
                ? [['item_name' => $review['note'] !== '' ? $review['note'] : 'Goods', 'quantity' => $quantity ?? 1, 'unit_price' => 0, 'line_total' => 0]]
                : []),
        ])]);

        $this->redirect(\App\Filament\Pages\CreateOrder::getUrl(['from_do' => $upload->id]), navigate: false);
    }

    /** The table's rows as the page's item rows: the description (its unit after it) and the quantity. */
    public static function itemRows(array $lines): array
    {
        return array_values(array_map(fn (array $line) => [
            'item_name' => trim((string) ($line['item_name'] ?? '').(filled($line['uom'] ?? null) ? ' ('.$line['uom'].')' : '')),
            'quantity' => rtrim(rtrim(number_format((float) ($line['quantity'] ?? 1), 2, '.', ''), '0'), '.'),
        ], array_filter($lines, 'is_array')));
    }

    public function addReviewItem(): void
    {
        $this->reviewItems[] = ['item_name' => '', 'quantity' => '1'];
    }

    public function removeReviewItem(int $index): void
    {
        unset($this->reviewItems[$index]);
        $this->reviewItems = array_values($this->reviewItems);
    }

    /** "Upload another": back to the upload box. */
    public function cancelReview(): void
    {
        $this->newParties = [];
        $this->reviewItems = [];
        $this->reviewId = $this->readingId = null;
    }

    public function openVerification(int $uploadId): void
    {
        $upload = $this->findUpload($uploadId);

        if (! $upload) {
            return;
        }

        if ($upload->status === 'extracting') {
            $this->awaitingExtractionId = $uploadId;

            Notification::make()
                ->title('Extraction in progress')
                ->body('Please wait while the document is processed.')
                ->info()
                ->send();

            return;
        }

        if (! in_array($upload->status, ['pending_review', 'draft'], true)) {
            Notification::make()
                ->title('Not ready for review')
                ->body(match ($upload->status) {
                    'failed' => $upload->extracted_data['error'] ?? 'Extraction failed for this document.',
                    'approved' => 'This upload has already been converted into a quotation.',
                    default => 'This upload is not available for verification.',
                })
                ->warning()
                ->send();

            return;
        }

        $panel = app(OcrQuotationData::class)->verificationPanel($upload);

        $this->selectedUploadId = $uploadId;
        $this->verifyCustomerName = $panel['customer_name'];
        $this->verifyDeliveryAddress = $panel['delivery_address'];
        $this->verifyLines = $panel['lines'] ?: [['description' => '', 'quantity' => '1', 'rate' => '0.00']];
    }

    public function closeVerification(): void
    {
        $this->selectedUploadId = null;
        $this->verifyCustomerName = '';
        $this->verifyDeliveryAddress = '';
        $this->verifyLines = [];
    }

    public function addVerifyLine(): void
    {
        $this->verifyLines[] = ['description' => '', 'quantity' => '1', 'rate' => '0.00'];
    }

    public function removeVerifyLine(int $index): void
    {
        if (count($this->verifyLines) <= 1) {
            return;
        }

        unset($this->verifyLines[$index]);
        $this->verifyLines = array_values($this->verifyLines);
    }

    public function saveDraft(): void
    {
        $upload = $this->findUpload($this->selectedUploadId);

        if (! $upload) {
            return;
        }

        $upload->update([
            'extracted_data' => app(OcrQuotationData::class)->mergeVerification(
                $upload->extracted_data ?? [],
                $this->verificationPayload(),
            ),
            'status' => 'draft',
            'review_notes' => 'Saved as draft during OCR verification',
        ]);

        Notification::make()->title('Draft saved')->success()->send();
    }

    public function rescanDocument(): void
    {
        $upload = $this->findUpload($this->selectedUploadId);

        if (! $upload) {
            return;
        }

        try {
            app(ProcessOcrUpload::class)->reprocess($upload);
            $this->awaitingExtractionId = (int) $upload->id;
            $this->closeVerification();

            Notification::make()
                ->title('Re-scan queued')
                ->body('The document is being extracted again.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }

    public function verifyAndCreateQuote(): void
    {
        $upload = $this->findUpload($this->selectedUploadId);

        if (! $upload) {
            return;
        }

        $payload = $this->verificationPayload();

        try {
            $upload = app(ApproveOcrQuotation::class)->execute($upload, $payload, auth()->user());

            Notification::make()
                ->title('Quotation created')
                ->body($upload->quotation?->number ?? 'Draft quotation created from OCR.')
                ->success()
                ->send();

            $this->closeVerification();
        } catch (Throwable $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }

    /** @return array<string, mixed> */
    protected function verificationPayload(): array
    {
        return [
            'customer_name' => $this->verifyCustomerName,
            'delivery_address' => $this->verifyDeliveryAddress,
            'lines' => $this->verifyLines,
        ];
    }

    protected function findUpload(?int $uploadId): ?OcrUpload
    {
        if (! $uploadId) {
            return null;
        }

        $query = OcrUpload::query()->whereKey($uploadId);

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->first();
    }
}
