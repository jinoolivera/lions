<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleDocumentAttempt extends Model
{
    protected $fillable = ['sale_document_id', 'status', 'response_code', 'message', 'xml_path', 'cdr_path', 'attempted_at'];

    protected $hidden = ['xml_path', 'cdr_path'];

    protected function casts(): array
    {
        return ['attempted_at' => 'immutable_datetime'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(SaleDocument::class, 'sale_document_id');
    }
}
