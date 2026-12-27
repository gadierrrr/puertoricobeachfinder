/* The visitor's own shortlist: device saves and up to three beaches to compare.
   Uses the storage keys the site already shipped with, so existing saves and
   the sign-in sync in components/beach/modals.php keep working.
     bf_anon_favs   ["beach-id", ...]
     beach-compare  [{ id, name, image }, ...]  (max 3)
   Every change fires "bf:shelf" on document. Nothing here is sent anywhere.
   Where the browser blocks storage the lists live in memory for this page. */
(function (host) {
  "use strict";
  var SAVES = "bf_anon_favs", COMPARE = "beach-compare", MAX = 3;

  function create(root) {
    var memory = {};
    function read(key) {
      if (memory[key]) return memory[key].slice();
      try { var v = JSON.parse(root.localStorage.getItem(key) || "[]"); return Array.isArray(v) ? v : []; }
      catch (e) { return []; }
    }
    function write(key, value) {
      try { root.localStorage.setItem(key, JSON.stringify(value)); delete memory[key]; }
      catch (e) { memory[key] = value.slice(); }
      changed(key);
      return true;
    }
    function changed(key) {
      root.document.dispatchEvent(new root.CustomEvent("bf:shelf", { detail: { key: key === SAVES ? "saves" : "compare" } }));
    }
    function entry(beach) {
      return { id: String(beach.id), name: String(beach.name || ""), image: String(beach.image || "") };
    }
    var saves = {
      list: function () { return read(SAVES).map(String); },
      has: function (id) { return saves.list().indexOf(String(id)) > -1; },
      /** Returns true when the beach is saved after the call. */
      toggle: function (id) {
        var a = saves.list(), i = a.indexOf(String(id));
        if (i < 0) a.push(String(id)); else a.splice(i, 1);
        return write(SAVES, a) && i < 0;
      },
      remove: function (id) { write(SAVES, saves.list().filter(function (x) { return x !== String(id); })); }
    };
    var compare = {
      max: MAX,
      list: function () { return read(COMPARE).filter(function (b) { return b && b.id; }); },
      has: function (id) { return compare.list().some(function (b) { return String(b.id) === String(id); }); },
      /** beach: { id, name, image }. Returns "added", "removed" or "full". */
      toggle: function (beach) {
        var a = compare.list();
        if (compare.has(beach.id)) { compare.remove(beach.id); return "removed"; }
        if (a.length >= MAX) return "full";
        a.push(entry(beach));
        write(COMPARE, a);
        return "added";
      },
      /** Replace the whole selection; does nothing when it is already the same. */
      replace: function (beaches) {
        var next = beaches.slice(0, MAX).map(entry);
        var same = JSON.stringify(next.map(function (b) { return b.id; })) ===
          JSON.stringify(compare.list().map(function (b) { return String(b.id); }));
        if (!same) write(COMPARE, next);
      },
      remove: function (id) { write(COMPARE, compare.list().filter(function (b) { return String(b.id) !== String(id); })); },
      clear: function () { write(COMPARE, []); }
    };
    root.addEventListener("storage", function (e) { if (e.key === SAVES || e.key === COMPARE) changed(e.key); });
    return {
      saves: saves, compare: compare,
      on: function (fn) { root.document.addEventListener("bf:shelf", function (e) { fn(e.detail); }); }
    };
  }

  if (typeof module !== "undefined" && module.exports) module.exports = { create: create };
  else host.BFShelf = create(host);
})(typeof window !== "undefined" ? window : this);
