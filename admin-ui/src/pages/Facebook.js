import { useState, useEffect } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { api } from '../components/Api';

export default function Facebook() {
  const [settings, setSettings] = useState({});
  const [result, setResult] = useState(null);
  useEffect(() => {
    api('/settings').then(setSettings);
  }, []);
  function testPost() {
    setResult(null);
    api('/facebook/test-post', { method: 'POST' })
      .then((r) => setResult(r.error ? 'Eroare: ' + r.error : 'Post test trimis'))
      .catch((e) => setResult('Eroare: ' + (e.message || 'request failed')));
  }
  return (
    <div className="pg-page">
      <h2>Facebook</h2>
      <div className="pg-card">
        <p>Page ID: {settings.fb_page_id ? 'Setat' : 'Necompletat'}</p>
        <Button isPrimary onClick={testPost}>Post test</Button>
        {result && <p style={{ marginTop: '1rem' }}>{result}</p>}
      </div>
    </div>
  );
}
