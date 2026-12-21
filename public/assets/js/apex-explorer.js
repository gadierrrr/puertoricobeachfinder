// Only the small bridge loads with the guide. No WebGL, scene prefetch or
// third-party scripts are necessary to read the page or follow the link.
(() => {
  'use strict';
  const link = document.querySelector('[data-apex-launch]');
  const box = document.getElementById('apex-explorer');
  if (!link || !box || typeof box.showModal !== 'function') return;
  const url = new URL(link.href);
  const original = url.searchParams.get('beach');
  const scenes = new Set(box.dataset.scenes.split(' '));
  if (url.origin !== location.origin || !scenes.has(original)) return;
  const closeButton = box.querySelector('.apex-return');
  const status = box.querySelector('[role=status]');
  const loading = status.textContent;
  const events = new Map([
    ['apex:ready', 'apex_ready'], ['apex:loaded', 'apex_full'],
    ['apex:fallback', 'apex_fallback'], ['apex:change', 'apex_change']
  ]);
  let frame, timeout, active, language, started, openedBy;

  function metric(event, extra = {}) {
    const props = {beach_slug: original, scene_slug: active, language,
      entry: openedBy, elapsed_ms: Math.round(performance.now() - started), ...extra};
    window.dispatchEvent(new CustomEvent('apex:metric', {detail: {event, ...props}}));
    try { window.bfTrack?.(event, props); } catch { /* Analytics must never block navigation. */ }
  }

  function waitForFrame(slug, lang) {
    clearTimeout(timeout);
    active = slug;
    language = lang;
    started = performance.now();
    status.textContent = loading;
    status.hidden = closeButton.hidden = false;
    closeButton.focus({preventScroll: true});
    timeout = setTimeout(() => {
      // Do not leave someone trapped behind a blank 404 or a blocked iframe.
      frame.hidden = true;
      status.textContent = status.dataset.failed;
      metric('apex_timeout');
    }, 20000);
  }

  function show(entry) {
    if (box.open) return;
    openedBy = entry;
    box.hidden = false;
    box.showModal();
    frame = document.createElement('iframe');
    frame.title = box.getAttribute('aria-label');
    frame.src = url.href;
    box.append(frame);
    waitForFrame(original, url.searchParams.get('lang'));
    metric('apex_open');
  }

  function hide() {
    if (!box.open) return;
    clearTimeout(timeout);
    frame.remove();
    frame = null;
    box.close();
    box.hidden = true;
    link.focus({preventScroll: true});
    metric('apex_close');
  }

  function exit() {
    if (!box.open) return;
    if (history.state?.apexGuide === original && location.hash === '#3d') {
      history.back();
    } else {
      // A shared deep link has no guaranteed previous guide history entry.
      if (location.hash === '#3d') history.replaceState(history.state, '', location.pathname + location.search);
      hide();
    }
  }

  function sync() {
    if (location.hash === '#3d') show('hash');
    else hide();
  }

  link.setAttribute('aria-haspopup', 'dialog');
  link.setAttribute('aria-controls', box.id);
  link.addEventListener('click', e => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    e.preventDefault();
    try {
      if (location.hash !== '#3d') history.pushState({...history.state, apexGuide: original}, '', '#3d');
      show('guide');
    } catch { location.assign(url.href); }
  });
  box.addEventListener('cancel', e => { e.preventDefault(); exit(); });
  closeButton.addEventListener('click', exit);
  window.addEventListener('popstate', sync);
  window.addEventListener('hashchange', sync);
  window.addEventListener('message', e => {
    if (!frame || e.origin !== location.origin || e.source !== frame.contentWindow) return;
    const {type, slug, lang} = e.data || {};
    if (!scenes.has(slug)) return;
    if (type === 'apex:close') { exit(); return; }
    // The iframe's own Back button disappears while changing language.
    if (type === 'apex:reload') {
      if (lang !== 'es' && lang !== 'en') return;
      // Own navigation here so the exit is restored before even a fast 404.
      // Rebuild from the trusted launch URL, never follow an arbitrary target.
      const next = new URL(url.href);
      next.searchParams.set('beach', slug);
      next.searchParams.set('lang', lang);
      waitForFrame(slug, lang);
      frame.contentWindow.location.replace(next.href);
      return;
    }
    if (!events.has(type)) return;
    if (type === 'apex:change') {
      if (slug === active) return;
      active = slug;
      started = performance.now();
    } else {
      if (slug !== active) return;
      clearTimeout(timeout);
      frame.hidden = false;
      if (!closeButton.hidden) frame.focus();
      closeButton.hidden = status.hidden = true;
    }
    metric(events.get(type));
  });
  // This deferred script runs before the footer's deferred analytics script.
  // "interactive" still precedes bfTrack, so wait for all deferred scripts.
  if (document.readyState === 'complete') sync();
  else document.addEventListener('DOMContentLoaded', sync, {once:true});
})();
