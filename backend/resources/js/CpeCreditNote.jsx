import React, { useEffect, useState } from 'react';
import axios from 'axios';

const errorText = (error) => Object.values(error.response?.data?.errors || {}).flat().join(' ') || error.response?.data?.message || error.message || 'No se pudo completar la operación.';
const money = (cents) => `S/ ${(Number(cents || 0) / 100).toFixed(2)}`;
const reasons = [
    { code: '01', label: 'Anulación de la operación' },
    { code: '06', label: 'Devolución total' },
    { code: '02', label: 'Anulación por error en el RUC', invoiceOnly: true },
];

export default function CpeCreditNote({ sale, document, onDone }) {
    const [open, setOpen] = useState(false);
    const [reasonCode, setReasonCode] = useState('01');
    const [reason, setReason] = useState('');
    const [refundMethod, setRefundMethod] = useState('cash');
    const [sessions, setSessions] = useState([]);
    const [sessionId, setSessionId] = useState('');
    const [operationKey, setOperationKey] = useState(() => crypto.randomUUID());
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [success, setSuccess] = useState(false);
    const saleOpen = !['cancelled', 'returned'].includes(sale.status);
    const refundCents = saleOpen ? Number(sale.paid_cents || 0) : 0;
    const kindName = document.document_type === 'invoice' ? 'factura' : 'boleta';

    useEffect(() => {
        if (!open || refundCents < 1) return;
        axios.get('/api/v1/cash/sessions').then(({ data }) => {
            const own = data.data.filter((session) => Number(session.warehouse_id) === Number(sale.warehouse_id));
            setSessions(own);
            setSessionId((current) => current || (own[0] ? String(own[0].id) : ''));
        }).catch(() => {});
    }, [open, refundCents, sale.warehouse_id]);

    const problem = reason.trim().length < 5 ? 'Describe el motivo (mínimo 5 caracteres).'
        : refundCents > 0 && refundMethod === 'cash' && !sessionId ? 'Abre caja en el almacén de la venta para devolver el efectivo.' : '';

    async function submit() {
        if (!window.confirm(`Se enviará a SUNAT una nota de crédito que anula la ${kindName} ${document.series}-${document.number} por ${money(document.total_cents)}${document.environment === 'beta' ? ' (Beta, sin validez tributaria)' : ''}. Esta acción no se puede deshacer. ¿Continuar?`)) return;
        setBusy(true); setMessage(''); setSuccess(false);
        try {
            const { data } = await axios.post(`/api/v1/sales/${sale.id}/documents/${document.id}/credit-note`, {
                operation_key: operationKey, reason_code: reasonCode, reason: reason.trim(),
                refund_method: refundCents > 0 ? refundMethod : null,
                cash_session_id: refundCents > 0 && refundMethod === 'cash' ? Number(sessionId) : null,
            });
            setMessage(data.message); setSuccess(data.data.status === 'accepted' && data.sale_cancelled);
            setOperationKey(crypto.randomUUID());
            await onDone?.();
        } catch (error) { setMessage(errorText(error)); }
        finally { setBusy(false); }
    }

    if (!open) return <div className="actions"><button type="button" className="button light" onClick={() => setOpen(true)}>Anular {kindName} con nota de crédito</button></div>;

    return <div className="sales-workspace-form cpe-billing-flow">
        <strong>Anular {kindName} {document.series}-{document.number} con nota de crédito</strong>
        <small>La nota de crédito acredita el total del comprobante ({money(document.total_cents)}) y se envía a SUNAT. {saleOpen ? 'Si SUNAT la acepta, la venta se anula: el stock vuelve al almacén y se registra la devolución del dinero.' : 'La venta ya está anulada en Lions; solo se emitirá la nota.'}</small>
        <label>Motivo SUNAT<select value={reasonCode} onChange={(event) => setReasonCode(event.target.value)}>{reasons.filter((item) => !item.invoiceOnly || document.document_type === 'invoice').map((item) => <option key={item.code} value={item.code}>{item.code} · {item.label}</option>)}</select></label>
        <label>Detalle del motivo<input value={reason} onChange={(event) => setReason(event.target.value)} maxLength="250" placeholder="Ej.: el cliente desistió de la compra" /></label>
        {refundCents > 0 && <label>Devolver {money(refundCents)} por<select value={refundMethod} onChange={(event) => setRefundMethod(event.target.value)}><option value="cash">Efectivo</option><option value="card">Tarjeta</option><option value="transfer">Transferencia</option><option value="yape">Yape</option><option value="plin">Plin</option><option value="other">Otro</option></select></label>}
        {refundCents > 0 && refundMethod === 'cash' && <label>Caja<select value={sessionId} onChange={(event) => setSessionId(event.target.value)}><option value="">Sin caja abierta</option>{sessions.map((session) => <option key={session.id} value={session.id}>{session.warehouse?.name || 'Caja'} · esperado {money(session.expected_cents)}</option>)}</select></label>}
        {problem && <small className="alert">{problem}</small>}
        <div className="actions"><button type="button" className="button light" disabled={busy} onClick={() => setOpen(false)}>Cancelar</button><button type="button" className="button" disabled={busy || !!problem} onClick={submit}>{busy ? 'Enviando a SUNAT…' : 'Emitir nota de crédito'}</button></div>
        {message && <div role="status" className={success ? 'success-note' : 'alert'}>{message}</div>}
    </div>;
}
