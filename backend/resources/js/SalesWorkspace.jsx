import React, { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import axios from 'axios';
import CpeBillingFlow from './CpeBillingFlow';
import CpeCreditNote from './CpeCreditNote';

const money = (cents) => `S/ ${(Number(cents || 0) / 100).toFixed(2)}`;
const errorText = (error) => Object.values(error.response?.data?.errors || {}).flat().join(' ') || error.response?.data?.message || 'No se pudo completar la operación.';
const noteStatus = { accepted: 'aceptada por SUNAT', rejected: 'rechazada por SUNAT', sending: 'enviando', communication_error: 'sin confirmación de SUNAT', registered_external: 'registro externo' };

function CreditNotes({ sale, document }) {
    return document.adjustments?.map((note) => <div className="sales-workspace-document" key={note.id}><strong>{note.adjustment_type === 'credit_note' ? 'Nota de crédito' : 'Nota de débito'} {note.series}-{note.number}</strong><span>{note.issue_date} · {note.reason_code ? `${note.reason_code} · ` : ''}{note.reason} · {noteStatus[note.status] || note.status}{note.environment === 'beta' ? ' · Beta sin validez tributaria' : ''}{note.status === 'rejected' && note.sunat_message ? ` · ${note.sunat_message}` : ''}</span><strong>{money(note.total_cents)}</strong><div className="actions">{note.has_pdf && <a className="icon-btn" target="_blank" rel="noreferrer" href={`/api/v1/sales/${sale.id}/documents/${document.id}/adjustments/${note.id}/pdf`}>PDF</a>}{note.issued_via === 'see_contributor' && note.status !== 'sending' && <a className="icon-btn" href={`/api/v1/sales/${sale.id}/documents/${document.id}/adjustments/${note.id}/files/xml`}>XML</a>}{note.issued_via === 'see_contributor' && ['accepted', 'rejected'].includes(note.status) && <a className="icon-btn" href={`/api/v1/sales/${sale.id}/documents/${document.id}/adjustments/${note.id}/files/cdr`}>CDR</a>}</div></div>);
}

const docName = (type) => type === 'invoice' ? 'Factura' : type === 'receipt' ? 'Boleta' : 'Sin elegir';

function SaleTicketDetail({ sale, warehouse, onTicket }) {
    return <div className="panel sales-workspace-sale-card">
        <div className="toolbar"><span className="muted">{warehouse?.branch_name || warehouse?.name || 'Tienda'} · {new Date(sale.sold_at).toLocaleString('es-PE')}</span></div>
        <div className="sales-workspace-grid">
            <div><small>Cliente</small><strong>{sale.customer_name || sale.customer?.name || 'Venta al público'}</strong></div>
            <div><small>Estado</small><strong>{sale.status === 'completed' ? 'Pagada' : sale.status === 'open' ? 'Por cobrar' : sale.status === 'cancelled' ? 'Anulada' : 'Devuelta'}</strong></div>
            <div><small>Total</small><strong>{money(sale.total_cents)}</strong></div>
            <div><small>Saldo</small><strong>{money(sale.total_cents - sale.paid_cents)}</strong></div>
        </div>
        <h3>Productos vendidos</h3>
        <div className="sales-workspace-lines">{sale.lines?.map((line) => <div key={line.id}>
            <span><strong>{line.product_name_snapshot}</strong><small>{line.presentation_name_snapshot} · {Number(line.quantity)} × {money(line.unit_price_cents)}</small>{Number(line.discount_cents) > 0 && <small>Descuento {money(line.discount_cents)}</small>}</span>
            <strong>{money(line.line_total_cents)}</strong>
        </div>)}</div>
        <div className="sales-workspace-payments"><strong>Pagos</strong>{sale.payments?.length ? sale.payments.map((payment) => <span key={payment.id}>{({ cash: 'Efectivo', card: 'Tarjeta', transfer: 'Transferencia', yape: 'Yape', plin: 'Plin', other: 'Otro' })[payment.method] || payment.method}: {money(payment.amount_cents)}</span>) : <span>Sin pagos registrados</span>}</div>
        <div className="sales-workspace-ticket-actions"><strong>Total {money(sale.total_cents)}</strong><button type="button" className="button" onClick={() => onTicket(sale)}>🧾 Ver ticket, imprimir o compartir PDF</button></div>
    </div>;
}

function ShipmentGuideRow({ sale, shipment, busy, onDispatch, onUpload, onView, onShare, onWhatsApp, onEmail, pilotMode, onPilotView, onPilotShare, onPilotWhatsApp, onPilotEmail }) {
    const guide = shipment.guide;
    return <div className="sales-workspace-guide-row">
        <div className="sales-workspace-document"><strong>Despacho #{shipment.id}</strong><span>{shipment.status === 'prepared' ? 'Preparado' : shipment.status === 'dispatched' ? 'Despachado' : 'Cancelado'} · {shipment.lines?.map((line) => `${line.sale_line?.product_name_snapshot || 'Producto'} × ${Number(line.quantity)}`).join(', ')}</span><strong>{guide ? `GRE ${guide.series}-${guide.number}` : shipment.guide_required ? 'GRE pendiente' : 'Sin GRE requerida'}</strong>{shipment.status === 'prepared' && <button type="button" className="icon-btn" onClick={() => onDispatch(sale, shipment)}>Confirmar despacho</button>}</div>
        {pilotMode && !guide && <div className="sales-workspace-guide-actions"><strong>Simulación interna · sin validez tributaria</strong><button type="button" className="button light" onClick={() => onPilotView(sale, shipment)}>Ver PDF de prueba</button><button type="button" className="button light" onClick={() => onPilotShare(sale, shipment)}>Compartir PDF</button><button type="button" className="button light" onClick={() => onPilotWhatsApp(sale, shipment)}>WhatsApp</button><form onSubmit={(event) => onPilotEmail(event, sale, shipment)}><input type="email" name="email" aria-label="Correo para simulación" placeholder="Correo del destinatario" defaultValue={sale.customer?.email || ''} required /><button type="submit" className="button" disabled={busy}>Enviar correo</button></form><small>Para un traslado que exige GRE, emítela en SUNAT y adjunta aquí el documento oficial antes de confirmar el despacho.</small></div>}
        {guide && <div className="sales-workspace-guide-actions">{guide.has_pdf ? <>
            <button type="button" className="button light" onClick={() => onView(sale, shipment)}>Ver PDF</button>
            <button type="button" className="button light" onClick={() => onShare(sale, shipment)}>Compartir PDF</button>
            <button type="button" className="button light" onClick={() => onWhatsApp(sale, shipment)}>WhatsApp</button>
            <form onSubmit={(event) => onEmail(event, sale, shipment)}><input type="email" name="email" aria-label="Correo para guía" placeholder="Correo del destinatario" defaultValue={sale.customer?.email || ''} required /><button type="submit" className="button" disabled={busy}>Enviar correo</button></form>
            <small>Compartir PDF envía el archivo desde el móvil. WhatsApp comparte un enlace al PDF válido durante 7 días.</small>
        </> : <form onSubmit={(event) => onUpload(event, sale, shipment)}><label>PDF oficial de la guía <input type="file" name="pdf" accept="application/pdf" required /></label><button type="submit" className="button" disabled={busy}>Adjuntar PDF SUNAT</button><small>La serie y el número son solo una referencia. Adjunta el PDF emitido en SUNAT para compartirlo.</small></form>}</div>}
    </div>;
}

export default function SalesWorkspace({ warehouses, branches, warehouseId, customers, user, sunatMode, sunatSettings, pilotMode, salesRevision, onTicket, onShipment }) {
    const [filters, setFilters] = useState({ q: '', status: '', document: '', from: '', to: '', page: 1 });
    const [archiveWarehouseId, setArchiveWarehouseId] = useState(warehouseId);
    const [archive, setArchive] = useState({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } });
    const [selectedId, setSelectedId] = useState(null);
    const [sale, setSale] = useState(null);
    const [message, setMessage] = useState('');
    const [messageOk, setMessageOk] = useState(false);
    const [busy, setBusy] = useState(false);
    const [reload, setReload] = useState(0);
    const [openForm, setOpenForm] = useState(null);

    useEffect(() => { setArchiveWarehouseId(warehouseId); setSelectedId(null); }, [warehouseId]);

    useEffect(() => {
        let live = true;
        axios.get('/api/v1/sales/archive', { params: { ...filters, warehouse_id: archiveWarehouseId || undefined } })
            .then(({ data }) => { if (live) setArchive(data); })
            .catch((error) => { if (live) { setMessageOk(false); setMessage(errorText(error)); } });
        return () => { live = false; };
    }, [filters, archiveWarehouseId, salesRevision, reload]);

    useEffect(() => {
        if (!selectedId) { setSale(null); return; }
        let live = true;
        axios.get(`/api/v1/sales/${selectedId}`).then(({ data }) => { if (live) setSale(data.data); })
            .catch((error) => { if (live) { setMessageOk(false); setMessage(errorText(error)); } });
        return () => { live = false; };
    }, [selectedId, salesRevision, reload]);

    async function submit(event, action) {
        event.preventDefault();
        const formElement = event.currentTarget;
        setBusy(true); setMessage(''); setMessageOk(false);
        try {
            await action(new FormData(formElement));
            setReload((value) => value + 1);
            setMessage('Registro guardado.');
            setMessageOk(true);
            formElement.reset();
        } catch (error) { setMessage(errorText(error)); }
        finally { setBusy(false); }
    }

    const updateFilter = (key, value) => setFilters((current) => ({ ...current, [key]: value, page: 1 }));
    const closeDetail = () => { setSelectedId(null); setSale(null); setMessage(''); setOpenForm(null); };
    const openShipment = (selectedSale, shipment) => { closeDetail(); onShipment(selectedSale, shipment); };
    const activeWarehouse = warehouses.find((warehouse) => Number(warehouse.id) === Number(sale?.warehouse_id));
    const branchSeries = branches.find((branch) => Number(branch.id) === Number(activeWarehouse?.branch_id));
    const document = sale?.documents?.find((item) => item.environment !== 'beta');
    const betaDocument = sale?.documents?.find((item) => item.environment === 'beta');
    const canCredit = (item) => sunatMode === 'integrated' && ['admin', 'manager'].includes(user.role) && item.issued_via === 'see_contributor' && item.status === 'accepted'
        && item.environment === sunatSettings?.environment && !item.adjustments?.some((note) => note.adjustment_type === 'credit_note' && note.environment === item.environment && note.status !== 'rejected');
    const canPrepareShipment = !sale?.shipments?.some((item) => item.delivery_order_id) && sale?.lines?.some((line) => {
        const assigned = sale.shipments?.filter((item) => item.status !== 'cancelled').flatMap((item) => item.lines || [])
            .filter((item) => Number(item.sale_line_id) === Number(line.id))
            .reduce((sum, item) => sum + Number(item.quantity), 0) || 0;
        return Number(line.quantity) - Number(line.returned_quantity || 0) - assigned > 0;
    });

    const guideApi = (selectedSale, shipment) => `/api/v1/sales/${selectedSale.id}/shipments/${shipment.id}/guide`;
    const guidePdfUrl = async (selectedSale, shipment) => (await axios.get(`${guideApi(selectedSale, shipment)}/link`)).data.url;
    const uploadGuide = (event, selectedSale, shipment) => submit(event, (form) => axios.post(`${guideApi(selectedSale, shipment)}/pdf`, form));
    const emailGuide = (event, selectedSale, shipment) => submit(event, (form) => axios.post(`${guideApi(selectedSale, shipment)}/email`, { email: form.get('email') }));
    async function viewGuide(selectedSale, shipment) {
        const popup = window.open('', '_blank');
        try { const url = await guidePdfUrl(selectedSale, shipment); if (popup) popup.location.href = url; else window.location.href = url; }
        catch (error) { popup?.close(); setMessageOk(false); setMessage(errorText(error)); }
    }
    async function shareGuide(selectedSale, shipment) {
        try {
            const url = await guidePdfUrl(selectedSale, shipment);
            const response = await fetch(url);
            if (!response.ok) throw new Error('No se pudo descargar el PDF de la guía.');
            const file = new File([await response.blob()], `GRE-${shipment.guide.series}-${shipment.guide.number}.pdf`, { type: 'application/pdf' });
            if (navigator.canShare?.({ files: [file] })) await navigator.share({ files: [file], title: `Guía ${shipment.guide.series}-${shipment.guide.number}` });
            else { const fileUrl = URL.createObjectURL(file); const link = window.document.createElement('a'); link.href = fileUrl; link.download = file.name; link.click(); setTimeout(() => URL.revokeObjectURL(fileUrl), 1000); setMessageOk(true); setMessage('PDF descargado. Puedes adjuntarlo en WhatsApp.'); }
        } catch (error) { if (error.name !== 'AbortError') { setMessageOk(false); setMessage(errorText(error)); } }
    }
    async function shareDocumentPdf(selectedDocument) {
        try {
            const response = await axios.get(`/api/v1/sales/${sale.id}/documents/${selectedDocument.id}/pdf`, { responseType: 'blob' });
            const file = new File([response.data], `${selectedDocument.series}-${selectedDocument.number}.pdf`, { type: 'application/pdf' });
            if (navigator.canShare?.({ files: [file] })) await navigator.share({ files: [file], title: `${docName(selectedDocument.document_type)} ${selectedDocument.series}-${selectedDocument.number}` });
            else { const url = URL.createObjectURL(file); const link = window.document.createElement('a'); link.href = url; link.download = file.name; link.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); setMessageOk(true); setMessage('PDF descargado. Puedes adjuntarlo en WhatsApp.'); }
        } catch (error) { if (error.name !== 'AbortError') { setMessageOk(false); setMessage(errorText(error)); } }
    }
    async function shareGuideWhatsApp(selectedSale, shipment) {
        const popup = window.open('', '_blank');
        try {
            const url = await guidePdfUrl(selectedSale, shipment);
            const text = `U.LIONS IMPORT · Guía de Remisión ${shipment.guide.series}-${shipment.guide.number}\nPDF: ${url}`;
            if (popup) popup.location.href = `https://wa.me/?text=${encodeURIComponent(text)}`;
            else window.location.href = `https://wa.me/?text=${encodeURIComponent(text)}`;
        } catch (error) { popup?.close(); setMessageOk(false); setMessage(errorText(error)); }
    }
    const pilotGuideApi = (selectedSale, shipment) => `/api/v1/sales/${selectedSale.id}/shipments/${shipment.id}/pilot-guide`;
    const pilotGuideUrl = async (selectedSale, shipment) => (await axios.get(`${pilotGuideApi(selectedSale, shipment)}/link`)).data.url;
    const pilotEmail = (event, selectedSale, shipment) => submit(event, (form) => axios.post(`${pilotGuideApi(selectedSale, shipment)}/email`, { email: form.get('email') }));
    async function pilotView(selectedSale, shipment) {
        const popup = window.open('', '_blank');
        try { const url = await pilotGuideUrl(selectedSale, shipment); if (popup) popup.location.href = url; else window.location.href = url; }
        catch (error) { popup?.close(); setMessageOk(false); setMessage(errorText(error)); }
    }
    async function pilotShare(selectedSale, shipment) {
        try {
            const response = await fetch(await pilotGuideUrl(selectedSale, shipment));
            if (!response.ok) throw new Error('No se pudo descargar el PDF de prueba.');
            const file = new File([await response.blob()], `SIMULACION-ENVIO-${shipment.id}.pdf`, { type: 'application/pdf' });
            if (navigator.canShare?.({ files: [file] })) await navigator.share({ files: [file], title: 'Simulación interna de envío · sin validez tributaria' });
            else { const url = URL.createObjectURL(file); const link = document.createElement('a'); link.href = url; link.download = file.name; link.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); setMessageOk(true); setMessage('PDF descargado para compartir.'); }
        } catch (error) { if (error.name !== 'AbortError') { setMessageOk(false); setMessage(errorText(error)); } }
    }
    async function pilotWhatsApp(selectedSale, shipment) {
        const popup = window.open('', '_blank');
        try { const url = await pilotGuideUrl(selectedSale, shipment); const text = `U.LIONS · SIMULACIÓN interna de envío #${shipment.id} · SIN VALIDEZ TRIBUTARIA. PDF: ${url}`; if (popup) popup.location.href = `https://wa.me/?text=${encodeURIComponent(text)}`; else window.location.href = `https://wa.me/?text=${encodeURIComponent(text)}`; }
        catch (error) { popup?.close(); setMessageOk(false); setMessage(errorText(error)); }
    }

    return <div className="sales-workspace">
        <div className="panel sales-workspace-search">
            <div className="toolbar"><strong>Ventas y documentos</strong><span className="muted push">{archive.meta.total} ventas · consulta de todas las fechas</span></div>
            <div className="sales-workspace-filters">
                <select aria-label="Filtrar tienda" value={archiveWarehouseId || ''} onChange={(event) => { setArchiveWarehouseId(event.target.value); setFilters((current) => ({ ...current, page: 1 })); }}><option value="">Todas las tiendas asignadas</option>{warehouses.map((warehouse) => <option key={warehouse.id} value={warehouse.id}>{warehouse.branch_name || warehouse.name}</option>)}</select>
                <input aria-label="Buscar venta o cliente" placeholder="Número, cliente o DNI/RUC" value={filters.q} onChange={(event) => updateFilter('q', event.target.value)} />
                <select aria-label="Estado de venta" value={filters.status} onChange={(event) => updateFilter('status', event.target.value)}><option value="">Todos los estados</option><option value="open">Por cobrar</option><option value="completed">Pagadas</option><option value="cancelled">Anuladas</option><option value="returned">Devueltas</option></select>
                <select aria-label="Estado de comprobante" value={filters.document} onChange={(event) => updateFilter('document', event.target.value)}><option value="">Todos los comprobantes</option><option value="pending">Pendiente real</option><option value="external">Registrado SOL/PSE</option><option value="beta">Prueba Beta</option><option value="production">SUNAT producción</option></select>
                <label>Desde <input type="date" value={filters.from} onChange={(event) => updateFilter('from', event.target.value)} /></label>
                <label>Hasta <input type="date" value={filters.to} onChange={(event) => updateFilter('to', event.target.value)} /></label>
            </div>
            <div className="sales-workspace-list">{archive.data.map((item) => {
                const realDocument = item.documents?.find((row) => row.environment !== 'beta');
                return <button type="button" key={item.id} className={`sales-workspace-item ${Number(selectedId) === Number(item.id) ? 'selected' : ''}`} onClick={() => { setSale(null); setSelectedId(item.id); setMessage(''); setOpenForm(null); setReload((value) => value + 1); }}>
                    <span><strong>{item.sale_number}</strong><small>{new Date(item.sold_at).toLocaleString('es-PE')} · {item.customer_name || item.customer?.name || 'Venta al público'}</small></span>
                    <span><strong>{money(item.total_cents)}</strong><small>{realDocument ? `${docName(realDocument.document_type)} ${realDocument.series}-${realDocument.number}` : item.documents?.length ? 'Solo prueba Beta · real pendiente' : (item.requested_document_type ? `${docName(item.requested_document_type)} pendiente` : 'Comprobante pendiente')}</small></span>
                    <span className="badge">{item.status === 'completed' ? 'Pagada' : item.status === 'open' ? 'Por cobrar' : item.status === 'cancelled' ? 'Anulada' : 'Devuelta'}</span>
                    <span className="sales-workspace-open">Ver detalle y ticket →</span>
                </button>;
            })}{!archive.data.length && <p className="empty">No hay ventas con estos filtros.</p>}</div>
            <div className="sales-workspace-pages"><button type="button" className="icon-btn" disabled={filters.page <= 1} onClick={() => setFilters((current) => ({ ...current, page: current.page - 1 }))}>Anterior</button><span>Página {archive.meta.current_page} de {archive.meta.last_page}</span><button type="button" className="icon-btn" disabled={filters.page >= archive.meta.last_page} onClick={() => setFilters((current) => ({ ...current, page: current.page + 1 }))}>Siguiente</button></div>
        </div>
        {!selectedId && message && <div className={messageOk ? 'success-note' : 'alert'} role="status">{message}</div>}
        {selectedId && createPortal(<div className="modal-backdrop sales-workspace-backdrop">
            <div className="modal sales-workspace-dialog" role="dialog" aria-modal="true" aria-labelledby="sales-workspace-dialog-title">
                <div className="modal-head"><h2 id="sales-workspace-dialog-title">Detalle de venta {sale?.sale_number || ''}</h2><button type="button" className="icon-btn" aria-label="Cerrar detalle" onClick={closeDetail}>✕</button></div>
                <div className="modal-body sales-workspace-dialog-body">
                    {message && <div className={messageOk ? 'success-note' : 'alert'} role="status">{message}</div>}
                    {!sale && <p>Cargando venta…</p>}
                    {sale && <div className="sales-workspace-detail">
            <SaleTicketDetail sale={sale} warehouse={activeWarehouse} onTicket={(chosenSale) => { closeDetail(); onTicket(chosenSale); }} />
            <div className="panel"><div className="toolbar"><strong>Factura o boleta</strong><span className="muted push">El ticket es interno. Toda venta con comprobante pendiente requiere seguimiento fiscal.</span></div>
                {(!document || document.status === 'rejected') && (!betaDocument || betaDocument.status === 'rejected') && sunatMode === 'integrated' && !['cancelled', 'returned'].includes(sale.status) && <CpeBillingFlow key={sale.id} sale={sale} customers={customers} sunatMode={sunatMode} sunatSettings={sunatSettings} onUpdated={() => setReload((value) => value + 1)} />}
                {betaDocument && <div className="sales-workspace-document"><strong>Prueba Beta {betaDocument.series}-{betaDocument.number}</strong><span>{betaDocument.status} · sin valor tributario</span>{betaDocument.has_pdf && <a className="icon-btn" target="_blank" rel="noreferrer" href={`/api/v1/sales/${sale.id}/documents/${betaDocument.id}/pdf`}>PDF de prueba</a>}<a className="icon-btn" href={`/api/v1/sales/documents/${betaDocument.id}/xml`}>XML</a></div>}
                {betaDocument && <CreditNotes sale={sale} document={betaDocument} />}
                {document ? <div className="sales-workspace-document"><strong>{docName(document.document_type)} {document.series}-{document.number}</strong><span>{document.environment === 'external' ? 'Registrado desde SOL/PSE · aceptación no verificada por Lions' : 'SUNAT producción'} · {document.issue_date} · {document.status}</span><strong>{money(document.total_cents)}</strong><div className="actions">{document.has_pdf && <><a className="icon-btn" target="_blank" rel="noreferrer" href={`/api/v1/sales/${sale.id}/documents/${document.id}/pdf`}>Ver / imprimir PDF</a><button type="button" className="icon-btn" onClick={() => shareDocumentPdf(document)}>Compartir PDF</button></>}{document.cdr_path && <a className="icon-btn" href={`/api/v1/sales/documents/${document.id}/cdr`}>CDR</a>}</div>{document.has_pdf && <form className="sales-workspace-guide-actions" onSubmit={(event) => submit(event, (form) => axios.post(`/api/v1/sales/${sale.id}/documents/${document.id}/email`, { email: form.get('email') }))}><input type="email" name="email" aria-label="Correo para comprobante" placeholder="Correo del destinatario" defaultValue={sale.customer?.email || ''} required /><button className="button light" disabled={busy}>Enviar PDF por correo</button></form>}</div> : (sunatMode !== 'integrated' || betaDocument) && <p className="muted">Comprobante real pendiente de emisión o registro.</p>}
                {user.role === 'admin' && !document && sunatMode === 'manual' && !['cancelled', 'returned'].includes(sale.status) && (openForm === 'external' ? <form className="sales-workspace-form" onSubmit={(event) => submit(event, (form) => { const payload = new FormData(); for (const key of ['document_type', 'series', 'number', 'issue_date', 'issued_via', 'pdf']) if (form.get(key) && (key !== 'pdf' || form.get(key).name)) payload.append(key, form.get(key)); payload.append('total_cents', String(Math.round(Number(form.get('total')) * 100))); return axios.post(`/api/v1/sales/${sale.id}/external-document`, payload); })}><strong>Registrar comprobante ya emitido en SOL/PSE</strong><select name="document_type" defaultValue={sale.requested_document_type || 'receipt'}><option value="receipt">Boleta</option><option value="invoice">Factura</option></select><input name="series" required maxLength="4" placeholder="Serie B001 / F001" defaultValue={sale.requested_document_type === 'invoice' ? branchSeries?.invoice_series : branchSeries?.receipt_series} /><input name="number" required inputMode="numeric" placeholder="Número" /><input name="issue_date" required type="date" max={new Date().toLocaleDateString('en-CA')} /><input name="total" required type="number" min="0.01" step="0.01" defaultValue={(sale.total_cents / 100).toFixed(2)} /><select name="issued_via"><option value="see_sol">SUNAT SOL</option><option value="pse">PSE</option></select><label>PDF del comprobante <input name="pdf" type="file" accept="application/pdf" /></label><button className="button" disabled={busy}>Vincular comprobante</button><small>Este registro no envía el documento a SUNAT. Adjunta el PDF emitido por SOL/PSE si lo tienes.</small></form> : <button type="button" className="button light" onClick={() => setOpenForm('external')}>Registrar comprobante emitido en SOL/PSE</button>)}
                {user.role === 'admin' && document?.environment === 'external' && !document.has_pdf && <form className="sales-workspace-form" onSubmit={(event) => submit(event, (form) => axios.post(`/api/v1/sales/${sale.id}/documents/${document.id}/pdf`, form))}><label>Adjuntar PDF original <input name="pdf" type="file" accept="application/pdf" required /></label><button className="button light" disabled={busy}>Guardar PDF</button></form>}
                {document && <CreditNotes sale={sale} document={document} />}
                {[document, betaDocument].filter((item) => item && canCredit(item)).map((item) => <CpeCreditNote key={item.id} sale={sale} document={item} onDone={() => setReload((value) => value + 1)} />)}
                {user.role === 'admin' && document?.environment === 'external' && sunatMode === 'manual' && (openForm === 'note' ? <form className="sales-workspace-form" onSubmit={(event) => submit(event, (form) => { const payload = new FormData(); for (const key of ['adjustment_type', 'series', 'number', 'issue_date', 'reason', 'issued_via', 'pdf']) if (form.get(key) && (key !== 'pdf' || form.get(key).name)) payload.append(key, form.get(key)); payload.append('total_cents', String(Math.round(Number(form.get('total')) * 100))); return axios.post(`/api/v1/sales/${sale.id}/documents/${document.id}/adjustments`, payload); })}><strong>Registrar nota emitida en SOL/PSE</strong><select name="adjustment_type"><option value="credit_note">Nota de crédito</option><option value="debit_note">Nota de débito</option></select><input name="series" placeholder="Serie F/B" maxLength="4" required /><input name="number" placeholder="Número" inputMode="numeric" required /><input name="issue_date" type="date" max={new Date().toLocaleDateString('en-CA')} required /><input name="total" type="number" min="0" step="0.01" placeholder="Importe S/" required /><input name="reason" minLength="5" maxLength="500" placeholder="Motivo de la nota" required /><select name="issued_via"><option value="see_sol">SUNAT SOL</option><option value="pse">PSE</option></select><label>PDF de la nota <input name="pdf" type="file" accept="application/pdf" /></label><button className="button light" disabled={busy}>Vincular nota</button></form> : <button type="button" className="button light" onClick={() => setOpenForm('note')}>Registrar nota emitida en SOL/PSE</button>)}
            </div>
            <div className="panel"><div className="toolbar"><strong>Envíos y guías de remisión</strong><span className="muted push">Una guía por despacho cuando corresponda</span></div>{sale.shipments?.map((shipment) => <ShipmentGuideRow key={shipment.id} sale={sale} shipment={shipment} busy={busy} onDispatch={openShipment} onUpload={uploadGuide} onView={viewGuide} onShare={shareGuide} onWhatsApp={shareGuideWhatsApp} onEmail={emailGuide} pilotMode={pilotMode} onPilotView={pilotView} onPilotShare={pilotShare} onPilotWhatsApp={pilotWhatsApp} onPilotEmail={pilotEmail} />)}{!sale.shipments?.length && <p className="muted">Sin envíos preparados.</p>}{!['cancelled', 'returned'].includes(sale.status) && canPrepareShipment && <button type="button" className="button light" onClick={() => openShipment(sale)}>Preparar envío</button>}</div>
                    </div>}
                </div>
                <div className="modal-foot"><button type="button" className="button light" onClick={closeDetail}>Cerrar</button></div>
            </div>
        </div>, window.document.body)}
    </div>;
}
