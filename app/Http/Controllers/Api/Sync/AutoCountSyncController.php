<?php

namespace App\Http\Controllers\Api\Sync;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Receipt;
use App\Domains\Integration\Models\SyncLog;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Supplier;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives master-data pushes from the AutoCount plugin (autocount_plugin/). Every request is already past the
 * sync.secret middleware. Debtors become Customers, creditors become Suppliers, both keyed on (company_id, code)
 * so re-syncing updates in place. The ?company_group= query param is the id of one of this app's companies.
 */
class AutoCountSyncController extends Controller
{
    /** Companies the plugin lists in its "sync to…" dropdown. The group is the company id. */
    public function companies(): JsonResponse
    {
        $companies = Company::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(fn (Company $company) => [
                'group' => $company->id,
                'label' => sprintf('%s — %s', $company->code, $company->name),
            ])
            ->values();

        return response()->json($companies);
    }

    public function syncDebtor(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        $created = $updated = 0;

        foreach ($this->rows($request) as $row) {
            $code = trim((string) ($row['AccNo'] ?? ''));
            if ($code === '') {
                continue; // AutoCount AccNo is the key; a row without one can't be matched or re-synced
            }

            // Match on (company_id, code): the same debtor code from a different company's book
            // stays a separate customer. status is left to the column default on create and kept
            // as-is on update (it is a web-only field, not sent by AutoCount).
            $customer = Customer::updateOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                [
                    'branch_id' => $company->branch_id,
                    'company_name' => $this->firstFilled($row['CompanyName'] ?? null, $row['Name'] ?? null, $code),
                    'attention' => $this->str($row['Name'] ?? null),
                    'email' => $this->str($row['EmailAddress'] ?? null),
                    'phone' => $this->str($row['Phone'] ?? null),
                    'phone_2' => $this->str($row['TaxPhone'] ?? null),
                    'brn' => $this->firstFilled($row['identityNo'] ?? null, $row['RegisterNo'] ?? null),
                    'tin' => $this->str($row['TIN'] ?? null),
                    'debtor_type' => $this->str($row['DebtorType'] ?? null),
                    'currency' => $this->str($row['CurrencyCode'] ?? null) ?: 'MYR',
                    'address' => $this->firstFilled($row['Address'] ?? null, $this->joinAddress($row)),
                    'city' => $this->str($row['City'] ?? null),
                    'postcode' => $this->str($row['PostCode'] ?? null),
                    'area' => $this->str($row['AreaCode'] ?? null),
                    'msic_code' => $this->str($row['MSIC'] ?? null),
                    'gst_no' => $this->str($row['GSTRegisterNo'] ?? null),
                    'sst_registration_no' => $this->str($row['SSTRegisterNo'] ?? null),
                ],
            );

            $customer->wasRecentlyCreated ? $created++ : $updated++;
        }

        return $this->done($company, 'customer', $created, $updated);
    }

    public function syncCreditor(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        $created = $updated = 0;

        foreach ($this->rows($request) as $row) {
            $code = trim((string) ($row['AccNo'] ?? ''));
            if ($code === '') {
                continue;
            }

            // Match on (company_id, code), same as debtors. status left to the column default.
            $supplier = Supplier::updateOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                [
                    'branch_id' => $company->branch_id,
                    'company_name' => $this->firstFilled($row['CompanyName'] ?? null, $row['Name'] ?? null, $code),
                    'name' => $this->str($row['Name'] ?? null),
                    'email' => $this->str($row['EmailAddress'] ?? null),
                    'phone' => $this->str($row['Phone'] ?? null),
                    'brn' => $this->firstFilled($row['identityNo'] ?? null, $row['RegisterNo'] ?? null),
                    'tin' => $this->str($row['TIN'] ?? null),
                    'currency' => $this->str($row['CurrencyCode'] ?? null) ?: 'MYR',
                    'address' => $this->firstFilled($row['Address'] ?? null, $this->joinAddress($row)),
                    'city' => $this->str($row['City'] ?? null),
                    'postcode' => $this->str($row['PostCode'] ?? null),
                    'area' => $this->str($row['AreaCode'] ?? null),
                    'msic_code' => $this->str($row['MSIC'] ?? null),
                    'gst_no' => $this->str($row['GSTRegisterNo'] ?? null),
                    'sst_registration_no' => $this->str($row['SSTRegisterNo'] ?? null),
                ],
            );

            $supplier->wasRecentlyCreated ? $created++ : $updated++;
        }

        return $this->done($company, 'supplier', $created, $updated);
    }

    /** The plugin uploads its own diagnostic log lines here so operators' sync issues are visible server-side. */
    public function log(Request $request): JsonResponse
    {
        foreach ((array) $request->input('entries', []) as $entry) {
            $level = strtolower((string) ($entry['level'] ?? 'info'));
            $level = in_array($level, ['debug', 'info', 'warning', 'error'], true) ? $level : 'info';
            Log::log($level, '[AutoCount] '.($entry['message'] ?? ''));
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Queued invoices for the plugin's background pull to create in AutoCount. A Cash Bill maps to a Cash Sale, every
     * other type to a Sales Invoice (created draft where the book allows). Scoped to the company_group, matching on
     * company_id or, for rows without one (some cash bills), the company's branch.
     */
    public function invoicesUnsynced(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);

        $limit = (int) $request->query('limit', 50);
        $limit = ($limit > 0 && $limit <= 200) ? $limit : 50;

        $invoices = Invoice::query()
            ->with(['customer:id,code,company_name', 'lines:id,invoice_id,description,amount'])
            ->where('autocount_sync_status', 'queued')
            ->where(function ($query) use ($company) {
                $query->where('company_id', $company->id)
                    ->orWhere(function ($fallback) use ($company) {
                        $fallback->whereNull('company_id')->where('source_branch_id', $company->branch_id);
                    });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $payload = $invoices->map(fn (Invoice $invoice) => [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'doc_type' => $invoice->autoCountDocType(),   // cash_sale | sales_invoice
            'is_draft' => $invoice->autoCountDraft(),
            'debtor_code' => (string) ($invoice->customer->code ?? ''),
            'debtor_name' => (string) ($invoice->customer->company_name ?? ''),
            'doc_date' => optional($invoice->invoice_date)?->toDateString(),
            'ref' => $invoice->number,
            'currency' => 'MYR',
            'total' => (float) $invoice->total_amount,
            'tax_amount' => (float) $invoice->tax_amount,
            'rounding_amount' => (float) $invoice->rounding_amount,
            'lines' => $invoice->lines->map(fn ($line) => [
                'description' => (string) $line->description,
                'amount' => (float) $line->amount,
            ])->values(),
        ])->values();

        return response()->json($payload);
    }

    /**
     * The plugin reports back what it created: {results:[{id, status:synced|failed, ac_doc_no, error}]}. A synced
     * invoice stores the AutoCount DocNo (shown in the listing's AC Sync column); each result is traced in SyncLog.
     */
    public function markInvoicesSynced(Request $request): JsonResponse
    {
        $synced = $failed = 0;

        foreach ((array) $request->input('results', []) as $result) {
            $invoice = Invoice::query()->find($result['id'] ?? null);
            if (! $invoice) {
                continue;
            }

            $ok = ($result['status'] ?? '') === 'synced';
            $docNo = trim((string) ($result['ac_doc_no'] ?? ''));

            $invoice->forceFill([
                'autocount_sync_status' => $ok ? 'synced' : 'failed',
                'autocount_doc_no' => $ok ? $docNo : $invoice->autocount_doc_no,
            ])->save();

            SyncLog::query()->create([
                'company_id' => $invoice->company_id,
                'source_branch_id' => $invoice->source_branch_id,
                'integration' => 'autocount',
                'document_type' => $invoice->autoCountDocType(),
                'document_id' => $invoice->id,
                'external_ref' => $ok ? $docNo : null,
                'status' => $ok ? 'synced' : 'failed',
                'error_message' => $ok ? null : (string) ($result['error'] ?? ''),
                'synced_at' => $ok ? now() : null,
            ]);

            $ok ? $synced++ : $failed++;
        }

        return response()->json(['ok' => true, 'synced' => $synced, 'failed' => $failed]);
    }

    /**
     * Queued receipts (Official Receipts) for the plugin to create as AutoCount A/R Payments — a debtor receipt that
     * knocks off the invoice it was paid against. invoice_no is the invoice's AutoCount DocNo (so the knock-off finds
     * it), falling back to the web number. Scoped to the company by the receipt's branch or its payment's company.
     */
    public function paymentsUnsynced(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);

        $limit = (int) $request->query('limit', 50);
        $limit = ($limit > 0 && $limit <= 200) ? $limit : 50;

        $receipts = Receipt::query()
            ->with([
                'customer:id,code,company_name',
                'payment:id,invoice_id,method,reference,company_id',
                'payment.invoice:id,number,autocount_doc_no',
            ])
            ->where('autocount_sync_status', 'queued')
            ->where(function ($query) use ($company) {
                $query->where('source_branch_id', $company->branch_id)
                    ->orWhereHas('payment', fn ($payment) => $payment->where('company_id', $company->id));
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $payload = $receipts->map(function (Receipt $receipt) {
            $invoice = $receipt->payment?->invoice;

            return [
                'id' => $receipt->id,
                'number' => $receipt->number,
                'doc_type' => 'ar_payment',
                'debtor_code' => (string) ($receipt->customer->code ?? ''),
                'debtor_name' => (string) ($receipt->customer->company_name ?? ''),
                'amount' => (float) $receipt->amount,
                'date' => optional($receipt->created_at)?->toDateString(),
                'payment_method' => (string) ($receipt->payment->method ?? ''),
                'reference' => (string) ($receipt->payment->reference ?? ''),
                // the invoice the receipt knocks off — the AutoCount DocNo if the invoice was synced, else the web number
                'invoice_no' => (string) ($invoice?->autocount_doc_no ?: ($invoice->number ?? '')),
            ];
        })->values();

        return response()->json($payload);
    }

    /**
     * The plugin reports back the A/R Payments it created: {results:[{id, status, ac_doc_no, error}]}. A synced
     * receipt stores the AutoCount DocNo (shown in the Payment Records AC Sync column); each result is traced in SyncLog.
     */
    public function markPaymentsSynced(Request $request): JsonResponse
    {
        $synced = $failed = 0;

        foreach ((array) $request->input('results', []) as $result) {
            $receipt = Receipt::query()->find($result['id'] ?? null);
            if (! $receipt) {
                continue;
            }

            $ok = ($result['status'] ?? '') === 'synced';
            $docNo = trim((string) ($result['ac_doc_no'] ?? ''));

            $receipt->forceFill([
                'autocount_sync_status' => $ok ? 'synced' : 'failed',
                'autocount_doc_no' => $ok ? $docNo : $receipt->autocount_doc_no,
            ])->save();

            SyncLog::query()->create([
                'source_branch_id' => $receipt->source_branch_id,
                'integration' => 'autocount',
                'document_type' => 'ar_payment',
                'document_id' => $receipt->id,
                'external_ref' => $ok ? $docNo : null,
                'status' => $ok ? 'synced' : 'failed',
                'error_message' => $ok ? null : (string) ($result['error'] ?? ''),
                'synced_at' => $ok ? now() : null,
            ]);

            $ok ? $synced++ : $failed++;
        }

        return response()->json(['ok' => true, 'synced' => $synced, 'failed' => $failed]);
    }

    /**
     * Queued credit notes for the plugin to create as AutoCount Credit Notes — crediting the original invoice (matched
     * by its AutoCount DocNo). One account line carries the note's total. Scoped to the company by company_id or branch.
     */
    public function creditNotesUnsynced(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);

        $limit = (int) $request->query('limit', 50);
        $limit = ($limit > 0 && $limit <= 200) ? $limit : 50;

        $notes = CreditNote::query()
            ->with(['customer:id,code,company_name', 'invoice:id,number,autocount_doc_no'])
            ->where('autocount_sync_status', 'queued')
            ->where(function ($query) use ($company) {
                $query->where('company_id', $company->id)
                    ->orWhere(function ($fallback) use ($company) {
                        $fallback->whereNull('company_id')->where('source_branch_id', $company->branch_id);
                    });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $payload = $notes->map(fn (CreditNote $note) => [
            'id' => $note->id,
            'number' => $note->number,
            'doc_type' => 'credit_note',
            'is_draft' => true,
            'debtor_code' => (string) ($note->customer->code ?? ''),
            'debtor_name' => (string) ($note->customer->company_name ?? ''),
            'date' => optional($note->credit_date)?->toDateString(),
            'ref' => $note->number,
            'currency' => 'MYR',
            'total' => (float) $note->total_amount,
            'tax_amount' => (float) $note->tax_amount,
            'reason' => (string) ($note->reason ?? ''),
            // the invoice this note credits — its AutoCount DocNo if synced, else the web number
            'invoice_no' => (string) ($note->invoice?->autocount_doc_no ?: ($note->invoice->number ?? '')),
            'lines' => [[
                'description' => filled($note->reason) ? $note->reason : ('Credit note '.$note->number),
                'amount' => (float) $note->total_amount,
            ]],
        ])->values();

        return response()->json($payload);
    }

    /** The plugin reports the Credit Notes it created; stores the DocNo in credit_notes.autocount_doc_no + SyncLog. */
    public function markCreditNotesSynced(Request $request): JsonResponse
    {
        $synced = $failed = 0;

        foreach ((array) $request->input('results', []) as $result) {
            $note = CreditNote::query()->find($result['id'] ?? null);
            if (! $note) {
                continue;
            }

            $ok = ($result['status'] ?? '') === 'synced';
            $docNo = trim((string) ($result['ac_doc_no'] ?? ''));

            $note->forceFill([
                'autocount_sync_status' => $ok ? 'synced' : 'failed',
                'autocount_doc_no' => $ok ? $docNo : $note->autocount_doc_no,
            ])->save();

            SyncLog::query()->create([
                'company_id' => $note->company_id,
                'source_branch_id' => $note->source_branch_id,
                'integration' => 'autocount',
                'document_type' => 'credit_note',
                'document_id' => $note->id,
                'external_ref' => $ok ? $docNo : null,
                'status' => $ok ? 'synced' : 'failed',
                'error_message' => $ok ? null : (string) ($result['error'] ?? ''),
                'synced_at' => $ok ? now() : null,
            ]);

            $ok ? $synced++ : $failed++;
        }

        return response()->json(['ok' => true, 'synced' => $synced, 'failed' => $failed]);
    }

    private function resolveCompany(Request $request): Company
    {
        $group = $request->query('company_group');
        $company = $group ? Company::query()->find($group) : null;

        abort_unless($company, 422, 'Unknown company_group.');

        return $company;
    }

    /** The plugin posts a bare JSON array of rows; tolerate a {debtors|creditors|rows: [...]} envelope too. */
    private function rows(Request $request): array
    {
        $all = $request->json()->all();

        if (array_is_list($all)) {
            return $all;
        }

        foreach (['rows', 'debtors', 'creditors', 'data'] as $key) {
            if (is_array($all[$key] ?? null)) {
                return $all[$key];
            }
        }

        return [];
    }

    private function done(Company $company, string $type, int $created, int $updated): JsonResponse
    {
        $total = $created + $updated;

        SyncLog::query()->create([
            'company_id' => $company->id,
            'source_branch_id' => $company->branch_id,
            'integration' => 'autocount',
            'document_type' => $type,
            'status' => 'synced',
            'payload' => compact('created', 'updated', 'total'),
            'synced_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'created' => $created,
            'updated' => $updated,
            'total' => $total,
        ]);
    }

    private function str(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }

    private function firstFilled(mixed ...$values): string
    {
        foreach ($values as $value) {
            $value = trim((string) ($value ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** AutoCount keeps the address across Address1..4; the web stores one line. */
    private function joinAddress(array $row): string
    {
        $parts = array_filter([
            $this->str($row['Address1'] ?? null),
            $this->str($row['Address2'] ?? null),
            $this->str($row['Address3'] ?? null),
            $this->str($row['Address4'] ?? null),
        ], fn (string $part) => $part !== '');

        return implode(', ', $parts);
    }
}
