import { useState, useEffect } from '@wordpress/element';
import { Button, ToggleControl } from '@wordpress/components';
import { api } from '../components/Api';

export default function SignalSources() {
  const [sourceList, setSourceList] = useState([]);
  const [signals, setSignals] = useState([]);
  const [message, setMessage] = useState('');
  const [fetching, setFetching] = useState(false);
  const [building, setBuilding] = useState(false);
  const [newUrl, setNewUrl] = useState('');
  const [adding, setAdding] = useState(false);
  const [bulkText, setBulkText] = useState('');
  const [savingBulk, setSavingBulk] = useState(false);

  function load() {
    api('/signals')
      .then((r) => {
        setSignals(r.signals || []);
        const list = r.source_list || [];
        setSourceList(list);
        setBulkText(Array.isArray(list) ? list.map((s) => s.url).join('\n') : '');
      })
      .catch(() => {
        setSignals([]);
        setSourceList([]);
        setBulkText('');
      });
  }

  useEffect(() => {
    load();
  }, []);

  function saveSourcesBulk() {
    setMessage('');
    setSavingBulk(true);
    api('/signals/sources', {
      method: 'POST',
      data: { sources: bulkText },
    })
      .then((res) => {
        const count = res.count ?? 0;
        const deleted = res.deleted ?? 0;
        setMessage(`Surse actualizate: ${count} inserate, ${deleted} șterse.`);
        load();
      })
      .catch(() => setMessage('Eroare la salvare.'))
      .finally(() => setSavingBulk(false));
  }

  function addSource() {
    const url = (newUrl || '').trim();
    if (!url) {
      setMessage('Introdu un URL.');
      return;
    }
    setMessage('');
    setAdding(true);
    api('/signals/sources/add', { method: 'POST', data: { url } })
      .then(() => {
        setNewUrl('');
        setMessage('Sursă adăugată.');
        load();
      })
      .catch(() => setMessage('Eroare la adăugare.'))
      .finally(() => setAdding(false));
  }

  function toggleEnabled(id, enabled) {
    api(`/signals/sources/${id}`, {
      method: 'PATCH',
      data: { enabled: enabled ? 1 : 0 },
    })
      .then(() => load())
      .catch(() => setMessage('Eroare la actualizare.'));
  }

  function deleteSource(id) {
    if (!window.confirm('Ștergi această sursă?')) return;
    api(`/signals/sources/${id}`, { method: 'DELETE' })
      .then(() => {
        setMessage('Sursă ștearsă.');
        load();
      })
      .catch(() => setMessage('Eroare la ștergere.'));
  }

  function fetchNow() {
    setMessage('');
    setFetching(true);
    api('/signals/fetch', { method: 'POST' })
      .then((r) => {
        const ins = r.inserted ?? 0;
        const upd = r.updated ?? 0;
        const err = (r.errors || []).length;
        setMessage(`Gata: ${ins} inserate, ${upd} actualizate.${err ? ` Erori: ${err}.` : ''}`);
        load();
      })
      .catch(() => setMessage('Eroare la fetch.'))
      .finally(() => setFetching(false));
  }

  function buildCandidatesNow() {
    setMessage('');
    setBuilding(true);
    api('/autopilot/build-candidates', { method: 'POST' })
      .then((r) => {
        const proc = r.processed ?? 0;
        const ins = r.inserted ?? 0;
        const upd = r.updated ?? 0;
        const sk = r.skipped ?? 0;
        const err = (r.errors || []).length;
        setMessage(`Gata: ${proc} procesate, ${ins} inserate, ${upd} actualizate, ${sk} skip.${err ? ` Erori: ${err}.` : ''}`);
        load();
      })
      .catch(() => setMessage('Eroare la build candidates.'))
      .finally(() => setBuilding(false));
  }

  return (
    <div className="pg-page">
      <h2>Signal Sources</h2>
      <p className="description" style={{ marginBottom: '1rem' }}>
        Surse RSS/Atom pentru harvesting. Adaugă URL-uri sau înlocuiește toate din zona bulk. Job-ul recurent preia la intervalul setat (Setări: pg_signal_fetch_interval_minutes).
      </p>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Adaugă o sursă</h3>
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap', alignItems: 'center' }}>
          <input
            type="url"
            value={newUrl}
            onChange={(e) => setNewUrl(e.target.value)}
            placeholder="https://example.com/feed.xml"
            style={{ flex: '1', minWidth: 280, maxWidth: 480, padding: '8px' }}
          />
          <Button onClick={addSource} variant="secondary" isBusy={adding} disabled={adding}>
            Adaugă
          </Button>
        </div>
      </div>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Surse (din DB)</h3>
        {sourceList.length === 0 ? (
          <p className="description" style={{ marginBottom: 0 }}>
            Niciun URL. Adaugă una mai sus sau importă bulk mai jos.
          </p>
        ) : (
          <table className="pg-table widefat striped">
            <thead>
              <tr>
                <th>URL</th>
                <th>Activ</th>
                <th>Ultima preluare</th>
                <th>Status</th>
                <th>Acțiuni</th>
              </tr>
            </thead>
            <tbody>
              {sourceList.map((s) => (
                <tr key={s.id}>
                  <td title={s.url} style={{ maxWidth: 320, overflow: 'hidden', textOverflow: 'ellipsis' }}>
                    <a href={s.url} target="_blank" rel="noopener noreferrer">
                      {s.url.length > 50 ? s.url.slice(0, 50) + '…' : s.url}
                    </a>
                  </td>
                  <td>
                    <ToggleControl
                      checked={!!s.enabled}
                      onChange={(v) => toggleEnabled(s.id, v)}
                      __nextHasNoMarginBottom
                    />
                  </td>
                  <td>{s.last_fetch_at || '—'}</td>
                  <td>{s.last_status || '—'} {s.last_error ? `(${s.last_error})` : ''}</td>
                  <td>
                    <Button isSmall isDestructive onClick={() => deleteSource(s.id)}>
                      Șterge
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Import / înlocuie toate (câte un URL per linie)</h3>
        <textarea
          value={bulkText}
          onChange={(e) => setBulkText(e.target.value)}
          rows={6}
          style={{ fontFamily: 'monospace', width: '100%', maxWidth: 720, display: 'block' }}
        />
        <div style={{ marginTop: '0.5rem', display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
          <Button onClick={saveSourcesBulk} variant="secondary" isBusy={savingBulk} disabled={savingBulk}>
            Înlocuiește toate sursele
          </Button>
          <Button onClick={fetchNow} variant="primary" isBusy={fetching} disabled={fetching}>
            Fetch now
          </Button>
          <Button onClick={buildCandidatesNow} variant="secondary" isBusy={building} disabled={building}>
            Build candidates now
          </Button>
        </div>
        {message && <p style={{ marginTop: '0.75rem', marginBottom: 0 }}>{message}</p>}
      </div>

      <h3>Ultimele 100 semnale</h3>
      <table className="pg-table widefat striped">
        <thead>
          <tr>
            <th>ID</th>
            <th>Source</th>
            <th>Titlu</th>
            <th>Link</th>
            <th>Publicat</th>
            <th>Fetch</th>
          </tr>
        </thead>
        <tbody>
          {(signals || []).map((s) => (
            <tr key={s.id}>
              <td>{s.id}</td>
              <td>{s.source}</td>
              <td title={s.title}>{s.title ? (s.title.length > 60 ? s.title.slice(0, 60) + '…' : s.title) : '—'}</td>
              <td>
                {s.link ? (
                  <a href={s.link} target="_blank" rel="noopener noreferrer">
                    Link
                  </a>
                ) : '—'}
              </td>
              <td>{s.published_at || '—'}</td>
              <td>{s.fetched_at || '—'}</td>
            </tr>
          ))}
        </tbody>
      </table>
      {(!signals || signals.length === 0) && (
        <p className="description">Niciun semnal încă. Apasă „Fetch now” după ce ai surse active.</p>
      )}
    </div>
  );
}
