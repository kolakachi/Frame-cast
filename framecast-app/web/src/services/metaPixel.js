// Meta Pixel events (owner, 2026-12-14). The pixel loads from public/meta-pixel.js, which follows the cookie notice;
// until its PIXEL_ID is filled in, window.wyvMeta is missing and nothing is sent.
export function metaEvent(event, { params = {}, email = null } = {}) {
  if (typeof window === 'undefined' || typeof window.wyvMeta !== 'function') return
  window.wyvMeta(event, params, email)
}
