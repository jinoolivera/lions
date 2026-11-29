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
    const tpvName = !sale.customer_id && sale.customer_name ? sale.customer_name : '';
    const [newCustomer, setNewCustomer] = useState({ name: tpvName, tax_id: '', email: '', address: '' });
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
    const saleCustomer = sale.customer && String(sale.customer.id) === customerId ? sale.customer : null;
    const selected = (chosenCustomer && String(chosenCustomer.id) === customerId ? chosenCustomer : null) || customers.find((customer) => String(customer.id) === customerId) || remoteCustomers.find((customer) => String(customer.id) === customerId) || saleCustomer;
    const needsId = type === 'invoice' || Number(sale.total_cents) > 70000;
    const hasRuc = (customer) => customer?.tax_id_type === 'ruc' && /^\d{11}$/.test(String(customer?.tax_id || ''));
    const newTaxId = newCustomer.tax_id.trim();
    const existingProblem = type === 'invoice'
        ? (!selected ? 'Elige o crea un cliente con RUC para la factura.' : !hasRuc(selected) ? `${selected.name} no tiene RUC de 11 dígitos registrado.` : '')
        : needsId ? (!selected ? 'La boleta mayor a S/ 700 requiere elegir o crear un cliente identificado.' : !selected.tax_id ? `${selected.name} no tiene DNI o RUC registrado; complétalo en Clientes o crea uno con documento.` : '') : '';
    const newProblem = !newCustomer.name.trim() ? 'Escribe el nombre o razón social del cliente.'
        : newTaxId && ![8, 11].includes(newTaxId.length) ? 'El documento debe ser DNI de 8 dígitos o RUC de 11.'
        : type === 'invoice' && newTaxId.length !== 11 ? 'La factura requiere RUC de 11 dígitos.'
        : needsId && !newTaxId ? 'La boleta mayor a S/ 700 requiere DNI o RUC.' : '';
    const problem = creating ? newProblem : existingProblem;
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
        <button type="button" className="button light" onClick={() => setCreating(!creating)}>{creating ? 'Elegir cliente existente' : tpvName ? `Registrar a ${tpvName} como cliente` : 'Crear cliente rápido'}</button>
        {tpvName && !creating && <small>En el TPV se anotó «{tpvName}», pero no es un cliente registrado. Para identificarlo en el comprobante regístralo con su DNI o RUC; para una boleta de hasta S/ 700 también puedes emitir sin registrarlo.</small>}
        {creating && <div className="cpe-billing-fields"><label>Nombre o razón social<input value={newCustomer.name} onChange={(event) => setNewCustomer({ ...newCustomer, name: event.target.value })} maxLength="180" required /></label><label>DNI o RUC<input value={newCustomer.tax_id} onChange={(event) => setNewCustomer({ ...newCustomer, tax_id: event.target.value.replace(/\D/g, '') })} inputMode="numeric" maxLength="11" placeholder={type === 'invoice' ? 'RUC de 11 dígitos' : 'DNI (8) o RUC (11)'} /></label><label>Correo para envío<input type="email" value={newCustomer.email} onChange={(event) => setNewCustomer({ ...newCustomer, email: event.target.value })} /></label><label>Dirección<input value={newCustomer.address} onChange={(event) => setNewCustomer({ ...newCustomer, address: event.target.value })} /></label></div>}
        <small>{type === 'invoice' ? 'La factura requiere RUC de 11 dígitos.' : Number(sale.total_cents) > 70000 ? 'Esta boleta requiere identificar al comprador.' : 'La boleta puede emitirse a venta al público para este importe.'} Los precios de la venta ya incluyen IGV; el PDF mostrará base e IGV desglosados.</small>
        <div className="actions"><button type="button" className="button light" disabled={busy || !!problem} onClick={() => saveAndMaybeSend(false)}>Guardar comprador</button><button type="button" className="button" disabled={busy || !canSend || !!problem} onClick={() => saveAndMaybeSend(true)}>{busy ? 'Procesando…' : `Emitir ${type === 'invoice' ? 'factura' : 'boleta'} ${sunatSettings?.environment === 'beta' ? '· Beta' : ''}`}</button></div>
        {problem && <small className="alert">{problem}</small>}
        {!canSend && <small>{sunatMode !== 'integrated' ? 'El modo de comprobantes no es «Emisión integrada». Cámbialo en Facturación Perú para emitir desde esta venta.' : sunatSettings?.environment === 'production' ? 'Configura el certificado y el usuario SOL secundario para habilitar Producción.' : 'Activa la emisión integrada en Facturación Perú para enviar a SUNAT Beta.'}</small>}
        {message && <div role="status" className={success ? 'success-note' : 'alert'}>{message}</div>}
    </div>;
}
