/**
 * API helper using wp.apiFetch
 */
const config = window.pgAdmin || {};
const restUrl = config.restUrl || '';

export function api(path, options = {}) {
  options.path = restUrl + path;
  if (options.data != null && (options.method === 'POST' || options.method === 'PUT')) {
    options.body = JSON.stringify(options.data);
  }
  return window.wp.apiFetch(options);
}
