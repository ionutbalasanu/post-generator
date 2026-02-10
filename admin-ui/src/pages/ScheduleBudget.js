import { useState, useEffect } from '@wordpress/element';
import { Button, CheckboxControl, TextControl, TextareaControl } from '@wordpress/components';
import { api } from '../components/Api';

export default function ScheduleBudget() {
  const [settings, setSettings] = useState({});
  const [saving, setSaving] = useState(false);
  const [saveResult, setSaveResult] = useState(null);
  useEffect(() => {
    api('/settings').then(setSettings).catch(() => {});
  }, []);
  const s = settings || {};

  function handleSave() {
    setSaving(true);
    setSaveResult(null);
    api('/settings', { method: 'POST', data: settings })
      .then((updated) => {
        setSettings(updated);
        setSaveResult('Salvat.');
        setSaving(false);
      })
      .catch((e) => {
        setSaveResult('Eroare: ' + (e.message || 'request failed'));
        setSaving(false);
      });
  }

  function update(key, value) {
    setSettings((prev) => ({ ...prev, [key]: value }));
  }

  return (
    <div className="pg-page">
      <h2>Program și buget</h2>
      <div className="pg-card">
        <p>Ore program zile lucrătoare: {(s.schedule_weekday_times || []).join(', ')}</p>
        <p>Ore weekend: {(s.schedule_weekend_times || []).join(', ')}</p>
        <p>Posturi pe zi: {s.posts_per_day}</p>
        <p>Model premium: {s.openai_model_premium}</p>
        <p>Model economic: {s.openai_model_economy}</p>
        <p>Buget per post (USD): {s.budget_cap_per_post_usd}</p>
      </div>

      <h3 style={{ marginTop: '1.5rem' }}>Editorial (Facebook-native)</h3>
      <div className="pg-card">
        <CheckboxControl
          label="Strict Facebook mode (structură editorială, TL;DR, max intro, micro-detalii)"
          checked={!!s.strict_facebook_mode}
          onChange={(v) => update('strict_facebook_mode', v)}
        />
        <div style={{ display: 'flex', gap: '1rem', marginTop: '0.5rem', flexWrap: 'wrap' }}>
          <TextControl
            label="Cuvinte min articol"
            type="number"
            value={s.word_range_min != null ? String(s.word_range_min) : '900'}
            onChange={(v) => update('word_range_min', v ? parseInt(v, 10) : 900)}
            style={{ maxWidth: '120px' }}
          />
          <TextControl
            label="Cuvinte max articol"
            type="number"
            value={s.word_range_max != null ? String(s.word_range_max) : '1400'}
            onChange={(v) => update('word_range_max', v ? parseInt(v, 10) : 1400)}
            style={{ maxWidth: '120px' }}
          />
          <TextControl
            label="Max cuvinte intro"
            type="number"
            value={s.max_intro_words != null ? String(s.max_intro_words) : '120'}
            onChange={(v) => update('max_intro_words', v ? parseInt(v, 10) : 120)}
            style={{ maxWidth: '120px' }}
          />
          <TextControl
            label="Min micro-detalii"
            type="number"
            value={s.min_micro_details != null ? String(s.min_micro_details) : '5'}
            onChange={(v) => update('min_micro_details', v ? parseInt(v, 10) : 5)}
            style={{ maxWidth: '120px' }}
          />
        </div>
        <TextareaControl
          label="Fraze interzise (câte una per linie, ex: secretul, garantat)"
          value={s.blacklist_phrases != null ? s.blacklist_phrases : ''}
          onChange={(v) => update('blacklist_phrases', v)}
          rows={4}
          style={{ marginTop: '0.5rem', width: '100%', maxWidth: '600px' }}
        />
        <h3 style={{ marginTop: '1.5rem' }}>Titluri și Facebook</h3>
        <CheckboxControl
          label="Folosește OG Title ca titlu în WordPress (FB-first)"
          checked={!!s.use_og_title_as_wp_title}
          onChange={(v) => update('use_og_title_as_wp_title', v)}
        />
        <CheckboxControl
          label="Rotește automat textele de postare pe Facebook"
          checked={!!s.fb_variant_rotation}
          onChange={(v) => update('fb_variant_rotation', v)}
          style={{ marginTop: '0.5rem' }}
        />
        <h3 style={{ marginTop: '1.5rem' }}>QA și reparare</h3>
        <CheckboxControl
          label="Activează QA cu model (detectare halucinații/risc)"
          checked={s.enable_llm_qa !== false}
          onChange={(v) => update('enable_llm_qa', v)}
        />
        <CheckboxControl
          label="Buclă reparare: la fail QA, încearcă edit_fix (max 2)"
          checked={s.enable_repair_loop !== false}
          onChange={(v) => update('enable_repair_loop', v)}
          style={{ marginTop: '0.5rem' }}
        />

        <h3 style={{ marginTop: '1.5rem' }}>Layout-uri dinamice și design</h3>
        <CheckboxControl
          label="Activează layout-uri dinamice (variază structura articolelor)"
          checked={s.enable_dynamic_layouts !== false}
          onChange={(v) => update('enable_dynamic_layouts', v)}
        />
        <CheckboxControl
          label="Post-procesare DOM (wrapper-e CSS, curățare junk)"
          checked={s.enable_dom_postprocess !== false}
          onChange={(v) => update('enable_dom_postprocess', v)}
          style={{ marginTop: '0.5rem' }}
        />
        <CheckboxControl
          label="FAQ ca accordion (<details>/<summary>)"
          checked={s.enable_faq_accordion !== false}
          onChange={(v) => update('enable_faq_accordion', v)}
          style={{ marginTop: '0.5rem' }}
        />
        <CheckboxControl
          label="Safety rewrite pass (rescrie zone cu risc)"
          checked={s.enable_safety_rewrite !== false}
          onChange={(v) => update('enable_safety_rewrite', v)}
          style={{ marginTop: '0.5rem' }}
        />

        <h4 style={{ marginTop: '1rem' }}>Paletă culori frontend</h4>
        <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
          <label>
            <input
              type="radio"
              name="pg_palette"
              value="light"
              checked={s.pg_palette !== 'dark'}
              onChange={() => update('pg_palette', 'light')}
            />{' '}
            Light
          </label>
          <label>
            <input
              type="radio"
              name="pg_palette"
              value="dark"
              checked={s.pg_palette === 'dark'}
              onChange={() => update('pg_palette', 'dark')}
            />{' '}
            Dark
          </label>
        </div>
        <div style={{ display: 'flex', gap: '1rem', marginTop: '0.75rem', flexWrap: 'wrap' }}>
          <TextControl
            label="Card BG (CSS)"
            value={s.pg_css_card_bg || ''}
            onChange={(v) => update('pg_css_card_bg', v)}
            style={{ maxWidth: '240px' }}
          />
          <TextControl
            label="Card Border (CSS)"
            value={s.pg_css_card_border || ''}
            onChange={(v) => update('pg_css_card_border', v)}
            style={{ maxWidth: '240px' }}
          />
          <TextControl
            label="Warn BG (CSS)"
            value={s.pg_css_warn_bg || ''}
            onChange={(v) => update('pg_css_warn_bg', v)}
            style={{ maxWidth: '240px' }}
          />
          <TextControl
            label="Warn Border (CSS)"
            value={s.pg_css_warn_border || ''}
            onChange={(v) => update('pg_css_warn_border', v)}
            style={{ maxWidth: '240px' }}
          />
        </div>

        <h4 style={{ marginTop: '1rem' }}>Greutăți layout-uri (0 = dezactivat)</h4>
        <p style={{ fontSize: '0.85em', color: '#666' }}>
          Profile disponibile: HOW_TO, LISTICLE, COMPARISON, MYTH_VS_FACT, QUICK_WINS, BUDGET_TIERS, SAFETY_FIRST, TROUBLESHOOTING_HEAVY.
          Valoare implicită: 50. Setează 0 pentru a dezactiva un layout.
        </p>
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
          {['HOW_TO', 'LISTICLE', 'COMPARISON', 'MYTH_VS_FACT', 'QUICK_WINS', 'BUDGET_TIERS', 'SAFETY_FIRST', 'TROUBLESHOOTING_HEAVY'].map((pid) => (
            <TextControl
              key={pid}
              label={pid}
              type="number"
              value={String((s.layout_weights || {})[pid] ?? 50)}
              onChange={(v) => {
                const weights = { ...(s.layout_weights || {}) };
                weights[pid] = v ? parseInt(v, 10) : 0;
                update('layout_weights', weights);
              }}
              style={{ maxWidth: '110px' }}
            />
          ))}
        </div>

        <Button isPrimary onClick={handleSave} disabled={saving} style={{ marginTop: '1rem' }}>
          {saving ? 'Se salvează…' : 'Salvează setări'}
        </Button>
        {saveResult && <p style={{ marginTop: '0.5rem' }}>{saveResult}</p>}
      </div>
    </div>
  );
}
