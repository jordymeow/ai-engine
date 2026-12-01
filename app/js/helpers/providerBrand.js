// Previous: none
// Current: 3.9.8

import { getNekoProviderBrand } from '@neko-ui';

// The monogram and colour of a provider, for the places with no logo file. A provider that
// comes from an add-on (DeepSeek, Sakana AI, Ollama...) is unknown to the shared list, which
// answered with a grey "?": that read as "something is wrong". It now gets the first letter
// of its name, in the colour the add-on gave it (label / color in its mwai_engines entry) or
// one picked from its name, always the same for the same provider.
const PALETTE = [ '#0ea5e9', '#8b5cf6', '#f97316', '#10b981', '#ec4899', '#6366f1', '#14b8a6' ];

export const providerBrand = (type, engine = null, overrides = {}) => {
  const key = (type || '').toLowerCase();
  if (overrides[key]) { return overrides[key]; }
  const known = getNekoProviderBrand(key);
  if (known.label !== '?') { return known; }
  const name = (engine?.name || key).trim();
  let sum = 0;
  for (const char of name) { sum += char.charCodeAt(0); }
  return {
    label: engine?.label || name.charAt(0).toUpperCase() || '•',
    color: engine?.color || PALETTE[sum % PALETTE.length],
  };
};
