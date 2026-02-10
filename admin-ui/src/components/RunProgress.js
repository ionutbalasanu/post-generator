/**
 * Run progress display
 */
export default function RunProgress({ run }) {
  if (!run) return null;
  return (
    <div className="pg-card">
      <h3>Progres rulare #{run.id}</h3>
      <p>Status: <span className={`pg-status ${run.status || 'pending'}`}>{run.status}</span></p>
      {run.step && <p>Pas: {run.step}</p>}
      {run.error && <p style={{ color: '#b32d2e' }}>{run.error}</p>}
    </div>
  );
}
