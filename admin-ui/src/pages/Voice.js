import { useState, useEffect } from '@wordpress/element';
import { Button, TextControl, TextareaControl } from '@wordpress/components';
import { api } from '../components/Api';

export default function Voice() {
  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(true);
  const [newText, setNewText] = useState('');
  const [newTags, setNewTags] = useState('');
  const [newWeight, setNewWeight] = useState('100');
  const [adding, setAdding] = useState(false);
  const [editId, setEditId] = useState(null);
  const [editText, setEditText] = useState('');
  const [editTags, setEditTags] = useState('');
  const [editWeight, setEditWeight] = useState('100');

  function loadItems() {
    setLoading(true);
    api('/voice')
      .then((r) => setItems(r.items || []))
      .catch(() => setItems([]))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    loadItems();
  }, []);

  function handleAdd() {
    if (!newText.trim()) return;
    setAdding(true);
    api('/voice', {
      method: 'POST',
      data: { text: newText.trim(), tags: newTags.trim(), weight: parseInt(newWeight, 10) || 100 },
    })
      .then(() => {
        setNewText('');
        setNewTags('');
        setNewWeight('100');
        loadItems();
      })
      .catch(() => {})
      .finally(() => setAdding(false));
  }

  function handleToggle(id) {
    api(`/voice/${id}/toggle`, { method: 'POST' }).then(() => loadItems()).catch(() => {});
  }

  function startEdit(item) {
    setEditId(item.id);
    setEditText(item.text || '');
    setEditTags(item.tags || '');
    setEditWeight(String(item.weight || 100));
  }

  function cancelEdit() {
    setEditId(null);
  }

  function saveEdit() {
    if (!editText.trim()) return;
    api('/voice', {
      method: 'PUT',
      data: { id: editId, text: editText.trim(), tags: editTags.trim(), weight: parseInt(editWeight, 10) || 100 },
    })
      .then(() => {
        setEditId(null);
        loadItems();
      })
      .catch(() => {});
  }

  return (
    <div className="pg-page">
      <h2>Voce editorială</h2>
      <p style={{ color: '#666', marginBottom: '1rem' }}>
        Fragmentele de voce definesc tonul articolelor generate. La fiecare generare, câteva fragmente active
        sunt incluse în prompt pentru a menține consistența vocii. Folosește <strong>tag-uri</strong> (ex: „intro",
        „checklist", „cta") pentru a indica unde se potrivesc. <strong>Greutatea</strong> (weight) influențează
        cât de des e selectat un fragment (valoare mai mare = mai frecvent).
      </p>

      {/* ── Add form ───────────────────────────────────── */}
      <div className="pg-card" style={{ marginBottom: '1.5rem' }}>
        <h3 style={{ marginTop: 0 }}>Adaugă fragment de voce</h3>
        <TextareaControl
          label="Text"
          value={newText}
          onChange={setNewText}
          placeholder="Ex: Ai doar 10 minute? Perfect, asta e tot ce ai nevoie."
          rows={2}
          style={{ maxWidth: '600px' }}
        />
        <div style={{ display: 'flex', gap: '1rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
          <TextControl
            label="Tag-uri (opțional, separate cu virgulă)"
            value={newTags}
            onChange={setNewTags}
            placeholder="intro, cta, checklist"
            style={{ maxWidth: '260px' }}
          />
          <TextControl
            label="Greutate"
            type="number"
            value={newWeight}
            onChange={setNewWeight}
            style={{ maxWidth: '100px' }}
          />
          <Button isPrimary onClick={handleAdd} disabled={adding || !newText.trim()}>
            {adding ? 'Se adaugă…' : 'Adaugă'}
          </Button>
        </div>
      </div>

      {/* ── Items table ────────────────────────────────── */}
      {loading ? (
        <p>Se încarcă…</p>
      ) : items.length === 0 ? (
        <div className="pg-card" style={{ textAlign: 'center', padding: '2rem' }}>
          <p style={{ fontSize: '1.1em', margin: 0 }}>Niciun fragment de voce definit.</p>
          <p style={{ color: '#888' }}>Adaugă câteva fragmente mai sus pentru a personaliza tonul articolelor.</p>
        </div>
      ) : (
        <table className="pg-table" style={{ width: '100%' }}>
          <thead>
            <tr>
              <th style={{ width: '40px' }}>ID</th>
              <th>Text</th>
              <th style={{ width: '140px' }}>Tag-uri</th>
              <th style={{ width: '70px' }}>Weight</th>
              <th style={{ width: '60px' }}>Activ</th>
              <th style={{ width: '140px' }}>Acțiuni</th>
            </tr>
          </thead>
          <tbody>
            {items.map((v) =>
              editId === Number(v.id) ? (
                <tr key={v.id} style={{ background: '#fffde7' }}>
                  <td>{v.id}</td>
                  <td>
                    <TextareaControl value={editText} onChange={setEditText} rows={2} />
                  </td>
                  <td>
                    <TextControl value={editTags} onChange={setEditTags} />
                  </td>
                  <td>
                    <TextControl type="number" value={editWeight} onChange={setEditWeight} />
                  </td>
                  <td>{v.enabled ? 'Da' : 'Nu'}</td>
                  <td>
                    <Button isSmall isPrimary onClick={saveEdit} style={{ marginRight: '4px' }}>
                      Salvează
                    </Button>
                    <Button isSmall onClick={cancelEdit}>
                      Anulează
                    </Button>
                  </td>
                </tr>
              ) : (
                <tr key={v.id} style={{ opacity: v.enabled ? 1 : 0.5 }}>
                  <td>{v.id}</td>
                  <td>{v.text}</td>
                  <td>{v.tags || '–'}</td>
                  <td>{v.weight}</td>
                  <td>{v.enabled ? 'Da' : 'Nu'}</td>
                  <td>
                    <Button isSmall onClick={() => handleToggle(v.id)} style={{ marginRight: '4px' }}>
                      {v.enabled ? 'Dezactivează' : 'Activează'}
                    </Button>
                    <Button isSmall onClick={() => startEdit(v)}>
                      Editează
                    </Button>
                  </td>
                </tr>
              )
            )}
          </tbody>
        </table>
      )}
    </div>
  );
}
