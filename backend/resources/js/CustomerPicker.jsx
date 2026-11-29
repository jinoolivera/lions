import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';

const errorText = (error) => Object.values(error.response?.data?.errors || {}).flat().join(' ') || error.response?.data?.message || 'No se pudo registrar el cliente.';
export const taxLabel = (customer) => customer?.tax_id ? `${customer.tax_id_type === 'ruc' ? 'RUC' : customer.tax_id_type === 'dni' ? 'DNI' : 'Doc.'} ${customer.tax_id}` : 'sin documento';

/**
 * Single place to choose, find or register the buyer of a sale.
 */
export default function CustomerPicker({ customers, value, onChange, onCreated, suggestedName = '', showCredit = false }) {
    const [search, setSearch] = useState('');
    const [remote, setRemote] = useState([]);
    const [creating, setCreating] = useState(false);
    const [draft, setDraft] = useState({ name: '', tax_id: '', email: '' });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [picked, setPicked] = useState(null);
    const selected = useMemo(() => customers.find((customer) => String(customer.id) === String(value)) || (picked && String(picked.id) === String(value) ? picked : null), [customers, picked, value]);
    const choose = (customer) => { setPicked(customer); onChange(customer); setSearch(''); };

    useEffect(() => {
        const term = search.trim();
        if (term.length < 2) { setRemote([]); return undefined; }
        let live = true;
        const timer = setTimeout(() => axios.get('/api/v1/customers', { params: { q: term } }).then(({ data }) => { if (live) setRemote(data.data); }).catch(() => {}), 250);
        return () => { live = false; clearTimeout(timer); };
    }, [search]);

    const term = search.trim().toLowerCase();
    const matchesTerm = (customer) => `${customer.name} ${customer.tax_id || ''}`.toLowerCase().includes(term);
    const matches = term.length < 2 ? [] : [...customers.filter(matchesTerm), ...remote.filter(matchesTerm)]
        .filter((customer, index, list) => list.findIndex((item) => item.id === customer.id) === index).slice(0, 8);
    const taxId = draft.tax_id.trim();
    const draftProblem = !draft.name.trim() ? 'Escribe el nombre o razón social.' : taxId && ![8, 11].includes(taxId.length) ? 'DNI de 8 dígitos o RUC de 11.' : '';

    function openCreate(name = '') {
        const digits = /^\d+$/.test(search.trim()) ? search.trim() : '';
        setDraft({ name: name || (digits ? '' : search.trim()), tax_id: digits.slice(0, 11), email: '' });
        setError(''); setCreating(true);
    }

    async function create() {
        setBusy(true); setError('');
        try {
            const { data } = await axios.post('/api/v1/customers', {
                name: draft.name.trim(), tax_id_type: taxId ? (taxId.length === 11 ? 'ruc' : 'dni') : null, tax_id: taxId || null,
                email: draft.email.trim() || null, credit_limit_cents: 0,
            });
            onCreated?.(data.data); choose(data.data);
            setCreating(false);
        } catch (exception) { setError(errorText(exception)); }
        finally { setBusy(false); }
    }

    if (creating) {
        return <div className="customer-picker customer-picker-form">
            <div className="customer-picker-head"><strong>Nuevo cliente</strong><button type="button" className="link-button" onClick={() => setCreating(false)}>Volver a buscar</button></div>
            <div className="customer-picker-grid" onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); if (!busy && !draftProblem) create(); } }}>
                <label>Nombre o razón social<input autoFocus value={draft.name} maxLength="180" onChange={(event) => setDraft({ ...draft, name: event.target.value })} /></label>
                <label>DNI o RUC<input value={draft.tax_id} inputMode="numeric" maxLength="11" placeholder="Opcional" onChange={(event) => setDraft({ ...draft, tax_id: event.target.value.replace(/\D/g, '') })} /></label>
                <label className="wide">Correo para enviar el comprobante<input type="email" value={draft.email} placeholder="Opcional" onChange={(event) => setDraft({ ...draft, email: event.target.value })} /></label>
            </div>
            {(error || draftProblem) && <small className={error ? 'alert' : 'muted'}>{error || draftProblem}</small>}
            <button type="button" className="button" disabled={busy || !!draftProblem} onClick={create}>{busy ? 'Guardando…' : 'Guardar y usar este cliente'}</button>
        </div>;
    }

    if (selected) {
        const available = (Number(selected.credit_limit_cents || 0) - Number(selected.outstanding_cents || 0)) / 100;
        return <div className="customer-picker customer-picker-selected">
            <span className="customer-avatar">{selected.name.slice(0, 1).toUpperCase()}</span>
            <span><strong>{selected.name}</strong><small>{taxLabel(selected)}{showCredit ? ` · crédito disponible S/ ${available.toFixed(2)}` : ''}</small></span>
            <button type="button" className="link-button" onClick={() => onChange(null)}>Cambiar</button>
        </div>;
    }

    return <div className="customer-picker">
        <input value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); if (matches.length === 1) choose(matches[0]); } }} placeholder="Buscar por nombre, DNI o RUC" aria-label="Buscar cliente" />
        {matches.length > 0 && <div className="customer-picker-results">{matches.map((customer) => <button type="button" key={customer.id} onClick={() => choose(customer)}><strong>{customer.name}</strong><small>{taxLabel(customer)}</small></button>)}</div>}
        {term.length >= 2 && !matches.length && <small className="muted">Sin resultados para «{search.trim()}».</small>}
        <div className="customer-picker-actions">
            <span className="chip">Público general</span>
            <button type="button" className="link-button" onClick={() => openCreate()}>＋ Nuevo cliente</button>
            {suggestedName && <button type="button" className="link-button" onClick={() => openCreate(suggestedName)}>Registrar a «{suggestedName}»</button>}
        </div>
    </div>;
}
