import { useState, useEffect, useRef } from '@wordpress/element';
import { Button, Modal } from '@wordpress/components';
import { api } from '../components/Api';
import { STEP_LABELS } from '../components/Layout';

function runTitle(run) {
  const p = run.payload || {};
  return p.title || (p.brief && p.brief.title) || run.custom_subject || `#${run.id}`;
}

const TERMINAL_STATUSES = ['done', 'failed', 'needs_manual_review', 'blocked', 'cancelled'];

export default function Dashboard({ setActiveRunInfo, cleanupBackgroundRuns, pendingRunsCount = 0 }) {
  const [runs, setRuns] = useState([]);
  const [reviewRunId, setReviewRunId] = useState(null);
  const [reviewRun, setReviewRun] = useState(null);
  const [retryInProgress, setRetryInProgress] = useState(false);
  const [retryRunState, setRetryRunState] = useState(null);
  const pollRef = useRef(null);
  useEffect(() => {
    let cancelled = false;
    const refreshRuns = () => {
      api('/runs').then((r) => {
        if (!cancelled) setRuns(r.runs || []);
      }).catch(() => {
        if (!cancelled) setRuns([]);
      });
    };
    refreshRuns();
    const t = setInterval(refreshRuns, 5000);
    return () => {
      cancelled = true;
      clearInterval(t);
    };
  }, []);
  useEffect(() => {
    if (!reviewRunId) {
      setReviewRun(null);
      setRetryRunState(null);
      return;
    }
    setRetryRunState(null);
    if (retryInProgress) return;
    api(`/runs/${reviewRunId}`)
      .then((r) => setReviewRun(r))
      .catch(() => setReviewRun(null));
  }, [reviewRunId, retryInProgress]);
  useEffect(() => {
    if (!retryInProgress || !reviewRunId || !setActiveRunInfo) return;
    const t = setInterval(() => {
      api(`/runs/${reviewRunId}/advance`, { method: 'POST' })
        .then((data) => {
          setRetryRunState(data);
          setActiveRunInfo({ runId: reviewRunId, status: data.status, step: data.step });
          if (TERMINAL_STATUSES.includes(data.status)) {
            clearInterval(t);
            setRetryInProgress(false);
            setActiveRunInfo(null);
            setReviewRun(data);
            api('/runs').then((r) => setRuns(r.runs || [])).catch(() => {});
          }
        })
        .catch(() => {});
    }, 2000);
    return () => clearInterval(t);
  }, [retryInProgress, reviewRunId, setActiveRunInfo]);
  const today = runs.filter((r) => r.scheduled_at && r.scheduled_at.startsWith(new Date().toISOString().slice(0, 10)));
  const pending = runs.filter((r) => r.status === 'pending');
  const failed = runs.filter((r) => r.status === 'failed');
  const needsReview = runs.filter((r) => r.status === 'needs_manual_review');

  function cancelRun(runId, e) {
    e.preventDefault();
    api(`/runs/${runId}/cancel`, { method: 'POST' })
      .then(() => api('/runs').then((r) => setRuns(r.runs || [])))
      .catch(() => {});
  }

  return (
    <div className="pg-page">
      <h2>Panou</h2>
      <div className="pg-card" style={{ marginBottom: '1rem' }}>
        <h3 style={{ marginTop: 0 }}>Stare rulări background</h3>
        <p>
          Rulări pending acum: <strong>{pendingRunsCount}</strong>
        </p>
        {cleanupBackgroundRuns && (
          <Button
            isDestructive
            onClick={() => {
              if (!window.confirm('Oprești și cureți toate rulările vechi/background?')) return;
              cleanupBackgroundRuns().then(() => api('/runs').then((r) => setRuns(r.runs || []))).catch(() => {});
            }}
          >
            Oprește + curăță rulări vechi/background
          </Button>
        )}
      </div>
      {pending.length > 0 && (
        <div className="pg-card" style={{ marginBottom: '1rem', borderLeft: '4px solid #d63638' }}>
          <h3 style={{ marginTop: 0 }}>Rulări în curs</h3>
          <p className="description" style={{ marginBottom: '0.75rem' }}>
            Run-uri blocate sau pornite din greșeală pot fi oprite cu „Oprește”.
          </p>
          <ul className="pg-step-list">
            {pending.slice(0, 10).map((r) => (
              <li key={r.id}>
                #{r.id} – {runTitle(r)} – {r.step || '-'}
                <Button isDestructive isLink onClick={(e) => cancelRun(r.id, e)} style={{ marginLeft: '0.5rem' }}>
                  Oprește
                </Button>
              </li>
            ))}
          </ul>
        </div>
      )}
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
        <h3>Necesită revizie manuală</h3>
        <p className="description" style={{ marginBottom: '0.75rem' }}>
          Rulări oprite după depășirea numărului de încercări (ex. prea multe titluri/liste). Poți vedea conținutul și reîncearcă pipeline-ul.
        </p>
        {needsReview.length ? (
          <ul className="pg-step-list">
            {needsReview.slice(0, 10).map((r) => (
              <li key={r.id}>
                #{r.id} – {runTitle(r)} – {r.step || ''}
                <Button isLink onClick={() => setReviewRunId(r.id)} style={{ marginLeft: '0.5rem' }}>
                  Detalii
                </Button>
              </li>
            ))}
          </ul>
        ) : (
          <p>Nicio rulare în așteptarea reviziei.</p>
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
      {reviewRunId && (
        <Modal
          title={retryInProgress ? `Rulare #${reviewRunId} – în curs` : `Rulare #${reviewRunId} – Necesită revizie`}
          onRequestClose={() => !retryInProgress && setReviewRunId(null)}
          style={{ maxWidth: 640 }}
        >
          {reviewRun ? (
            <>
              {retryInProgress ? (
                <div className="pg-progress-inline">
                  <span className="pg-progress-spinner" aria-hidden />
                  <div>
                    <p style={{ margin: 0, fontWeight: 600 }}>
                      {retryRunState
                        ? (STEP_LABELS[retryRunState.step] || retryRunState.step || retryRunState.status)
                        : 'Pornire...'}
                    </p>
                    <p style={{ margin: '0.25rem 0 0', fontSize: 12, color: '#50575e' }}>
                      Status: {retryRunState?.status || 'pending'} · Pas: {retryRunState?.step || '-'}
                    </p>
                  </div>
                </div>
              ) : TERMINAL_STATUSES.includes(reviewRun.status) && retryRunState ? (
                <div style={{ padding: '0.75rem', background: '#f0f0f1', borderRadius: 4, marginBottom: 12 }}>
                  <p style={{ margin: 0 }}>
                    Run finalizat. Status: <strong>{reviewRun.status}</strong>
                    {reviewRun.status === 'done' && ' – articolul a fost programat în WordPress.'}
                    {reviewRun.status === 'needs_manual_review' && ' – va reapărea în lista „Necesită revizie”.'}
                  </p>
                  <Button isSecondary onClick={() => setReviewRunId(null)} style={{ marginTop: 8 }}>Închide</Button>
                </div>
              ) : null}
              {!retryInProgress && (
                <>
                  <p><strong>Titlu:</strong> {runTitle(reviewRun)}</p>
                  <p><strong>Status:</strong> {reviewRun.status} · <strong>Pas:</strong> {reviewRun.step || '-'}</p>
                  {reviewRun.error && <p style={{ color: '#b32d2e' }}>{reviewRun.error}</p>}
                  <p><strong>Conținut (fragment):</strong></p>
                  <div style={{ maxHeight: 240, overflow: 'auto', padding: 8, background: '#f0f0f1', borderRadius: 4, fontSize: 13, whiteSpace: 'pre-wrap' }}>
                    {(reviewRun.payload && reviewRun.payload.content) ? String(reviewRun.payload.content).slice(0, 4000) : '(fără conținut)'}
                  </div>
                  <p style={{ marginTop: 12 }}>
                    <Button isSecondary onClick={() => setReviewRunId(null)} style={{ marginRight: 8 }}>Închide</Button>
                    <Button
                      isPrimary
                      disabled={retryInProgress}
                      isBusy={retryInProgress}
                      onClick={() => {
                        setRetryInProgress(true);
                        setRetryRunState(null);
                        setActiveRunInfo && setActiveRunInfo({ runId: reviewRunId, status: 'pending', step: 'build_spec' });
                        api(`/runs/${reviewRunId}/retry`, { method: 'POST' })
                          .then((data) => {
                            setRetryRunState(data);
                            api(`/runs/${reviewRunId}/advance`, { method: 'POST' }).then((d) => setRetryRunState(d)).catch(() => {});
                          })
                          .catch(() => setRetryInProgress(false));
                      }}
                    >
                      Reîncearcă (de la build_spec)
                    </Button>
                  </p>
                </>
              )}
              {retryInProgress && (
                <p style={{ marginTop: 12 }}>
                  <Button isSecondary disabled>Se rulează... (avansare la fiecare 2 sec)</Button>
                </p>
              )}
            </>
          ) : (
            <p>Se încarcă...</p>
          )}
        </Modal>
      )}
    </div>
  );
}
