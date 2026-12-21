/* Shared, dependency-free validation. No page, storage, or network access here. */
(() => {
  'use strict';

  const SETTINGS_KEY = 'shorturlSettings';
  const DEFAULT_TITLE = 'shortURL — Copy a short link';
  const MENU = Object.freeze({root: 'shorturl', link: 'shorturl-copy-link', page: 'shorturl-copy-page', selection: 'shorturl-copy-selection', options: 'shorturl-options'});

  class UserError extends Error {
    constructor(code, message) { super(message); this.name = 'UserError'; this.code = code; }
  }

  function targetURL(value) {
    if (typeof value !== 'string') throw new UserError('invalid_url', 'Choose an HTTP or HTTPS page or link.');
    const text = value.trim();
    if (!text || text.length > 8192 || /[\x00-\x20\x7f]/.test(text)) {
      throw new UserError('invalid_url', 'Use a complete HTTP or HTTPS URL without spaces, up to 8192 characters.');
    }
    let url;
    try { url = new URL(text); } catch { throw new UserError('invalid_url', 'Enter a complete HTTP or HTTPS URL.'); }
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || !url.hostname) {
      throw new UserError('invalid_url', 'Only HTTP and HTTPS URLs without embedded credentials can be shortened.');
    }
    if (url.href.length > 8192) throw new UserError('invalid_url', 'The encoded URL exceeds the server limit of 8192 characters.');
    return url.href;
  }

  function endpointURL(value) {
    const url = new URL(targetURL(value));
    if (url.protocol !== 'https:' && !['localhost', '127.0.0.1'].includes(url.hostname)) {
      throw new UserError('insecure_server', 'Use HTTPS for your server. HTTP is supported only on localhost or 127.0.0.1 for development.');
    }
    if (url.hostname.includes(':')) throw new UserError('invalid_server', 'Use a server hostname rather than a literal IPv6 address.');
    if (url.hash) throw new UserError('invalid_server', 'Remove the fragment from your server address.');
    url.pathname = url.pathname.replace(/\/+$/, '');
    if (url.pathname.endsWith('/api.php')) {
      if ([...url.searchParams].some(([key, val]) => key !== 'resource' || val !== 'links')) {
        throw new UserError('invalid_server', 'Use api.php?resource=links without keys or other query parameters.');
      }
      url.search = '?resource=links';
    } else if (url.pathname.endsWith('/url.php') || url.pathname.endsWith('/api/v1/links')) {
      if (url.search) throw new UserError('invalid_server', 'Remove query parameters from this API address.');
    } else {
      if (url.search || /\.php$/i.test(url.pathname)) {
        throw new UserError('invalid_server', 'Enter the site address, api.php?resource=links, url.php, or api/v1/links.');
      }
      url.pathname = url.pathname.replace(/\/+$/, '') + '/api.php';
      url.search = '?resource=links';
    }
    return url.href;
  }

  function customShortName(value) {
    if (value === undefined || value === null) return '';
    if (typeof value !== 'string') throw new UserError('invalid_short', 'Enter a custom name using 1–64 letters, numbers, hyphens, or underscores.');
    const short = value.trim();
    if (short !== '' && !/^[A-Za-z0-9_-]{1,64}$/.test(short)) {
      throw new UserError('invalid_short', 'Use 1–64 letters, numbers, hyphens, or underscores for the short name, without a slash or domain.');
    }
    return short;
  }

  function hostPermission(endpoint) {
    const url = new URL(endpoint);
    // Chrome host permissions cover the hostname, including all ports. Actual
    // fetches always use only the saved endpoint, with its specific port/path.
    return `${url.protocol}//${url.hostname}/*`;
  }

  function settingsFromInput(endpoint, apiKey, theme = 'dark') {
    if (typeof apiKey !== 'string' || !/^[\x21-\x7e]{1,512}$/.test(apiKey.trim())) {
      throw new UserError('invalid_key', 'Enter an API key from your shortURL dashboard with links:write permission.');
    }
    return {endpoint: endpointURL(endpoint), apiKey: apiKey.trim(), theme: theme === 'light' ? 'light' : 'dark'};
  }

  function publicError(error) {
    return error instanceof UserError ? {code: error.code, message: error.message} : {code: 'extension_error', message: 'shortURL could not complete this action. Open connection settings and try again.'};
  }

  function apiError(status, payload) {
    const code = payload?.error?.code;
    if (status === 401) return new UserError('authentication_failed', 'Your API key is missing, invalid, or revoked. Update it in connection settings.');
    if (status === 403 && code === 'insufficient_scope') return new UserError('insufficient_scope', 'This API key needs links:write permission. Create or select a key with Manage links enabled.');
    if (status === 403) return new UserError('access_denied', 'The server denied this request. Check your API key and server access rules.');
    if (status === 429) return new UserError('rate_limited', 'The server request limit was reached. Wait a little before trying again.');
    if (status === 503) return new UserError('server_unavailable', 'The server is unavailable or setup is incomplete. Check the shortURL dashboard.');
    if (status === 404 || status === 405) return new UserError('endpoint_not_found', 'The API address did not accept this request. Check the server address in connection settings.');
    if (status === 409 && code === 'short_exists') return new UserError('short_exists', 'That custom short name is already in use. Choose another name.');
    if (status === 422 && code === 'custom_names_disabled') return new UserError('custom_names_disabled', 'Custom names are disabled on your server. Enable Allow custom short names under Settings → URL generation.');
    if (status === 422 && code === 'reserved_short') return new UserError('reserved_short', 'That short name is reserved by the server. Choose another name.');
    if (status === 422 && code === 'invalid_short') return new UserError('invalid_short', 'The server rejected this short name. Use 1–64 letters, numbers, hyphens, or underscores.');
    if (status === 422 || status === 413) return new UserError('url_rejected', 'The server rejected the URL. Check that the destination is supported and within the server limits.');
    if (status === 409) return new UserError('conflict', 'The server could not create a short name. Check its URL-generation settings.');
    return new UserError('server_error', 'The server could not create a short link. Check the shortURL dashboard and try again.');
  }

  function applyTheme(theme) {
    document.documentElement.dataset.theme = theme === 'light' ? 'light' : 'dark';
  }

  globalThis.ShortURL = Object.freeze({SETTINGS_KEY, DEFAULT_TITLE, MENU, UserError, targetURL, endpointURL, customShortName, hostPermission, settingsFromInput, publicError, apiError, applyTheme});
})();
