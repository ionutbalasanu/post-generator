import { useState, useEffect } from '@wordpress/element';
import { Button, SelectControl } from '@wordpress/components';
import { api } from '../components/Api';

const config = window.pgAdmin?.config || {};
const categoryOptions = (config.categories || ['actualitate', 'politica', 'economie', 'tehnologie', 'sport', 'cultura', 'travel', 'sanatate-lifestyle', 'casa-living', 'ghiduri', 'curatenie', 'organizare', 'retete', 'gradinarit']).map((s) => ({ value: s, label: s }));

export default function Candidates({ setActiveRunInfo }) {
  const [candidates, setCandidates] = useState([]);
  const [filter, setFilter] = useState('');
  const [fetching, setFetching] = useState(false);
  const [forging, setForging] = useState(false);
  const [deletingUsed, setDeletingUsed] = useState(false);
  const [message, setMessage] = useState('');
  const [updatingId, setUpdatingId] = useState(null);
  const [generatingId, setGeneratingId] = useState(null);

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
      })
      .catch(() => {
        setMessage('Eroare la preluarea semnalelor.');
      })
      .finally(() => setFetching(false));
  }

  function generateCandidates() {
    setMessage('');
    setForging(true);
    api('/autopilot/build-candidates', { method: 'POST' })
      .then((res) => {
        const inserted = res.inserted ?? 0;
        const processed = res.processed ?? 0;
        setMessage(inserted > 0 ? `${inserted} candidati creati (din ${processed} semnale).` : processed > 0 ? 'Niciun candidat nou (semnale deja procesate).' : 'Ruleaza mai intai "Preia semnale".');
        load();
      })
      .catch(() => {
        setMessage('Eroare la generarea candidatilor.');
        load();
      })
      .finally(() => setForging(false));
  }

  function deleteUsedCandidates() {
    if (!window.confirm('Stergi toti candidatii cu status "used"?')) return;
    setMessage('');
    setDeletingUsed(true);
    api('/topics/delete-used', { method: 'POST' })
      .then((res) => {
        const deleted = res?.deleted ?? 0;
        setMessage(`Candidati utilizati stersi: ${deleted}.`);
        load();
      })
      .catch(() => {
        setMessage('Eroare la stergerea candidatilor utilizati.');
      })
      .finally(() => setDeletingUsed(false));
  }

  function generateFromCandidate(id) {
    if (!id) return;
    setMessage('');
    setGeneratingId(id);
    api('/runs/create-from-candidate', { method: 'POST', data: { candidate_id: parseInt(id, 10) } })
      .then((res) => {
        const runId = res?.runId;
        if (runId && setActiveRunInfo) {
          setActiveRunInfo({ runId, status: 'pending', step: 'build_spec' });
        }
        if (runId) {
          api(`/runs/${runId}/advance`, { method: 'POST' }).catch(() => {});
          setMessage(`Generare pornita pentru candidatul #${id} (run #${runId}).`);
        } else {
          setMessage(`Generare pornita pentru candidatul #${id}.`);
        }
      })
      .catch((err) => {
        setMessage(err?.message || err?.code || `Eroare la generare pentru candidatul #${id}.`);
      })
      .finally(() => setGeneratingId(null));
  }

  function block(id) {
    api(`/topics/${id}/block`, { method: 'POST' }).then(() => load()).catch(() => {});
  }

  function unblock(id) {
    api(`/topics/${id}/unblock`, { method: 'POST' }).then(() => load()).catch(() => {});
  }

  function updateCategory(id, newCategory) {
    if (!id || !newCategory) return;
    setUpdatingId(id);
    api('/topics', { method: 'PUT', data: { id, category: newCategory } })
      .then(() => load())
      .catch(() => {})
      .finally(() => setUpdatingId(null));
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

  const displayTitle = (c) => (c.title && c.title.trim()) || (c.seed && c.seed.trim()) || '-';

  return (
    <div className="pg-page">
      <h2>Topic Pool</h2>
      <p className="description" style={{ marginBottom: '1rem' }}>
        Poti genera articol direct din fiecare candidat.
      </p>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Actualizare pool</h3>
        <p className="description" style={{ marginBottom: '0.75rem' }}>
          Pas 1: Preia semnale. Pas 2: Genereaza candidati.
        </p>
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
          <Button isSecondary onClick={fetchSignals} disabled={fetching || forging || deletingUsed || generatingId !== null} isBusy={fetching}>
            {fetching ? 'Se preiau...' : 'Preia semnale'}
          </Button>
          <Button isPrimary onClick={generateCandidates} disabled={fetching || forging || deletingUsed || generatingId !== null} isBusy={forging}>
            {forging ? 'Se genereaza...' : 'Genereaza candidati'}
          </Button>
          <Button
            isDestructive
            onClick={deleteUsedCandidates}
            disabled={fetching || forging || deletingUsed || generatingId !== null}
            isBusy={deletingUsed}
          >
            {deletingUsed ? 'Se sterg...' : 'Sterge candidatii utilizati'}
          </Button>
        </div>
        {message && <p style={{ marginTop: '0.75rem', marginBottom: 0 }}>{message}</p>}
      </div>

      <div style={{ marginBottom: '1rem' }}>
        <input
          type="text"
          placeholder="Cauta dupa titlu, status, categorie..."
          value={filter}
          onChange={(e) => setFilter(e.target.value)}
          style={{ maxWidth: 320, padding: '6px 8px' }}
        />
      </div>

      {list.length === 0 ? (
        <div className="pg-card">
          <p className="description" style={{ marginBottom: 0 }}>
            Pool gol. Apasa "Preia semnale", apoi "Genereaza candidati".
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
              <th>Actiuni</th>
            </tr>
          </thead>
          <tbody>
            {list.slice(0, 100).map((c) => (
              <tr key={c.id}>
                <td>{c.id}</td>
                <td title={displayTitle(c)}>
                  {displayTitle(c) !== '-' ? (displayTitle(c).length > 50 ? `${displayTitle(c).slice(0, 50)}...` : displayTitle(c)) : '-'}
                </td>
                <td>
                  <SelectControl
                    value={c.category || ''}
                    options={[{ value: '', label: '-' }, ...categoryOptions]}
                    onChange={(val) => updateCategory(c.id, val)}
                    disabled={updatingId === c.id || generatingId === c.id}
                    style={{ minWidth: 140, margin: 0 }}
                  />
                </td>
                <td>{c.score != null ? c.score : '-'}</td>
                <td>{c.status || '-'}</td>
                <td>{c.used_at || '-'}</td>
                <td>
                  <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
                    <Button
                      isPrimary
                      isSmall
                      onClick={() => generateFromCandidate(c.id)}
                      disabled={generatingId !== null}
                      isBusy={generatingId === c.id}
                    >
                      {generatingId === c.id ? 'Pornire...' : 'Genereaza'}
                    </Button>
                    {c.status === 'blocked' ? (
                      <Button isSmall onClick={() => unblock(c.id)} disabled={generatingId === c.id}>Deblocheaza</Button>
                    ) : (
                      <Button isSmall onClick={() => block(c.id)} disabled={generatingId === c.id}>Blocheaza</Button>
                    )}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  );
}
