<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleDocumentAdjustment extends Model
{
    protected $appends = ['has_pdf'];

    protected $hidden = ['pdf_path', 'xml_path', 'cdr_path'];

    protected $fillable = ['sale_document_id', 'user_id', 'adjustment_type', 'series', 'number', 'issue_date', 'total_cents', 'issued_via', 'status', 'reason', 'pdf_path', 'environment', 'reason_code', 'xml_path', 'cdr_path', 'sunat_response_code', 'sunat_message', 'sent_at', 'issuer_snapshot', 'customer_snapshot', 'tax_base_cents', 'igv_cents', 'sale_return_id'];

    protected function casts(): array
    {
        return ['issue_date' => 'date:Y-m-d', 'total_cents' => 'integer', 'sent_at' => 'immutable_datetime', 'issuer_snapshot' => 'array', 'customer_snapshot' => 'array', 'tax_base_cents' => 'integer', 'igv_cents' => 'integer'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(SaleDocument::class, 'sale_document_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getHasPdfAttribute(): bool
    {
        return (bool) $this->pdf_path || ($this->issued_via === 'see_contributor' && $this->status === 'accepted');
    }
}
