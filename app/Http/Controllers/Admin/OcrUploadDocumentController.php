<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Quotation\Models\OcrUpload;
use App\Http\Controllers\Controller;
use App\Support\CurrentCompany;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OcrUploadDocumentController extends Controller
{
    public function __invoke(\Illuminate\Http\Request $request): StreamedResponse
    {
        // by its id: the route also carries {tenant}, so {ocrUpload} is not the first argument (it crashed, 18 Dec 2026)
        $ocrUpload = $request->route('ocrUpload');
        $ocrUpload = $ocrUpload instanceof OcrUpload ? $ocrUpload : OcrUpload::query()->findOrFail((int) $ocrUpload);

        if ($companyId = CurrentCompany::id()) {
            abort_unless((int) $ocrUpload->company_id === (int) $companyId, 404);
        }

        abort_unless(Storage::disk('local')->exists($ocrUpload->file_path), 404);

        return Storage::disk('local')->response(
            $ocrUpload->file_path,
            $ocrUpload->original_filename ?: basename($ocrUpload->file_path),
        );
    }

    /** The page as the reader saw it (a PDF's first page as a picture): what the box is drawn on. */
    public function page(\Illuminate\Http\Request $request): StreamedResponse
    {
        // by its id: the route's {ocrUpload} reaches this method as text, not as the record
        $ocrUpload = $request->route('ocrUpload');
        $ocrUpload = $ocrUpload instanceof OcrUpload ? $ocrUpload : OcrUpload::query()->findOrFail((int) $ocrUpload);

        if ($companyId = CurrentCompany::id()) {
            abort_unless((int) $ocrUpload->company_id === (int) $companyId, 404);
        }

        $path = 'ocr-uploads/read-'.$ocrUpload->id.'.jpg';
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'delivery-order-'.$ocrUpload->id.'.jpg', ['Cache-Control' => 'private, max-age=600']);
    }
}
