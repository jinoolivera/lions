import React from 'react';
import CustomerPicker, { taxLabel } from './CustomerPicker';

const money = (cents) => `S/ ${(Number(cents || 0) / 100).toFixed(2)}`;
const methods = [['cash', 'Efectivo'], ['yape', 'Yape'], ['plin', 'Plin'], ['card', 'Tarjeta'], ['transfer', 'Transferencia'], ['other', 'Otro']];

/**
 * Explains, in one sentence, why the sale cannot be confirmed yet.
 */
export function checkoutProblem({ hasCash, cartLength, totalCents, paidCents, customer, documentType }) {
    if (!hasCash) return 'Abre caja para cobrar.';
    if (!cartLength) return 'Agrega productos al carrito.';
    if (paidCents > totalCents) return 'El importe pagado supera el total.';
    if (paidCents < totalCents && !customer) return 'Para dejar saldo a crédito elige un cliente.';
    if (documentType === 'invoice' && !(customer?.tax_id_type === 'ruc' && /^\d{11}$/.test(String(customer?.tax_id || '')))) return 'La factura requiere un cliente con RUC de 11 dígitos.';
    if (documentType === 'receipt' && totalCents > 70000 && !customer?.tax_id) return 'Boleta mayor a S/ 700: el cliente debe tener DNI o RUC.';
    return '';
}

export default function SaleCheckout({ lines, totalCents, paidCents, documentType, setDocumentType, customers, customer, setCustomer, onCustomerCreated, suggestedName, payments, setPayments, dueDate, setDueDate, today, cashReceived, setCashReceived, emitNow, setEmitNow, canEmit, sunatEnvironment }) {
    const single = payments.length === 1;
    const balance = Math.max(0, totalCents - paidCents);
    const received = Math.round(Number(cashReceived || 0) * 100);
    const change = single && payments[0].method === 'cash' && received > 0 ? received - paidCents : null;
    const updatePayment = (index, patch) => setPayments((rows) => rows.map((row, i) => i === index ? { ...row, ...patch } : row));
    const pickCustomer = (chosen) => {
        setCustomer(chosen);
        if (chosen?.tax_id_type === 'ruc') setDocumentType('invoice');
        else if (documentType === 'invoice') setDocumentType('receipt');
    };
    const docName = documentType === 'invoice' ? 'factura' : 'boleta';

    return <div className="checkout">
        <section className="checkout-summary">
            <strong>Resumen</strong>
            {lines.map((line) => <div className="checkout-line" key={line.key}><span>{line.name}<small>{line.detail}</small></span><strong>{money(line.totalCents)}</strong></div>)}
            <div className="checkout-total"><span>Total</span><strong>{money(totalCents)}</strong></div>
        </section>

        <div className="checkout-steps">
            <section className="checkout-step">
                <h3><span>1</span>Cliente</h3>
                <CustomerPicker customers={customers} value={customer?.id || null} onChange={pickCustomer} onCreated={onCustomerCreated} suggestedName={suggestedName} showCredit={balance > 0} />
            </section>

            <section className="checkout-step">
                <h3><span>2</span>Comprobante</h3>
                <div className="segmented" role="group" aria-label="Comprobante">
                    <button type="button" className={documentType === 'receipt' ? 'active' : ''} onClick={() => setDocumentType('receipt')}>Boleta</button>
                    <button type="button" className={documentType === 'invoice' ? 'active' : ''} onClick={() => setDocumentType('invoice')}>Factura</button>
                </div>
                <small className="muted">{documentType === 'invoice' ? `A nombre de ${customer?.name || '— elige un cliente con RUC'}${customer?.tax_id ? ` · ${taxLabel(customer)}` : ''}.` : customer ? `A nombre de ${customer.name} · ${taxLabel(customer)}.` : totalCents > 70000 ? 'Mayor a S/ 700: identifica al cliente con DNI o RUC.' : 'Puede emitirse a público general.'}</small>
                {canEmit && <label className="checkout-check"><input type="checkbox" checked={emitNow} onChange={(event) => setEmitNow(event.target.checked)} /> Emitir {docName} electrónica al confirmar{sunatEnvironment === 'beta' ? ' (SUNAT Beta, prueba)' : ''}</label>}
            </section>

            <section className="checkout-step">
                <h3><span>3</span>Pago</h3>
                {payments.map((payment, index) => <div className="checkout-payment" key={index}>
                    <div className="chips" role="group" aria-label="Medio de pago">{methods.map(([method, label]) => <button type="button" key={method} className={payment.method === method ? 'active' : ''} onClick={() => updatePayment(index, { method })}>{label}</button>)}</div>
                    <div className="checkout-payment-fields">
                        <label>Importe S/<input type="number" min="0" step="0.01" value={payment.amount} onChange={(event) => updatePayment(index, { amount: event.target.value, automatic: false })} /></label>
                        {payment.method !== 'cash' && <label>Referencia<input maxLength="120" placeholder="N.º de operación" value={payment.reference} onChange={(event) => updatePayment(index, { reference: event.target.value })} /></label>}
                        {single && payment.method === 'cash' && <label>Recibido S/<input type="number" min="0" step="0.10" placeholder="Opcional" value={cashReceived} onChange={(event) => setCashReceived(event.target.value)} /></label>}
                        {index > 0 && <button type="button" className="icon-btn" aria-label="Quitar medio de pago" onClick={() => setPayments((rows) => rows.filter((_, i) => i !== index))}>×</button>}
                    </div>
                </div>)}
                {change !== null && <div className={`checkout-change ${change < 0 ? 'negative' : ''}`}>{change < 0 ? `Faltan ${money(-change)}` : `Vuelto ${money(change)}`}</div>}
                <div className="checkout-payment-actions"><button type="button" className="link-button" disabled={payments.length >= 10} onClick={() => setPayments((rows) => [...rows, { method: 'yape', amount: (balance / 100).toFixed(2), reference: '', automatic: false }])}>＋ Pagar con otro medio</button><span>Pagado {money(paidCents)}{balance > 0 ? ` · Saldo a crédito ${money(balance)}` : ''}</span></div>
                {balance > 0 && customer && <label className="checkout-due">Vencimiento del saldo<input type="date" min={today} value={dueDate} onChange={(event) => setDueDate(event.target.value)} /></label>}
            </section>
        </div>
    </div>;
}
