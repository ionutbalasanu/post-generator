import { useState, useEffect } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { api } from '../components/Api';

export default function TopicBank() {
  const [topics, setTopics] = useState([]);
  const [importMessage, setImportMessage] = useState('');
  useEffect(() => {
    api('/topics').then((r) => setTopics(r.topics || [])).catch(() => setTopics([]));
  }, []);
  function block(id) {
    api(`/topics/${id}/block`, { method: 'POST' }).then(() => api('/topics').then((r) => setTopics(r.topics || [])));
  }
  function unblock(id) {
    api(`/topics/${id}/unblock`, { method: 'POST' }).then(() => api('/topics').then((r) => setTopics(r.topics || [])));
  }
  function importDefault() {
    setImportMessage('');
    api('/topics/import-default', { method: 'POST' })
      .then((res) => {
        const n = res.imported ?? 0;
        const skipped = res.skipped ?? 0;
        const total = res.total ?? (n + skipped);
        if (n > 0) {
          setImportMessage(`${n} subiecte importate (${skipped} sărite din ${total}).`);
        } else {
          setImportMessage(`Nimic nou de importat (${skipped} sărite din ${total}).`);
        }
        return api('/topics').then((r) => setTopics(r.topics || []));
      })
      .catch(() => setImportMessage('Eroare la import.'));
  }
  return (
    <div className="pg-page">
      <h2>Banca de subiecte</h2>
      <p className="description" style={{ marginBottom: '1rem' }}>
        Subiectele sunt idei de articole. Cele implicite (butonul de mai jos) provin din fișierul <code>assets/default-topics.json</code> din plugin (curățenie, organizare, rețete, grădinărit). Le poți folosi pentru generare automată sau ca inspirație când scrii manual subiectul în „Generează acum”.
      </p>
      <Button onClick={importDefault}>Importă subiecte implicite</Button>
      {importMessage && <p style={{ marginTop: '0.5rem', marginBottom: 0 }}>{importMessage}</p>}
      <table className="pg-table">
        <thead>
          <tr><th>ID</th><th>Seed</th><th>Categorie</th><th>Status</th><th>Acțiuni</th></tr>
        </thead>
        <tbody>
          {(topics || []).slice(0, 50).map((t) => (
            <tr key={t.id}>
              <td>{t.id}</td><td>{t.seed}</td><td>{t.category}</td><td>{t.status}</td>
              <td>{t.status === 'blocked' ? <Button isSmall onClick={() => unblock(t.id)}>Deblochează</Button> : <Button isSmall onClick={() => block(t.id)}>Blochează</Button>}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
