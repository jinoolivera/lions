<!DOCTYPE html>
<html lang="es"><head><meta charset="UTF-8"><style>
@page { margin: 32px; } body { font-family: DejaVu Sans, sans-serif; color: #202426; font-size: 11px; }
.head { border-bottom: 3px solid #a27d2b; padding-bottom: 15px; margin-bottom: 18px; }
.logo { width: 74px; height: 74px; float: left; margin-right: 15px; }
.brand { font-size: 19px; font-weight: bold; margin-top: 8px; }.gold { color: #8d691c; }
.box { border: 1px solid #d7d1c2; border-radius: 9px; padding: 12px; margin: 12px 0; }
.title { font-size: 16px; font-weight: bold; }.muted { color: #66716b; }.right { text-align: right; }
table { width: 100%; border-collapse: collapse; margin-top: 18px; } th { background: #f4f0e5; color: #51421d; text-align: left; }
th, td { padding: 9px 6px; border-bottom: 1px solid #e8e5dc; } .totals { width: 44%; margin-left: auto; }
.totals td { border: 0; padding: 5px; }.total { font-size: 17px; font-weight: bold; color: #8d691c; }
.footer { margin-top: 30px; border-top: 1px solid #d7d1c2; padding-top: 12px; font-size: 9px; }
.qr { width: 145px; height: 145px; margin-top: 20px; }
</style></head><body>
@php
    $issuer = $document->issuer_snapshot ?: [];
    $customer = $document->customer_snapshot ?: [];
    $rate = $document->tax_base_cents ? ($document->igv_cents / $document->tax_base_cents * 100) : 0;
    $money = fn ($cents) => 'S/ '.number_format($cents / 100, 2, '.', ',');
@endphp
<div class="head"><img class="logo" src="data:image/jpeg;base64,{{ $logo }}"><div class="brand">{{ ($issuer['trade_name'] ?? null) ?: ($issuer['legal_name'] ?? 'U.LIONS') }}</div><div>{{ $issuer['legal_name'] ?? '' }}</div><div>RUC {{ $issuer['ruc'] ?? '' }}</div><div class="muted">{{ $issuer['fiscal_address'] ?? '' }}</div><div style="clear:both"></div></div>
<div class="box"><div class="title">{{ $title }}</div><div class="gold title">{{ $document->series }}-{{ $document->number }}</div><div>Fecha de emisión: {{ $document->issue_date->format('d/m/Y') }}</div><div>Moneda: soles (PEN)</div>@if($reference)<div><strong>Comprobante que modifica:</strong> {{ $reference['label'] }}</div><div><strong>Motivo:</strong> {{ $reference['reason'] }}</div>@endif</div>
<div class="box"><strong>Adquirente:</strong> {{ $customer['name'] ?? 'CLIENTE VARIOS' }}<br><strong>{{ ($customer['tax_id_type'] ?? '') === 'ruc' ? 'RUC' : (($customer['tax_id_type'] ?? '') === 'dni' ? 'DNI' : 'Documento') }}:</strong> {{ ($customer['tax_id'] ?? null) ?: '—' }}<br>@if(!empty($customer['address']))<strong>Dirección:</strong> {{ $customer['address'] }}@endif</div>
<table><thead><tr><th>Descripción</th><th class="right">Cant.</th><th class="right">P. unitario</th><th class="right">Importe</th></tr></thead><tbody>
@foreach($lines as $line)<tr><td>{{ $line->product_name_snapshot }}<br><span class="muted">{{ $line->presentation_name_snapshot }}@if($line->discount_cents) · Descuento {{ $money($line->discount_cents) }}@endif</span></td><td class="right">{{ (float) $line->quantity }}</td><td class="right">{{ $money($line->unit_price_cents) }}</td><td class="right">{{ $money($line->line_total_cents) }}</td></tr>@endforeach
</tbody></table>
<table class="totals"><tr><td>Base imponible</td><td class="right">{{ $money($document->tax_base_cents ?? 0) }}</td></tr><tr><td>IGV ({{ number_format($rate, 2) }} %)</td><td class="right">{{ $money($document->igv_cents ?? 0) }}</td></tr><tr><td class="total">Total</td><td class="right total">{{ $money($document->total_cents) }}</td></tr></table>
@if($document->document_type === 'invoice' && ($document->payment_snapshot['pending_cents'] ?? 0) > 0)<div class="box">Forma de pago: crédito · Saldo {{ $money($document->payment_snapshot['pending_cents']) }} · Vencimiento {{ \Carbon\Carbon::parse($document->payment_snapshot['due_date'])->format('d/m/Y') }}</div>@endif
<div class="footer"><img class="qr" src="data:image/png;base64,{{ $qr }}"><br>{{ $document->environment === 'beta' ? 'DOCUMENTO DE PRUEBA SUNAT BETA · SIN VALIDEZ TRIBUTARIA' : 'Representación impresa del documento electrónico aceptado por SUNAT' }}<br>Respuesta SUNAT: {{ $document->sunat_response_code }} · {{ $document->sunat_message }}<br>Documento de referencia de la venta: {{ $saleNumber }}</div>
</body></html>
