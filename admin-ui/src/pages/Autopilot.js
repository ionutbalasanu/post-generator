import { useState, useEffect } from '@wordpress/element';
import { Button, SelectControl, TextControl, ToggleControl } from '@wordpress/components';
import { api } from '../components/Api';
import RunProgress from '../components/RunProgress';

const ajaxUrl = window.pgAdmin?.ajaxUrl || '';
const batchNonce = window.pgAdmin?.batchNonce || '';
const FALLBACK_CATEGORIES = ['actualitate', 'politica', 'economie', 'tehnologie', 'sport', 'cultura', 'travel', 'sanatate-lifestyle', 'casa-living', 'ghiduri', 'curatenie', 'organizare', 'retete', 'gradinarit'];

const TERMINAL = ['done', 'failed', 'needs_manual_review', 'blocked', 'cancelled'];

export default function Autopilot({ runId: runIdProp, setRunId: setRunIdProp, run: runProp, setRun: setRunProp, setActiveRunInfo }) {
  const [candidates, setCandidates] = useState([]);
  const [selectedId, setSelectedId] = useState('');
  const [useCustomTopic, setUseCustomTopic] = useState(false);
  const [customSubject, setCustomSubject] = useState('');
  const [category, setCategory] = useState('auto');
  const [loading, setLoading] = useState(false);
  const [message, setMessage] = useState('');
  const [batchRunning, setBatchRunning] = useState(false);
  const [batchProgress, setBatchProgress] = useState('0/3');
  const [batchLog, setBatchLog] = useState([]);
  const [localRunId, setLocalRunId] = useState(null);
  const [localRun, setLocalRun] = useState(null);
  const runId = runIdProp !== undefined ? runIdProp : localRunId;
  const setRunId = runIdProp !== undefined ? setRunIdProp : setLocalRunId;
  const run = runProp !== undefined ? runProp : localRun;
  const setRun = runProp !== undefined ? setRunProp : setLocalRun;

  function loadCandidates() {
    api('/topics?status=active')
      .then((r) => setCandidates(r.topics || []))
      .catch(() => setCandidates([]));
  }

  useEffect(() => {
    loadCandidates();
  }, []);

  useEffect(() => {
    if (!runId) {
      setActiveRunInfo && setActiveRunInfo(null);
      return;
    }
    const t = setInterval(() => {
      api(`/runs/${runId}/advance`, { method: 'POST' })
        .then((data) => {
          setRun(data);
          if (setActiveRunInfo) setActiveRunInfo(TERMINAL.includes(data.status) ? null : { runId, status: data.status, step: data.step });
          if (TERMINAL.includes(data.status)) clearInterval(t);
        })
        .catch(() => {});
    }, 2000);
    return () => clearInterval(t);
  }, [runId]);

  function generateOne() {
    setMessage('');
    setLoading(true);
    const subject = useCustomTopic ? (customSubject || '').trim() : '';
    // When subject is empty, backend creates run without custom_subject and step_choose_topic picks from pool.
    api('/runs', { method: 'POST', data: { subject: subject || undefined, category: category || 'auto', format: 'article' } })
      .then((res) => {
        setRunId(res.runId);
        setRun({ status: 'pending', step: subject ? 'build_spec' : 'step_choose_topic' });
        setLoading(false);
        loadCandidates();
        if (setActiveRunInfo) setActiveRunInfo({ runId: res.runId, status: 'pending', step: subject ? 'build_spec' : 'step_choose_topic' });
        api(`/runs/${res.runId}/advance`, { method: 'POST' }).catch(() => {});
      })
      .catch((err) => {
        setLoading(false);
        setMessage(err?.message || err?.code || 'Eroare la crearea run-ului.');
      });
  }

  function generateFromSelected() {
    if (!selectedId) {
      setMessage('Selectează un candidat.');
      return;
    }
    setMessage('');
    setLoading(true);
    api('/runs/create-from-candidate', { method: 'POST', data: { candidate_id: parseInt(selectedId, 10) } })
      .then((res) => {
        setRunId(res.runId);
        setRun({ status: 'pending', step: 'build_spec' });
        setLoading(false);
        setSelectedId('');
        loadCandidates();
        if (setActiveRunInfo) setActiveRunInfo({ runId: res.runId, status: 'pending', step: 'build_spec' });
        api(`/runs/${res.runId}/advance`, { method: 'POST' }).catch(() => {});
      })
      .catch((err) => {
        setLoading(false);
        setMessage(err?.message || err?.code || 'Eroare.');
      });
  }

  function startBatch() {
    if (!ajaxUrl || !batchNonce || batchRunning) return;
    setBatchRunning(true);
    setBatchProgress('0/3');
    setBatchLog([]);
    setMessage('');
    const form = new FormData();
    form.append('action', 'posts_generator_generate_batch');
    form.append('nonce', batchNonce);
    fetch(ajaxUrl, { method: 'POST', body: form, credentials: 'same-origin' })
      .then((res) => res.json())
      .then((data) => {
        if (data.ok === false && data.message) {
          setBatchProgress('0/3');
          setBatchLog([{ index: 0, ok: false, error: data.message }]);
          return;
        }
        const results = data.results || [];
        const done = results.filter((r) => r.ok).length;
        setBatchProgress(`${done}/3`);
        setBatchLog(results.map((r) => ({ index: r.index, ok: r.ok, post_id: r.post_id, title: r.title || '', error: r.error || '' })));
        loadCandidates();
      })
      .catch(() => {
        setBatchProgress('0/3');
        setBatchLog([{ index: 0, ok: false, error: 'Eroare de rețea sau timeout.' }]);
      })
      .finally(() => setBatchRunning(false));
  }

  const activeCandidates = (candidates || []).filter((c) => (c.status || '') === 'active');
  const displayLabel = (c) => (c.title && c.title.trim()) || (c.seed && c.seed.trim()) || `#${c.id}`;
  const options = [
    { value: '', label: '— Alege un candidat —' },
    ...activeCandidates.slice(0, 100).map((c) => ({
      value: String(c.id),
      label: `#${c.id} ${displayLabel(c).slice(0, 45)}${displayLabel(c).length > 45 ? '…' : ''}`,
    })),
  ];

  return (
    <div className="pg-page">
      <h2>Autopilot</h2>
      <p className="description" style={{ marginBottom: '1rem' }}>
        Generează (1) cu subiect din pool sau custom. Generează (3) alege automat 3 candidați din Topic Pool.
      </p>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Generează (1)</h3>
        <ToggleControl
          label="Folosește subiect custom"
          checked={useCustomTopic}
          onChange={setUseCustomTopic}
          help={useCustomTopic ? 'Introdu subiectul în câmpul de mai jos.' : 'Dacă este dezactivat, se alege automat un candidat din Topic Pool.'}
        />
        {useCustomTopic && (
          <TextControl
            label="Subiect"
            value={customSubject}
            onChange={setCustomSubject}
            placeholder="Ex: Cum să organizezi bucătăria"
            style={{ marginTop: '0.5rem', maxWidth: 480 }}
          />
        )}
        <SelectControl
          label="Categorie WP"
          value={category}
          options={[
            { value: 'auto', label: 'Auto (alege cea mai potrivită)' },
            ...((window.pgAdmin?.config?.categories) || FALLBACK_CATEGORIES).map((s) => ({ value: s, label: s })),
          ]}
          onChange={setCategory}
          style={{ marginTop: '0.5rem', maxWidth: 320 }}
        />
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap', alignItems: 'center', marginTop: '0.75rem' }}>
          <Button
            isPrimary
            onClick={generateOne}
            disabled={loading || batchRunning}
            isBusy={loading}
          >
            {loading ? 'Se pornește...' : 'Generează (1)'}
          </Button>
          <Button isSecondary onClick={startBatch} disabled={loading || batchRunning} isBusy={batchRunning}>
            {batchRunning ? 'Se generează...' : 'Generează (3)'}
          </Button>
        </div>
        {message && <p style={{ marginTop: '0.5rem', marginBottom: 0, color: '#b32d2e' }}>{message}</p>}
        {batchRunning && <p style={{ marginTop: '0.75rem', marginBottom: 0 }}><strong>Progres:</strong> {batchProgress}</p>}
        {batchLog.length > 0 && !batchRunning && (
          <div style={{ marginTop: '1rem', padding: '0.75rem', background: '#f0f0f1', borderRadius: 4, fontSize: '13px' }}>
            <strong>Rezultate batch:</strong>
            <ul style={{ margin: '0.5rem 0 0', paddingLeft: '1.25rem' }}>
              {batchLog.map((entry) => (
                <li key={entry.index}>
                  {entry.ok ? <>✓ {entry.title || '(fără titlu)'} (ID: {entry.post_id})</> : <>✗ Articol {entry.index}: {entry.error || 'Eroare'}</>}
                </li>
              ))}
            </ul>
          </div>
        )}
      </div>

      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Generează din candidat ales</h3>
        <SelectControl
          label="Candidat"
          value={selectedId}
          options={options}
          onChange={setSelectedId}
          style={{ maxWidth: 480 }}
        />
        <div style={{ marginTop: '0.5rem' }}>
          <Button isSecondary onClick={generateFromSelected} disabled={loading || batchRunning || !selectedId}>
            Generează din candidatul selectat
          </Button>
        </div>
      </div>

      {runId && run && <RunProgress run={{ ...run, id: runId }} />}
    </div>
  );
}
