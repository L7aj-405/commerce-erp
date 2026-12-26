<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PUR-04: file attached to a purchasing document (metadata only; the file is on a private disk). Live-only. */
class ProcurementAttachment extends Model
{
    use ScopesToActiveOrganization;

    public const ATTACHABLE_PURCHASE_ORDER = 'purchase_order';

    public const ATTACHABLE_SUPPLIER_CONSULTATION = 'supplier_consultation';

    public const ATTACHABLE_SUPPLIER_QUOTATION = 'supplier_quotation';

    public const ATTACHABLE_PURCHASE_REQUEST = 'purchase_request';

    public const ATTACHABLE_TYPES = [
        self::ATTACHABLE_PURCHASE_ORDER, self::ATTACHABLE_SUPPLIER_CONSULTATION,
        self::ATTACHABLE_SUPPLIER_QUOTATION, self::ATTACHABLE_PURCHASE_REQUEST,
    ];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
