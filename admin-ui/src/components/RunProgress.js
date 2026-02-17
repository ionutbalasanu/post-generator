/**
 * Run progress display
 */
export default function RunProgress({ run }) {
  if (!run) return null;
  const needsReview = run.status === 'needs_manual_review';
  const payload = run.payload || {};
  const pipelineVersion = run.pipeline_version || payload.pipeline_version || 'v1';
  const safeMode = Boolean(run.safe_mode || payload.safe_mode);
  const safeModeReason = run.safe_mode_reason || payload.safe_mode_reason || '';
  const tokenTotal = Number(run.token_spent_total ?? payload.token_spent_total ?? 0);
  const tokenByStep = run.token_spent_by_step || payload.token_spent_by_step || {};
  const budget = run.budget || payload.budget || null;
  const lastIssues = run.last_issues || payload.last_issues || [];

  return (
    <div className="pg-card">
      <h3>Progres rulare #{run.id}</h3>
      <p>Status: <span className={`pg-status ${run.status || 'pending'}`}>{run.status}</span></p>
      {run.step && <p>Pas: {run.step}</p>}
      <p>Pipeline: <strong>{pipelineVersion}</strong></p>
      <p>Safe mode: <strong>{safeMode ? 'ON' : 'OFF'}</strong>{safeModeReason ? ` (${safeModeReason})` : ''}</p>
      <p>Tokens total: <strong>{tokenTotal}</strong></p>
      {budget && <p>Buget tokens: <strong>{budget.limit_total || '-'}</strong>{budget.exceeded ? ' (depasit)' : ''}</p>}
      {tokenByStep && Object.keys(tokenByStep).length > 0 && (
        <p style={{ fontSize: 12, color: '#555' }}>
          Tokens pe pasi: {Object.entries(tokenByStep).map(([k, v]) => `${k}:${v}`).join(' · ')}
        </p>
      )}
      {run.error && <p style={{ color: '#b32d2e' }}>{run.error}</p>}
      {Array.isArray(lastIssues) && lastIssues.length > 0 && (
        <p style={{ fontSize: 12, color: '#b32d2e' }}>
          Ultime issues: {lastIssues.slice(0, 3).map((i) => i?.message || i?.code || '').filter(Boolean).join(' | ')}
        </p>
      )}
      {needsReview && (
        <p style={{ marginTop: 8, padding: 8, background: '#fcf0f1', borderRadius: 4 }}>
          Acest run necesita revizie manuala. Mergi la <strong>Panou</strong> - sectiunea <strong>Necesita revizie manuala</strong> pentru detalii si optiunea de reincearca.
        </p>
      )}
    </div>
  );
}
