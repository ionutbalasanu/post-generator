import { useState, useEffect } from '@wordpress/element';
import { api } from '../components/Api';

export default function Stats() {
  const [overview, setOverview] = useState(null);
  const [posts, setPosts] = useState([]);
  useEffect(() => {
    api('/stats/overview').then(setOverview);
    api('/stats/posts').then((r) => setPosts(r.posts || []));
  }, []);
  return (
    <div className="pg-page">
      <h2>Statistici</h2>
      {overview && (
        <div className="pg-card">
          <h3>Prezentare generală</h3>
          <p>Vizualizări (ultimele zile): {overview.total_pageviews}</p>
          <p>Reach Facebook: {overview.total_fb_reach}</p>
        </div>
      )}
      <div className="pg-card">
        <h3>Top posturi</h3>
        <table className="pg-table">
          <thead><tr><th>Post</th><th>Vizualizări</th></tr></thead>
          <tbody>
            {(posts || []).map((p) => (
              <tr key={p.wp_post_id}><td>{p.title || p.wp_post_id}</td><td>{p.pageviews}</td></tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
