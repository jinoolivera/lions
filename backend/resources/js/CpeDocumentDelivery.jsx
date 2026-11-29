import React, { useState } from 'react';
import axios from 'axios';

export default function CpeDocumentDelivery({ sale, document }) {
    const [email, setEmail] = useState(sale.customer?.email || '');
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const url = `/api/v1/sales/${sale.id}/documents/${document.id}/pdf`;
    const name = `${document.series}-${document.number}.pdf`;
    async function share() {
        setMessage('');
        try {
            const response = await axios.get(url, { responseType: 'blob' });
            const file = new File([response.data], name, { type: 'application/pdf' });
            if (navigator.canShare?.({ files: [file] })) await navigator.share({ files: [file], title: `Comprobante ${document.series}-${document.number}` });
            else { const href = URL.createObjectURL(file); const link = window.document.createElement('a'); link.href = href; link.download = name; link.click(); setTimeout(() => URL.revokeObjectURL(href), 1000); setMessage('PDF descargado para adjuntarlo en WhatsApp.'); }
        } catch (error) { if (error.name !== 'AbortError') setMessage(error.response?.data?.message || 'No se pudo compartir el PDF.'); }
    }
    async function send() {
        setBusy(true); setMessage('');
        try { await axios.post(`/api/v1/sales/${sale.id}/documents/${document.id}/email`, { email }); setMessage('Comprobante enviado por correo.'); }
        catch (error) { setMessage(Object.values(error.response?.data?.errors || {}).flat().join(' ') || error.response?.data?.message || 'No se pudo enviar el correo.'); }
        finally { setBusy(false); }
    }
    if (!document.has_pdf) return null;
    return <div className="cpe-document-delivery"><div className="actions"><a className="button light" target="_blank" rel="noreferrer" href={url}>Ver / imprimir PDF</a><button type="button" className="button light" onClick={share}>Compartir PDF por WhatsApp</button></div><div className="actions"><input type="email" value={email} onChange={(event) => setEmail(event.target.value)} aria-label="Correo del destinatario" placeholder="Correo del destinatario" /><button type="button" className="button" disabled={busy || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)} onClick={send}>Enviar PDF por correo</button></div>{message && <small role="status">{message}</small>}</div>;
}
