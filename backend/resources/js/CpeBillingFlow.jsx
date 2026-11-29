import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';

const errorText = (error) => Object.values(error.response?.data?.errors || {}).flat().join(' ') || error.response?.data?.message || error.message || 'No se pudo completar la operación.';

export default function CpeBillingFlow({ sale, customers, sunatMode, sunatSettings, onUpdated }) {
    const [type, setType] = useState(sale.requested_document_type || 'receipt');
    const [customerId, setCustomerId] = useState(sale.customer_id ? String(sale.customer_id) : '');
    const [search, setSearch] = useState('');
    const [remoteCustomers, setRemoteCustomers] = useState([]);
    const [chosenCustomer, setChosenCustomer] = useState(null);
    const [creating, setCreating] = useState(false);
    const [newCustomer, setNewCustomer] = useState({ name: '', tax_id: '', email: '', address: '' });
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [success, setSuccess] = useState(false);
    useEffect(() => {
        if (!search.trim()) { setRemoteCustomers([]); return; }
        let active = true;
        const timer = setTimeout(() => axios.get('/api/v1/customers', { params: { q: search.trim() } }).then(({ data }) => { if (active) setRemoteCustomers(data.data); }).catch(() => {}), 250);
        return () => { active = false; clearTimeout(timer); };
    }, [search]);
    const filtered = useMemo(() => (search.trim() ? remoteCustomers : customers.slice(0, 40)), [customers, remoteCustomers, search]);
    const selected = chosenCustomer && String(chosenCustomer.id) === customerId ? chosenCustomer : customers.find((customer) => String(customer.id) === customerId) || remoteCustomers.find((customer) => String(customer.id) === customerId);
    const needsId = type === 'invoice' || Number(sale.total_cents) > 70000;
    const validCustomer = !needsId || (selected && (type !== 'invoice' || (selected.tax_id_type === 'ruc' && /^\d{11}$/.test(String(selected.tax_id || '')))));
    const canSend = sunatMode === 'integrated' && sunatSettings?.sending_enabled;

    async function saveAndMaybeSend(emit) {
        setBusy(true); setMessage(''); setSuccess(false);
        try {
            let id = customerId || null;
            if (creating) {
                const taxId = newCustomer.tax_id.trim();
                const { data } = await axios.post('/api/v1/customers', {
                    name: newCustomer.name.trim(), tax_id_type: taxId ? (taxId.length === 11 ? 'ruc' : 'dni') : null,
                    tax_id: taxId || null, email: newCustomer.email.trim() || null,
                    address: newCustomer.address.trim() || null, credit_limit_cents: 0,
                });
                id = data.data.id;
                setCustomerId(String(id)); setChosenCustomer(data.data); setCreating(false);
            }
            await axios.patch(`/api/v1/sales/${sale.id}/billing`, { requested_document_type: type, customer_id: id });
            if (emit) {
                const { data } = await axios.post(`/api/v1/sales/${sale.id}/sunat-document`, { document_type: type });
                setMessage(data.data.status === 'accepted' ? `${type === 'invoice' ? 'Factura' : 'Boleta'} ${data.data.series}-${data.data.number} aceptada por SUNAT ${data.data.environment === 'beta' ? 'Beta (sin validez tributaria)' : 'Producción'}.` : `SUNAT respondió: ${data.data.sunat_message || data.data.status}. Revisa el comprobante antes de entregarlo.`);
                setSuccess(data.data.status === 'accepted');
            } else { setMessage('Datos de facturación guardados.'); setSuccess(true); }
            await onUpdated?.();
        } catch (error) { setMessage(errorText(error)); }
        finally { setBusy(false); }
    }

    return <div className="cpe-billing-flow">
        <strong>Emitir boleta o factura desde esta venta</strong>
        <div className="cpe-billing-fields">
            <label>Comprobante<select value={type} onChange={(event) => setType(event.target.value)}><option value="receipt">Boleta</option><option value="invoice">Factura</option></select></label>
            {!creating && <label>Buscar cliente por nombre, DNI o RUC<input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Buscar cliente" /><select value={customerId} onChange={(event) => { setCustomerId(event.target.value); setChosenCustomer(filtered.find((customer) => String(customer.id) === event.target.value) || null); }}><option value="">Venta al público</option>{selected && !filtered.some((customer) => String(customer.id) === customerId) && <option value={selected.id}>{selected.name} · {selected.tax_id}</option>}{filtered.map((customer) => <option key={customer.id} value={customer.id}>{customer.name} · {customer.tax_id || 'sin documento'}</option>)}</select></label>}
        </div>
        <button type="button" className="button light" onClick={() => setCreating(!creating)}>{creating ? 'Elegir cliente existente' : 'Crear cliente rápido'}</button>
        {creating && <div className="cpe-billing-fields"><label>Nombre o razón social<input value={newCustomer.name} onChange={(event) => setNewCustomer({ ...newCustomer, name: event.target.value })} maxLength="180" required /></label><label>DNI o RUC<input value={newCustomer.tax_id} onChange={(event) => setNewCustomer({ ...newCustomer, tax_id: event.target.value.replace(/\D/g, '') })} inputMode="numeric" maxLength="11" placeholder={type === 'invoice' ? 'RUC de 11 dígitos' : 'DNI de 8 dígitos'} /></label><label>Correo para envío<input type="email" value={newCustomer.email} onChange={(event) => setNewCustomer({ ...newCustomer, email: event.target.value })} /></label><label>Dirección<input value={newCustomer.address} onChange={(event) => setNewCustomer({ ...newCustomer, address: event.target.value })} /></label></div>}
        <small>{type === 'invoice' ? 'La factura requiere RUC de 11 dígitos.' : Number(sale.total_cents) > 70000 ? 'Esta boleta requiere identificar al comprador.' : 'La boleta puede emitirse a venta al público para este importe.'} Los precios de la venta ya incluyen IGV; el PDF mostrará base e IGV desglosados.</small>
        <div className="actions"><button type="button" className="button light" disabled={busy || (creating && !newCustomer.name.trim()) || (!creating && !validCustomer)} onClick={() => saveAndMaybeSend(false)}>Guardar comprador</button><button type="button" className="button" disabled={busy || !canSend || (creating && (!newCustomer.name.trim() || (needsId && newCustomer.tax_id.length !== (type === 'invoice' ? 11 : 8)))) || (!creating && !validCustomer)} onClick={() => saveAndMaybeSend(true)}>{busy ? 'Procesando…' : `Emitir ${type === 'invoice' ? 'factura' : 'boleta'} ${sunatSettings?.environment === 'beta' ? '· Beta' : ''}`}</button></div>
        {!canSend && <small>{sunatSettings?.environment === 'production' ? 'Configura SOL, certificado y pruebas aceptadas en Beta antes de habilitar Producción.' : 'Activa la emisión integrada en Facturación Perú para enviar a SUNAT Beta.'}</small>}
        {message && <div role="status" className={success ? 'success-note' : 'alert'}>{message}</div>}
    </div>;
}
