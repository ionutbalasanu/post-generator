import { api } from './Api';

/**
 * Human-readable step labels for progress display
 */
export const STEP_LABELS = {
  step_choose_topic: 'Alegere subiect',
  build_spec: 'Specificatii',
  build_brief: 'Brief',
  prewrite_gate: 'Prewrite gate',
  research_pack: 'Cercetare',
  write_excerpt: 'Scriere excerpt',
  excerpt_gate: 'Validare excerpt',
  expand_draft: 'Extindere draft',
  value_precheck: 'Precheck structural',
  write_draft: 'Scriere draft',
  edit_pass: 'Editare',
  value_gate: 'Verificare calitate',
  edit_fix: 'Corectare structura',
  fact_safety: 'Verificare fapte',
  safety_rewrite: 'Rescriere siguranta',
  qa_gate: 'QA',
  uniqueness_gate: 'Unicitate',
  intro_headings_rewrite: 'Rescriere titluri',
  seo_social: 'SEO / social',
  media: 'Imagine',
  schedule_wp: 'Programare WP',
  facebook_post: 'Post Facebook',
  collect_insights: 'Insights',
};

/**
 * Layout with nav tabs and optional global run progress bar
 */
export default function Layout({ page, setPage, pages, children, activeRunInfo, setActiveRunInfo }) {
  const stepLabel = activeRunInfo?.step ? (STEP_LABELS[activeRunInfo.step] || activeRunInfo.step) : '';

  const handleCancelRun = () => {
    if (!activeRunInfo?.runId || !setActiveRunInfo) return;
    api(`/runs/${activeRunInfo.runId}/cancel`, { method: 'POST' })
      .then(() => setActiveRunInfo(null))
      .catch(() => setActiveRunInfo(null));
  };

  return (
    <div>
      {activeRunInfo && (
        <div className="pg-global-progress">
          <span className="pg-global-progress-spinner" aria-hidden />
          <span className="pg-global-progress-text">
            Rulare #{activeRunInfo.runId} in curs: {stepLabel || activeRunInfo.step || activeRunInfo.status}
          </span>
          {setActiveRunInfo && (
            <button type="button" className="pg-global-progress-stop" onClick={handleCancelRun}>
              Opreste
            </button>
          )}
        </div>
      )}
      <nav className="pg-nav">
        {pages.map((p) => (
          <a
            key={p.id}
            href="#"
            className={page === p.id ? 'active' : ''}
            onClick={(e) => {
              e.preventDefault();
              setPage(p.id);
            }}
          >
            {p.label}
          </a>
        ))}
      </nav>
      {children}
    </div>
  );
}