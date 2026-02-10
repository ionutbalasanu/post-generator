import { useState, useEffect } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { api } from '../components/Api';

export default function Signals() {
  const [signals, setSignals] = useState([]);
  const [loading, setLoading] = useState(false);
  const [limit, setLimit] = useState(100);

  function load() {
    setLoading(true);
    api(`/signals?limit=${limit}`)
      .then((r) => setSignals(r.signals || []))
      .catch(() => setSignals([]))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    load();
  }, [limit]);

  return (
    <div className="pg-page">
      <h2>Semnale</h2>
      <p className="description" style={{ marginBottom: '1rem' }}>
        Lista semnalelor preluate din sursele RSS (Signal Sources). Folosește „Preia semnale” în Signal Sources sau Topic Pool pentru a actualiza.
      </p>
      <div style={{ marginBottom: '1rem', display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
        <Button onClick={load} variant="secondary" isBusy={loading} disabled={loading}>
          Reîncarcă
        </Button>
        <label style={{ marginLeft: '0.5rem' }}>
          Limită:{' '}
          <select value={limit} onChange={(e) => setLimit(Number(e.target.value))} style={{ padding: '4px 8px' }}>
            <option value={50}>50</option>
            <option value={100}>100</option>
            <option value={200}>200</option>
            <option value={500}>500</option>
          </select>
        </label>
      </div>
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
      {(!signals || signals.length === 0) && !loading && (
        <p className="description">Niciun semnal. Configurează surse în Signal Sources și apasă Fetch now.</p>
      )}
    </div>
  );
}
