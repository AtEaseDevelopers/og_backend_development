<?php

namespace App\Domains\MasterData\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A supplier (AutoCount creditor). Populated by the AutoCount plugin's "Sync Active Creditors" push; see
 * App\Http\Controllers\Api\Sync\AutoCountSyncController.
 */
class Supplier extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'code', 'company_name', 'name', 'brn', 'tin',
        'email', 'phone', 'phone_2', 'address', 'city', 'postcode', 'area',
        'currency', 'msic_code', 'gst_no', 'sst_registration_no', 'status',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
