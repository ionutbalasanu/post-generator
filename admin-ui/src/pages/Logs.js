import { useState, useEffect } from '@wordpress/element';
import { api } from '../components/Api';

export default function Logs() {
  const [logs, setLogs] = useState([]);
  const [runId, setRunId] = useState('');
  useEffect(() => {
    api('/logs' + (runId ? '?run_id=' + runId : '')).then((r) => setLogs(r.logs || [])).catch(() => setLogs([]));
  }, [runId]);
  return (
    <div className="pg-page">
      <h2>Jurnal</h2>
      <ul className="pg-step-list">
        {(logs || []).slice(0, 100).map((l) => (
          <li key={(l.datetime || '') + (l.run_id || '') + (l.message || '')}>
            [{l.datetime}] Run #{l.run_id} {l.step || ''}: {l.message}
          </li>
        ))}
      </ul>
    </div>
  );
}
