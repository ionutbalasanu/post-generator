import { useState, useEffect } from '@wordpress/element';
import { Button, TextControl, SelectControl } from '@wordpress/components';
import { api } from '../components/Api';
import RunProgress from '../components/RunProgress';

const config = window.pgAdmin?.config || {};
const categories = config.categories || ['actualitate', 'politica', 'economie', 'tehnologie', 'sport', 'cultura', 'travel', 'sanatate-lifestyle', 'casa-living', 'ghiduri', 'curatenie', 'organizare', 'retete', 'gradinarit'];
const ajaxUrl = window.pgAdmin?.ajaxUrl || '';
const batchNonce = window.pgAdmin?.batchNonce || '';

const TERMINAL = ['done', 'failed', 'needs_manual_review', 'blocked'];

export default function GenerateNow({ runId: runIdProp, setRunId: setRunIdProp, run: runProp, setRun: setRunProp, setActiveRunInfo }) {
  const [subject, setSubject] = useState('');
  const [category, setCategory] = useState('auto');
  const [localRunId, setLocalRunId] = useState(null);
  const [localRun, setLocalRun] = useState(null);
  const [loading, setLoading] = useState(false);
  const [batchRunning, setBatchRunning] = useState(false);
  const [batchProgress, setBatchProgress] = useState('0/3');
  const [batchLog, setBatchLog] = useState([]);
  const runId = runIdProp !== undefined ? runIdProp : localRunId;
  const setRunId = setRunIdProp !== undefined ? setRunIdProp : setLocalRunId;
  const run = runProp !== undefined ? runProp : localRun;
  const setRun = setRunProp !== undefined ? setRunProp : setLocalRun;

  useEffect(() => {
    if (!runId) return;
    const t = setInterval(() => {
      api(`/runs/${runId}/advance`, { method: 'POST' })
        .then((data) => {
          setRun(data);
          if (['done', 'failed', 'needs_manual_review', 'blocked'].includes(data.status)) clearInterval(t);
        })
        .catch(() => {
          // Do not stop polling on error; keep retrying so transient failures don't leave UI stuck
        });
    }, 2000);
    return () => clearInterval(t);
  }, [runId]);

  function start() {
    if (!subject.trim()) return;
    setLoading(true);
    api('/runs', { method: 'POST', data: { subject: subject.trim(), category, format: 'article' } })
      .then((res) => {
        setRunId(res.runId);
        setRun({ status: 'pending', step: 'build_brief' });
        setLoading(false);
        if (setActiveRunInfo) setActiveRunInfo({ runId: res.runId, status: 'pending', step: 'build_brief' });
        api(`/runs/${res.runId}/advance`, { method: 'POST' }).catch(() => {});
      })
      .catch(() => setLoading(false));
  }

  function startBatch() {
    if (!ajaxUrl || !batchNonce || batchRunning) return;
    setBatchRunning(true);
    setBatchProgress('0/3');
    setBatchLog([]);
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
      })
      .catch(() => {
        setBatchProgress('0/3');
        setBatchLog([{ index: 0, ok: false, error: 'Eroare de rețea sau timeout.' }]);
      })
      .finally(() => setBatchRunning(false));
  }

  return (
    <div className="pg-page">
      <h2>Generează acum</h2>
      <div className="pg-card">
        <TextControl label="Subiect" value={subject} onChange={setSubject} />
        <SelectControl
          label="Categorie WP"
          value={category}
          onChange={setCategory}
          options={[{ value: 'auto', label: 'Auto (alege cea mai potrivită)' }, ...categories.map((c) => ({ value: c, label: c }))]}
        />
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap', marginTop: '0.5rem' }}>
          <Button isPrimary onClick={start} disabled={loading || batchRunning || !subject.trim()}>
            {loading ? 'Se pornește...' : 'Pornește rularea'}
          </Button>
          <Button isSecondary onClick={startBatch} disabled={loading || batchRunning || !ajaxUrl}>
            {batchRunning ? 'Se generează...' : 'Generează 3 articole'}
          </Button>
        </div>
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
      {runId && run && <RunProgress run={{ ...run, id: runId }} />}
    </div>
  );
}
