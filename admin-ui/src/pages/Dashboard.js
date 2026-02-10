import { useState, useEffect } from '@wordpress/element';
import { api } from '../components/Api';

export default function Dashboard() {
  const [runs, setRuns] = useState([]);
  useEffect(() => {
    api('/runs').then((r) => setRuns(r.runs || [])).catch(() => setRuns([]));
  }, []);
  const today = runs.filter((r) => r.scheduled_at && r.scheduled_at.startsWith(new Date().toISOString().slice(0, 10)));
  const failed = runs.filter((r) => r.status === 'failed');
  return (
    <div className="pg-page">
      <h2>Panou</h2>
      <div className="pg-card">
        <h3>Rulări planificate azi</h3>
        {today.length ? (
          <ul className="pg-step-list">
            {today.slice(0, 10).map((r) => (
              <li key={r.id}>#{r.id} – {r.custom_subject || '-'} – {r.status}</li>
            ))}
          </ul>
        ) : (
          <p>Nicio rulare planificată pentru azi.</p>
        )}
      </div>
      <div className="pg-card">
        <h3>Ultimele erori</h3>
        {failed.length ? (
          <ul className="pg-step-list">
            {failed.slice(0, 5).map((r) => (
              <li key={r.id}>#{r.id} – {r.error || ''}</li>
            ))}
          </ul>
        ) : (
          <p>Nicio eroare.</p>
        )}
      </div>
    </div>
  );
}
