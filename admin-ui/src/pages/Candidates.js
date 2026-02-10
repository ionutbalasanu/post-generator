import { useState, useEffect } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { api } from '../components/Api';

export default function Candidates() {
  const [candidates, setCandidates] = useState([]);
  const [filter, setFilter] = useState('');
  const [fetching, setFetching] = useState(false);
  const [forging, setForging] = useState(false);
  const [message, setMessage] = useState('');

  function load() {
    api('/topics')
      .then((r) => setCandidates(r.topics || []))
      .catch(() => setCandidates([]));
  }

  useEffect(() => {
    load();
  }, []);

  function fetchSignals() {
    setMessage('');
    setFetching(true);
    api('/autopilot/fetch-signals', { method: 'POST' })
      .then((res) => {
        const inserted = res.inserted ?? 0;
        const errors = (res.errors || []).length;
        setMessage(errors ? `Semnale preluate. Inserate: ${inserted}, erori: ${errors}.` : `Semnale preluate. Inserate: ${inserted}.`);
        setFetching(false);
      })
      .catch(() => {
        setMessage('Eroare la preluarea semnalelor.');
        setFetching(false);
      });
  }

  function generateCandidates() {
    setMessage('');
    setForging(true);
    api('/autopilot/build-candidates', { method: 'POST' })
      .then((res) => {
        const inserted = res.inserted ?? 0;
        const processed = res.processed ?? 0;
        setMessage(inserted > 0 ? `${inserted} candidați creați (din ${processed} semnale).` : processed > 0 ? 'Niciun candidat nou (toate semnalele deja procesate?).' : 'Rulează mai întâi «Preia semnale».');
        setForging(false);
        load();
      })
      .catch(() => {
        setMessage('Eroare la generarea candidaților.');
        setForging(false);
        load();
      });
  }

  function block(id) {
    api(`/topics/${id}/block`, { method: 'POST' }).then(() => load());
  }
  function unblock(id) {
    api(`/topics/${id}/unblock`, { method: 'POST' }).then(() => load());
  }

  const list = (candidates || []).filter((c) => {
    if (!filter.trim()) return true;
    const q = filter.toLowerCase();
    const title = (c.title || c.seed || '').toLowerCase();
    return (
      title.includes(q) ||
      (c.kind && c.kind.toLowerCase().includes(q)) ||
      (c.source && c.source.toLowerCase().includes(q)) ||
      (c.status && c.status.toLowerCase().includes(q)) ||
      (c.category && c.category.toLowerCase().includes(q))
    );
  });

  const displayTitle = (c) => (c.title && c.title.trim()) || (c.seed && c.seed.trim()) || '—';

  return (
    <div className="pg-page">
      <h2>Topic Pool</h2>
      <p className="description" style={{ marginBottom: '1rem' }}>
        Candidații pentru generare provin din semnale (RSS). Preia semnale, apoi generează candidați. Nu există sloturi prestabilite — pool-ul se umple doar când apeși butonul.
      </p>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Generează candidați</h3>
        <p className="description" style={{ marginBottom: '0.75rem' }}>
          Pas 1: Preia semnale din sursele RSS. Pas 2: Generează candidați din semnale (Topic Forge).
        </p>
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
          <Button isSecondary onClick={fetchSignals} disabled={fetching || forging} isBusy={fetching}>
            {fetching ? 'Se preiau...' : 'Preia semnale'}
          </Button>
          <Button isPrimary onClick={generateCandidates} disabled={fetching || forging} isBusy={forging}>
            {forging ? 'Se generează...' : 'Generează candidați'}
          </Button>
        </div>
        {message && <p style={{ marginTop: '0.75rem', marginBottom: 0 }}>{message}</p>}
      </div>

      <div style={{ marginBottom: '1rem' }}>
        <input
          type="text"
          placeholder="Caută după titlu, status, categorie..."
          value={filter}
          onChange={(e) => setFilter(e.target.value)}
          style={{ maxWidth: 320, padding: '6px 8px' }}
        />
      </div>

      {list.length === 0 ? (
        <div className="pg-card">
          <p className="description" style={{ marginBottom: 0 }}>
            Pool gol. Apasă «Preia semnale» apoi «Generează candidați» pentru a crea candidați din sursele RSS.
          </p>
        </div>
      ) : (
        <table className="pg-table">
          <thead>
            <tr>
              <th>ID</th>
              <th>Titlu</th>
              <th>Categorie</th>
              <th>Score</th>
              <th>Status</th>
              <th>Folosit la</th>
              <th>Acțiuni</th>
            </tr>
          </thead>
          <tbody>
            {list.slice(0, 100).map((c) => (
              <tr key={c.id}>
                <td>{c.id}</td>
                <td title={displayTitle(c)}>
                  {displayTitle(c) !== '—' ? (displayTitle(c).length > 50 ? displayTitle(c).slice(0, 50) + '…' : displayTitle(c)) : '—'}
                </td>
                <td>{c.category || '—'}</td>
                <td>{c.score != null ? c.score : '—'}</td>
                <td>{c.status || '—'}</td>
                <td>{c.used_at || '—'}</td>
                <td>
                  {c.status === 'blocked' ? (
                    <Button isSmall onClick={() => unblock(c.id)}>Deblochează</Button>
                  ) : (
                    <Button isSmall onClick={() => block(c.id)}>Blochează</Button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  );
}
