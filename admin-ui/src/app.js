/**
 * Posts Generator - Admin app root
 */
import { render, useState, useEffect } from '@wordpress/element';
import Layout from './components/Layout';
import Dashboard from './pages/Dashboard';
import Autopilot from './pages/Autopilot';
import Candidates from './pages/Candidates';
import SignalSources from './pages/SignalSources';
import ScheduleBudget from './pages/ScheduleBudget';
import Logs from './pages/Logs';
import { api } from './components/Api';

const PAGES = [
  { id: 'pg-dashboard', label: 'Panou', Component: Dashboard },
  { id: 'pg-autopilot', label: 'Autopilot', Component: Autopilot },
  { id: 'pg-signal-sources', label: 'Surse RSS', Component: SignalSources },
  { id: 'pg-candidates', label: 'Topic Pool', Component: Candidates },
  { id: 'pg-schedule-budget', label: 'Program si buget', Component: ScheduleBudget },
  { id: 'pg-logs', label: 'Jurnal', Component: Logs },
];

const TERMINAL_STATUSES = ['done', 'failed', 'needs_manual_review', 'blocked', 'cancelled'];
const ACTIVE_GUARD_SECONDS = 20 * 60;

function isRunActuallyInProgress(run) {
  const p = run?.payload || {};
  const marker = p?._in_progress;
  if (!marker || marker.step !== run?.step) return false;
  const startedAt = Number(marker.started_at || 0);
  if (!startedAt) return false;
  return (Math.floor(Date.now() / 1000) - startedAt) < ACTIVE_GUARD_SECONDS;
}

function isManualPending(run) {
  if (!run || run.status !== 'pending') return false;
  if (run.mode === 'manual') return true;
  return !run.scheduled_at;
}

function pickPendingRunToResume(runs) {
  if (!Array.isArray(runs) || runs.length === 0) return null;
  const pending = runs.filter((r) => r?.status === 'pending');
  if (!pending.length) return null;
  return pending.find((r) => isRunActuallyInProgress(r)) || pending.find((r) => isManualPending(r)) || null;
}

function App() {
  const config = window.pgAdmin?.config || {};
  const [page, setPage] = useState(config.defaultPage || 'pg-dashboard');
  const [generateNowRunId, setGenerateNowRunId] = useState(null);
  const [generateNowRun, setGenerateNowRun] = useState(null);
  const [activeRunInfo, setActiveRunInfo] = useState(null);
  const [pendingRuns, setPendingRuns] = useState([]);
  const current = PAGES.find((p) => p.id === page) || PAGES[0];
  const PageComponent = current.Component;
  const isAutopilot = page === 'pg-autopilot';

  useEffect(() => {
    let cancelled = false;
    const refreshPendingRuns = () => {
      api('/runs?status=pending')
        .then((res) => {
          if (cancelled) return;
          const pendingRunsList = Array.isArray(res.runs) ? res.runs : [];
          setPendingRuns(pendingRunsList);
          if (!activeRunInfo?.runId) {
            const pending = pickPendingRunToResume(pendingRunsList);
            if (pending && pending.id) {
              setActiveRunInfo({ runId: pending.id, status: pending.status, step: pending.step, mode: pending.mode, scheduledAt: pending.scheduled_at || null });
            }
          }
        })
        .catch(() => {
          if (!cancelled) setPendingRuns([]);
        });
    };
    refreshPendingRuns();
    const t = setInterval(refreshPendingRuns, 4000);
    return () => {
      cancelled = true;
      clearInterval(t);
    };
  }, [activeRunInfo?.runId]);

  useEffect(() => {
    if (!activeRunInfo?.runId) return undefined;
    const t = setInterval(() => {
      const shouldAdvance = activeRunInfo.status === 'pending' && (activeRunInfo.mode === 'manual' || !activeRunInfo.scheduledAt);
      const req = shouldAdvance
        ? api(`/runs/${activeRunInfo.runId}/advance`, { method: 'POST' })
        : api(`/runs/${activeRunInfo.runId}`);
      req
        .then((run) => {
          if (!run || TERMINAL_STATUSES.includes(run.status)) {
            setActiveRunInfo(null);
          } else {
            setActiveRunInfo({ runId: run.id, status: run.status, step: run.step, mode: run.mode, scheduledAt: run.scheduled_at || null });
          }
        })
        .catch(() => {});
    }, 4000);
    return () => clearInterval(t);
  }, [activeRunInfo?.runId, activeRunInfo?.status, activeRunInfo?.mode, activeRunInfo?.scheduledAt, page]);

  const cleanupBackgroundRuns = () =>
    api('/runs/cleanup-background', { method: 'POST', data: { purge_old: true } })
      .then((res) => {
        setActiveRunInfo(null);
        setGenerateNowRunId(null);
        setGenerateNowRun(null);
        return api('/runs?status=pending')
          .then((pendingRes) => {
            setPendingRuns(Array.isArray(pendingRes.runs) ? pendingRes.runs : []);
            return res;
          })
          .catch(() => res);
      });

  useEffect(() => {
    if (page === 'pg-autopilot' && activeRunInfo?.runId && !generateNowRunId && !TERMINAL_STATUSES.includes(activeRunInfo.status)) {
      setGenerateNowRunId(activeRunInfo.runId);
      api(`/runs/${activeRunInfo.runId}`)
        .then((data) => setGenerateNowRun(data))
        .catch(() => {});
    }
  }, [page, activeRunInfo?.runId, activeRunInfo?.status, generateNowRunId]);

  return (
    <Layout
      page={page}
      setPage={setPage}
      pages={PAGES}
      activeRunInfo={activeRunInfo}
      setActiveRunInfo={setActiveRunInfo}
      pendingRunsCount={pendingRuns.length}
      cleanupBackgroundRuns={cleanupBackgroundRuns}
    >
      <PageComponent
        runId={isAutopilot ? generateNowRunId : undefined}
        setRunId={isAutopilot ? setGenerateNowRunId : undefined}
        run={isAutopilot ? generateNowRun : undefined}
        setRun={isAutopilot ? setGenerateNowRun : undefined}
        setActiveRunInfo={setActiveRunInfo}
        pendingRunsCount={pendingRuns.length}
        cleanupBackgroundRuns={cleanupBackgroundRuns}
      />
    </Layout>
  );
}

const root = document.getElementById('pg-admin-root');
if (root) {
  render(<App />, root);
}
