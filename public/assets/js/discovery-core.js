/* Homepage and map discovery rules for the browser: one filter state, one way
   to filter, sort, suggest and draw a beach card. Twin of inc/discovery.php;
   change both together (scripts/test-discovery.php compares their output).
   Pure functions only: no DOM and no network, so node can load it too.
   A visitor's precise location is never part of the state or the URL. */
(function (root) {
  "use strict";
  var travel = root.BFTravel || (typeof require === "function" ? require("./beach-travel.js") : null);

  var FIRST = 9, STEP = 12, NEARBY = 90;
  var REGIONS = ["metro", "north", "west", "south", "east", "cays"];
  var SORTS = ["score", "rating", "calm", "crowd", "closest"];
  var MAX = [30, 60, 90, 120];
  var NEEDS = { restrooms: "r", parking: "p", lifeguard: "l", showers: "s", food: "f", shade: "h" };
  var FACT_ORDER = ["p", "r", "s", "l", "f", "h"];
  var CALM = 0, SNORKEL = 1, QUIET = 2, FAMILY = 3;

  function has(list, v) { return list.indexOf(v) > -1; }
  function copy(st, change) { return Object.assign({}, st, change || {}); }
  function compare(a, b) {
    for (var i = 0; i < a.length; i++) { if (a[i] !== b[i]) return a[i] < b[i] ? -1 : 1; }
    return 0;
  }

  /* -------------------------------------------------------------- state -- */
  function defaults() {
    return { q: "", tags: [], region: "", municipality: "", base: "", max: 0, need: [], sort: "score", n: FIRST, view: "list" };
  }
  function list(params, keys) {
    var out = [];
    keys.forEach(function (key) {
      params.getAll(key).forEach(function (value) {
        value.split(",").forEach(function (part) {
          part = part.trim();
          if (part && !has(out, part)) out.push(part);
        });
      });
    });
    return out;
  }
  /** Read a query string. Links that need a server lookup arrive already resolved in RD_CFG.state. */
  function parse(search, cfg) {
    var p = new URLSearchParams(search || ""), st = defaults();
    var text = function (key) { return (p.get(key) || "").trim(); };
    st.q = text("q").slice(0, 80).trim();
    st.tags = list(p, ["tags", "tags[]", "activity"]).filter(function (t) { return !!cfg.i18n.tag[t]; });
    if (has(REGIONS, text("region"))) st.region = text("region");
    st.municipality = text("municipality");
    if (cfg.travel.bases[text("base")]) st.base = text("base");
    if (st.base && has(MAX, Number(text("max")))) st.max = Number(text("max"));
    var need = list(p, ["need", "need[]", "amenities", "amenities[]"]).map(function (n) {
      return { lifeguards: "lifeguard", "shade-structures": "shade" }[n] || n;
    });
    if (has(["1", "true"], text("has_lifeguard"))) need.push("lifeguard");
    st.need = Object.keys(NEEDS).filter(function (n) { return has(need, n); });
    if (has(SORTS, text("sort"))) st.sort = text("sort");
    if (st.sort === "closest" && !st.base) st.sort = "score";
    st.n = Math.max(FIRST, Math.min(999, parseInt(text("n"), 10) || 0));
    if (text("view") === "map") st.view = "map";
    return st;
  }
  function encode(value) {
    return encodeURIComponent(value).replace(/[!'()*]/g, function (c) { return "%" + c.charCodeAt(0).toString(16).toUpperCase(); });
  }
  /** The canonical query string for a state, without "?". Empty for the plain page. */
  function query(st) {
    return [
      ["q", encode(st.q)],
      ["tags", st.tags.map(encode).join(",")],
      ["region", st.region],
      ["municipality", encode(st.municipality)],
      ["base", st.base],
      ["max", st.base && st.max ? String(st.max) : ""],
      ["need", st.need.map(encode).join(",")],
      ["sort", st.sort === "score" ? "" : st.sort],
      ["n", st.n > FIRST ? String(st.n) : ""],
      ["view", st.view === "map" ? "map" : ""]
    ].filter(function (pair) { return pair[1] !== ""; }).map(function (pair) { return pair.join("="); }).join("&");
  }
  /** The state's query string plus any parameters in `search` that are not ours. */
  function search(st, current) {
    var other = [];
    new URLSearchParams(current || "").forEach(function (value, key) {
      if (!/^(q|region|municipality|base|max|sort|n|view|near|collection|activity|has_lifeguard|(tags|need|amenities)(\[.*\])?)$/.test(key)) {
        other.push(encode(key) + "=" + encode(value));
      }
    });
    var all = [query(st)].concat(other).filter(Boolean).join("&");
    return all ? "?" + all : "";
  }
  function active(st) {
    var out = [];
    ["region", "municipality", "base", "max"].forEach(function (key) { if (st[key]) out.push([key, st[key]]); });
    ["tags", "need"].forEach(function (key) { st[key].forEach(function (value) { out.push([key, value]); }); });
    if (st.q) out.push(["q", st.q]);
    return out;
  }
  function without(st, key, value) {
    var change = { n: FIRST };
    change[key] = key === "tags" || key === "need"
      ? st[key].filter(function (x) { return x !== value; })
      : defaults()[key];
    var next = copy(st, change);
    if (!next.base) {
      next.max = 0;
      if (next.sort === "closest") next.sort = "score";
    }
    return next;
  }
  function cleared(st) {
    return copy(defaults(), { sort: st.sort === "closest" ? "score" : st.sort, view: st.view });
  }

  /* ------------------------------------------------- filter, sort, picks -- */
  function fold(text) { return String(text == null ? "" : text).normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase(); }

  function estimate(b, base, cfg) {
    var memo = b._t || (b._t = {});
    return memo[base] || (memo[base] = travel.estimate(cfg.travel, base, {
      lat: b.lat, lng: b.lng, island: b.is || null, boatOnly: b.ac === "boat"
    }));
  }
  function matches(b, st, cfg) {
    if (st.region && b.rg !== st.region) return false;
    if (st.municipality && fold(b.m) !== fold(st.municipality)) return false;
    if (st.tags.some(function (t) { return !has(b.t, t); })) return false;
    if (st.need.some(function (n) { return b.f.indexOf(NEEDS[n]) < 0; })) return false;
    if (st.q) {
      var hay = b._h || (b._h = fold(b.n + " " + b.m) + " " + (b.al || ""));
      if (fold(st.q).split(/\s+/).some(function (word) { return word && hay.indexOf(word) < 0; })) return false;
    }
    if (st.base && st.max) {
      var t = estimate(b, st.base, cfg);
      return t.kind === "drive" && t.max <= st.max;
    }
    return true;
  }
  function nearness(b, base, cfg) {
    var t = estimate(b, base, cfg);
    return [{ drive: 0, crossing: 1, unknown: 2 }[t.kind], t.max || 0, t.miles || 0];
  }
  function results(rows, st, cfg) {
    return rows.filter(function (b) { return matches(b, st, cfg); }).sort(function (a, b) {
      if (st.sort === "rating") return compare([b.rt, b.rc], [a.rt, a.rc]);
      if (st.sort === "calm") return b.s[CALM] - a.s[CALM];
      if (st.sort === "crowd") return b.s[QUIET] - a.s[QUIET];
      if (st.sort === "closest") return compare(nearness(a, st.base, cfg), nearness(b, st.base, cfg));
      return b.sc - a.sc;
    });
  }
  function drop(rows, st, cfg) {
    var best = null;
    active(st).forEach(function (f) {
      var next = without(st, f[0], f[1]);
      var count = rows.filter(function (b) { return matches(b, next, cfg); }).length;
      if (count > (best ? best.count : 0)) best = { key: f[0], value: f[1], count: count };
    });
    return best;
  }
  function reachable(rows, st, cfg) {
    if (!st.base) return rows;
    var drives = rows.filter(function (b) { return estimate(b, st.base, cfg).kind === "drive"; });
    var near = drives.filter(function (b) { return estimate(b, st.base, cfg).max <= (st.max || NEARBY); });
    return near.length ? near : drives.length ? drives : rows;
  }
  function today(rows, st, cfg) {
    var pool = reachable(rows, st, cfg), picks = [], used = [];
    [CALM, FAMILY, SNORKEL].forEach(function (metric) {
      var top = null;
      pool.forEach(function (b) {
        if (!has(used, b.id) && b.s[metric] >= 60 && (!top || compare([b.s[metric], b.sc], [top.s[metric], top.sc]) > 0)) top = b;
      });
      if (top) { picks.push([metric, top]); used.push(top.id); }
    });
    return picks;
  }
  function picks(rows, st, cfg) {
    if (!rows.length || (!st.base && !st.need.length)) return [];
    var pool = reachable(rows, st, cfg).slice().sort(function (a, b) { return b.sc - a.sc; });
    var best = pool[0], within = 0, closest = null;
    if (st.base) {
      var t = estimate(best, st.base, cfg), limit = st.max || NEARBY;
      within = t.kind === "drive" && t.max <= limit ? limit : 0;
      var nearest = pool.slice().sort(function (a, b) { return compare(nearness(a, st.base, cfg), nearness(b, st.base, cfg)); })[0];
      if (estimate(nearest, st.base, cfg).kind === "drive") closest = nearest;
    }
    var why = pool.length === 1
      ? (rows.length === 1 ? ["only"] : within ? ["onlywithin", within] : ["onlydrive"])
      : (within ? ["within", pool.length, within] : ["rank", pool.length]);
    var slots = [[closest && closest.id === best.id ? "both" : "best", best, [why]]];
    if (closest && closest.id !== best.id) slots.push(["closest", closest, [["nearest", st.base]]]);
    var towns = slots.map(function (s) { return s[1].m; });
    var backup = pool.filter(function (b) { return !has(towns, b.m); })[0];
    if (backup) slots.push(["backup", backup, [["elsewhere", backup.m, best.m]]]);
    return slots.map(function (s) {
      return { slot: s[0], id: s[1].id, why: s[2], but: tradeoffs(s[1], best, closest, st, cfg) };
    });
  }
  function tradeoffs(b, best, closest, st, cfg) {
    var out = [];
    if (st.base) {
      var t = estimate(b, st.base, cfg);
      if (t.kind === "crossing") out.push(["crossing"]);
      else if (closest && t.kind === "drive" && t.max - estimate(closest, st.base, cfg).max >= 15) out.push(["farther", closest.n]);
    }
    if (best.sc - b.sc >= 5) out.push(["lower", best.n]);
    if (!b.rt) out.push(["norating"]);
    else if (b.rc > 0 && b.rc < 25) out.push(["fewreviews", b.rc]);
    var gaps = ["p", "r", "l"].filter(function (code) { return b.f.indexOf(code) < 0; }).join("");
    if (gaps) out.push(["gaps", gaps]);
    return out.slice(0, 2);
  }

  /* --------------------------------------------------------------- map -- */
  /** Group points closer than `size` px. points: [{id, x, y}] in px; returns [{x, y, ids}]. */
  function cluster(points, size) {
    var groups = points.map(function (p) { return { x: p.x, y: p.y, ids: [p.id] }; });
    for (var merged = true; merged;) {
      merged = false;
      for (var i = 0; i < groups.length && !merged; i++) {
        for (var j = i + 1; j < groups.length; j++) {
          var a = groups[i], b = groups[j];
          // Buttons are square, so compare each axis rather than the distance.
          if (Math.abs(a.x - b.x) < size && Math.abs(a.y - b.y) < size) {
            var n = a.ids.length, m = b.ids.length;
            groups[i] = { x: (a.x * n + b.x * m) / (n + m), y: (a.y * n + b.y * m) / (n + m), ids: a.ids.concat(b.ids) };
            groups.splice(j, 1);
            merged = true;
            break;
          }
        }
      }
    }
    return groups;
  }
  /** Smallest box of the given width/height ratio around chart points, with room for the pins. */
  function fit(points, ratio, minWidth) {
    var xs = points.map(function (p) { return p.x; }), ys = points.map(function (p) { return p.y; });
    var x0 = Math.min.apply(null, xs), x1 = Math.max.apply(null, xs), y0 = Math.min.apply(null, ys), y1 = Math.max.apply(null, ys);
    var w = Math.max((x1 - x0) * 1.3, minWidth), h = Math.max((y1 - y0) * 1.3, minWidth / ratio);
    if (w / h < ratio) w = h * ratio; else h = w / ratio;
    return { x: (x0 + x1 - w) / 2, y: (y0 + y1 - h) / 2, w: w, h: h };
  }

  /* ------------------------------------------------------------- words -- */
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c];
    });
  }
  function number(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }
  function say(template, values) {
    return template.replace(/:([a-z]+)/g, function (m, key) { return values && key in values ? values[key] : m; });
  }
  function chipLabel(key, value, cfg) {
    var t = cfg.i18n;
    if (key === "region") return t.region[value];
    if (key === "base") return say(t.chip_base, { base: cfg.travel.bases[value].name });
    if (key === "max") return say(t.chip_max, { min: value });
    if (key === "tags") return t.tag[value] || value;
    if (key === "need") return t.need[value];
    if (key === "q") return "“" + value + "”";
    return String(value);
  }
  function accessText(b, st, cfg) {
    var t = cfg.i18n, bases = cfg.travel.bases;
    if (b.ac === "boat") return t.boat_only;
    var parts = [], e = st.base ? estimate(b, st.base, cfg) : { kind: "none" };
    if (e.kind === "drive") parts.push(say(t.drive_from, { min: e.min, max: e.max, base: bases[st.base].name }));
    else if (b.is && b.is !== st.base) parts.push(say(t.crossing_to, { place: bases[b.is].name }));
    else if (e.kind === "crossing") parts.push(say(t.crossing_from, { place: bases[st.base].name }));
    if (b.ac === "walk") parts.push(t.walk_in);
    else if (b.ac === "road" && !parts.length) parts.push(t.by_road);
    return parts.join(" · ");
  }
  function items(codes, cfg) {
    return FACT_ORDER.filter(function (c) { return codes.indexOf(c) > -1; }).map(function (c) { return cfg.i18n.fact[c]; }).join(", ");
  }
  function facilitiesText(b, cfg) {
    return b.f ? say(cfg.i18n.listed, { items: items(b.f, cfg) }) : cfg.i18n.not_listed;
  }
  function reason(r, cfg) {
    var t = cfg.i18n;
    switch (r[0]) {
      case "only": return t.why_only;
      case "onlywithin": return say(t.why_only_within, { min: r[1] });
      case "onlydrive": return t.why_only_drive;
      case "rank": return say(t.why_rank, { count: r[1] });
      case "within": return say(t.why_rank_within, { count: r[1], min: r[2] });
      case "nearest": return say(t.why_nearest, { base: cfg.travel.bases[r[1]].name });
      case "elsewhere": return say(t.why_elsewhere, { place: r[1], other: r[2] });
      case "farther": return say(t.but_farther, { name: r[1] });
      case "lower": return say(t.but_lower, { name: r[1] });
      case "crossing": return t.but_crossing;
      case "norating": return t.but_norating;
      case "fewreviews": return say(t.but_fewreviews, { count: r[1] });
      default: return say(t.but_gaps, { items: items(r[1], cfg) });
    }
  }

  /* ------------------------------------------------------------ markup -- */
  /* cfg: i18n, travel, prefix, planner, favs, url(state). Same HTML as PHP. */
  function rated(b, star) {
    return b.rt ? " · " + star + " " + b.rt.toFixed(1) + (b.rc ? " (" + number(b.rc) + ")" : "") : "";
  }
  function tile(b, rank, st, cfg) {
    var t = cfg.i18n, saved = has(cfg.favs, String(b.id)), access = accessText(b, st, cfg);
    var rating = b.rt
      ? '<span class="bt-score-mini">⭐ ' + b.rt.toFixed(1) +
        (b.rc ? " <small>(" + number(b.rc) + '<span class="sr-only"> ' + esc(t.reviews) + "</span>)</small>" : "") + "</span>"
      : "";
    return '<div class="btile">' +
      '<a class="btile-link" href="' + esc(cfg.prefix + b.slug) + '">' +
      '<div class="btile-shot"><div class="btile-photo" style="background-image:url(\'' + esc(b.img) + '\')"></div><div class="btile-grad"></div>' +
      '<div class="btile-rest"><div class="bt-top"><span class="bt-rank">' + rank + "</span>" + rating + "</div>" +
      '<div class="bt-name">' + esc(b.n) + '</div><div class="bt-muni">' + esc(b.m) + "</div>" +
      '<div class="bt-rest-stats">' + (b.water ? "<span>🌊 " + esc(t.water[b.water] || b.water) + "</span>" : "") + "<span>👥 " + esc(t.crowd[b.crowd] || b.crowd) + "</span></div></div></div>" +
      '<div class="bt-facts">' + (access ? "<b>" + esc(access) + "</b>" : "") + "<span>" + esc(facilitiesText(b, cfg)) + "</span></div></a>" +
      '<button class="bt-fav' + (saved ? " on" : "") + '" type="button" data-id="' + esc(b.id) + '" aria-pressed="' + (saved ? "true" : "false") +
      '" aria-label="' + esc(say(saved ? t.saved : t.save, { name: b.n })) + '">' + (saved ? "♥" : "♡") + "</button>" +
      '<button class="bt-cmp" type="button" data-id="' + esc(b.id) + '" aria-pressed="false" aria-label="' + esc(say(t.compare_add, { name: b.n })) + '">' + esc(t.compare) + "</button></div>";
  }
  function chips(st, cfg) {
    var out = active(st).map(function (f) {
      var label = chipLabel(f[0], f[1], cfg);
      return '<a class="rd-x" href="' + esc(cfg.url(without(st, f[0], f[1]))) + '" data-key="' + esc(f[0]) + '" data-value="' + esc(f[1]) +
        '" aria-label="' + esc(say(cfg.i18n.remove, { label: label })) + '">' + esc(label) + "</a>";
    }).join("");
    return out && out + '<a class="rd-x-all" href="' + esc(cfg.url(cleared(st))) + '" data-key="all">' + esc(cfg.i18n.clear_all) + "</a>";
  }
  function empty(rows, st, cfg) {
    var t = cfg.i18n, d = drop(rows, st, cfg), out = '<div class="rd-none"><p>' + esc(t.none) + "</p>";
    if (d) {
      out += '<a class="rd-x" href="' + esc(cfg.url(without(st, d.key, d.value))) + '" data-key="' + esc(d.key) + '" data-value="' + esc(d.value) + '">' +
        esc(say(t.drop, { label: chipLabel(d.key, d.value, cfg), count: number(d.count) })) + "</a>";
    }
    return out + '<a class="rd-x-all" href="' + esc(cfg.url(cleared(st))) + '" data-key="all">' + esc(t.none_reset) + "</a></div>";
  }
  function picksHtml(rows, st, cfg) {
    var t = cfg.i18n, byId = {};
    rows.forEach(function (b) { byId[b.id] = b; });
    var cards = picks(rows, st, cfg).map(function (p) {
      var b = byId[p.id], word = function (r) { return reason(r, cfg); };
      return '<li class="rd-pick"><div class="ph" style="background-image:url(\'' + esc(b.img) + '\')"></div><div class="rd-pick-copy">' +
        "<b>" + esc(t["pick_" + p.slot]) + "</b>" +
        '<a class="rd-pick-name" href="' + esc(cfg.prefix + b.slug) + '">' + esc(b.n) + "</a>" +
        "<small>" + esc(b.m) + rated(b, "⭐") + "</small>" +
        '<p class="why">' + esc(p.why.map(word).concat(accessText(b, st, cfg)).filter(Boolean).join(" · ")) + "</p>" +
        (p.but.length ? '<p class="but">' + esc(p.but.map(word).join(" · ")) + "</p>" : "") +
        '<a class="rd-pick-plan" href="' + esc(cfg.planner + "?beach=" + encode(b.slug) + (st.base ? "&from=" + st.base : "")) + '" aria-label="' + esc(t.plan_here + ": " + b.n) + '">' + esc(t.plan_here) + "</a></div></li>";
    }).join("");
    return cards && "<h3>" + esc(t.picks) + "</h3><ul>" + cards + "</ul>";
  }
  function todayHtml(rows, st, cfg) {
    var t = cfg.i18n;
    return today(rows, st, cfg).map(function (p) {
      var b = p[1], words = t.today[p[0]];
      return '<a class="today-pick" href="' + esc(cfg.prefix + b.slug) + '"><span class="pick-score">' + b.s[p[0]] + "</span>" +
        '<span class="pick-copy"><b>' + esc(words[0]) + "</b><strong>" + esc(b.n) + "</strong><small>" + esc(b.m + " · " + words[1]) + "</small></span></a>";
    }).join("") || '<p class="today-read">' + esc(t.today_none) + "</p>";
  }
  function mapRow(b, rank, st, cfg) {
    var access = accessText(b, st, cfg);
    return '<a class="map-result" href="' + esc(cfg.prefix + b.slug) + '" data-id="' + esc(b.id) + '"><span class="map-result-rank">' + rank + "</span>" +
      '<span class="map-result-copy"><b>' + esc(b.n) + "</b><small>" + esc(b.m) + rated(b, "★") + "</small>" +
      (access ? '<small class="how">' + esc(access) + "</small>" : "") + "</span></a>";
  }

  var api = {
    FIRST: FIRST, STEP: STEP, needs: Object.keys(NEEDS),
    defaults: defaults, parse: parse, query: query, search: search, active: active, without: without, cleared: cleared, copy: copy,
    fold: fold, matches: matches, results: results, drop: drop, today: today, picks: picks,
    cluster: cluster, fit: fit,
    esc: esc, number: number, say: say, accessText: accessText, facilitiesText: facilitiesText,
    tile: tile, chips: chips, empty: empty, picksHtml: picksHtml, todayHtml: todayHtml, mapRow: mapRow
  };
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  else root.BFDiscovery = api;
})(typeof window !== "undefined" ? window : this);
