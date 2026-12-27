/* The offline page (public/offline.php): picks the language of the address that
   failed to load and shows the plain copy of the beach-day plan that
   beach-plan.js left on this device. Precached by sw.js; uses no network. */
(function () {
  "use strict";
  var lang = /^\/es(\/|$)/.test(location.pathname) ? "es" : (/^\/offline/.test(location.pathname) ? document.documentElement.lang : "en");
  var page = null;
  document.querySelectorAll("[data-offline-lang]").forEach(function (part) {
    part.hidden = part.getAttribute("data-offline-lang") !== lang;
    if (!part.hidden) page = part;
  });
  document.documentElement.lang = lang;
  document.addEventListener("click", function (e) { if (e.target.closest("[data-offline-retry]")) location.reload(); });
  // A weak signal flickers: reload only if it holds, and never over a link just followed.
  window.addEventListener("online", function () {
    setTimeout(function () { if (navigator.onLine) location.reload(); }, 800);
  });

  var view = null;
  try { view = (JSON.parse(localStorage.getItem("bf_beach_day") || "null") || {}).view; } catch (e) {}
  if (!page || !view || !Array.isArray(view.sections) || !view.sections.length) return;
  var box = page.querySelector("[data-offline-sections]");
  box.lang = view.lang === "es" ? "es" : "en"; // the plan keeps the language it was made in
  view.sections.forEach(function (part) {
    var h = document.createElement("h3"), ul = document.createElement("ul");
    h.textContent = String(part.title || "");
    (Array.isArray(part.lines) ? part.lines : []).forEach(function (line) {
      var li = document.createElement("li");
      li.textContent = String(line);
      ul.append(li);
    });
    box.append(h, ul);
  });
  page.querySelector("[data-offline-plan]").hidden = false;
})();
