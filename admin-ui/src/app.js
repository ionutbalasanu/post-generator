/**
 * Posts Generator – Admin app root
 */
import { render, useState } from '@wordpress/element';
import Layout from './components/Layout';
import Dashboard from './pages/Dashboard';
import Autopilot from './pages/Autopilot';
import Candidates from './pages/Candidates';
import Voice from './pages/Voice';
import ScheduleBudget from './pages/ScheduleBudget';
import Facebook from './pages/Facebook';
import Stats from './pages/Stats';
import Logs from './pages/Logs';
import SignalSources from './pages/SignalSources';
import Signals from './pages/Signals';

const PAGES = [
  { id: 'pg-dashboard', label: 'Panou', Component: Dashboard },
  { id: 'pg-autopilot', label: 'Autopilot', Component: Autopilot },
  { id: 'pg-candidates', label: 'Topic Pool', Component: Candidates },
  { id: 'pg-signal-sources', label: 'Signal Sources', Component: SignalSources },
  { id: 'pg-signals', label: 'Semnale', Component: Signals },
  { id: 'pg-voice', label: 'Voce', Component: Voice },
  { id: 'pg-schedule-budget', label: 'Program și buget', Component: ScheduleBudget },
  { id: 'pg-facebook', label: 'Facebook', Component: Facebook },
  { id: 'pg-stats', label: 'Statistici', Component: Stats },
  { id: 'pg-logs', label: 'Jurnal', Component: Logs },
];

function App() {
  const config = window.pgAdmin?.config || {};
  const [page, setPage] = useState(config.defaultPage || 'pg-dashboard');
  const [generateNowRunId, setGenerateNowRunId] = useState(null);
  const [generateNowRun, setGenerateNowRun] = useState(null);
  const current = PAGES.find((p) => p.id === page) || PAGES[0];
  const PageComponent = current.Component;
  const isAutopilot = page === 'pg-autopilot';
  return (
    <Layout page={page} setPage={setPage} pages={PAGES}>
      <PageComponent
        runId={isAutopilot ? generateNowRunId : undefined}
        setRunId={isAutopilot ? setGenerateNowRunId : undefined}
        run={isAutopilot ? generateNowRun : undefined}
        setRun={isAutopilot ? setGenerateNowRun : undefined}
      />
    </Layout>
  );
}

const root = document.getElementById('pg-admin-root');
if (root) {
  render(<App />, root);
}
