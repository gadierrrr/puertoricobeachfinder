/* Redesign v2 homepage and map view: controls, URL, history and the map.
   Data: window.RD_BEACHES; state and strings: window.RD_CFG (set by the
   template). Filtering, sorting and card markup live in discovery-core.js,
   which mirrors inc/discovery.php; the first page is already drawn by PHP. */
(function () {
  "use strict";
  var D = window.BFDiscovery, B = window.RD_BEACHES || [], CFG = window.RD_CFG;
  var grid = document.getElementById("rdGrid");
  if (!grid || !D || !CFG) return;
  var T = CFG.i18n, shelf = window.BFShelf || null;
  var esc = D.esc, say = D.say;
  var el = function (id) { return document.getElementById(id); };
  var all = function (selector, fn) { document.querySelectorAll(selector).forEach(fn); };
  var byId = {};
  B.forEach(function (b) { byId[b.id] = b; });

  var st = CFG.state;
  // Kept in memory only: never in the URL, storage or analytics.
  var near = null;
  // How the chart is being looked at. box null = follow the filters.
  var map = { box: null, group: null, active: null };

  CFG.url = function (state) { return window.location.pathname + D.search(state, window.location.search); };
  if (!CFG.authed && shelf) CFG.favs = shelf.saves.list();

  /* ---------------------------------------------------------- history -- */
  function commit(how) {
    var url = CFG.url(st);
    var note = { rd: { box: map.box, group: map.group, active: map.active, top: el("rdMapList") ? el("rdMapList").scrollTop : 0 } };
    if (url === window.location.pathname + window.location.search) window.history.replaceState(note, "");
    else window.history[how === "push" ? "pushState" : "replaceState"](note, "", url);
    syncLinks();
  }
  function restoreMap(note) {
    var m = (note && note.rd) || {};
    map = { box: m.box && m.box.w >= FULL.w ? FULL : m.box || null, group: m.group || null, active: byId[m.active] ? m.active : null };
    return m.top || 0;
  }
  function syncLinks() {
    var mapUrl = CFG.url(D.copy(st, { view: "map" })), listUrl = CFG.url(D.copy(st, { view: "list" }));
    all('[data-context-map-link],[data-rd-link="map"]', function (a) { a.setAttribute("href", mapUrl); });
    all('[data-rd-link="list"]', function (a) { a.setAttribute("href", listUrl + "#beaches"); });
    all('[data-action="setLanguage"][data-target-url]', function (b) {
      var lang = /"es"/.test(b.getAttribute("data-action-args") || "") ? "es" : "en";
      b.setAttribute("data-target-url", CFG.home[lang] + D.search(st, window.location.search));
    });
  }

  /** Change filters. Everything but typing and "show more" is one Back step. */
  function change(values, how) {
    st = D.copy(st, Object.assign({ n: D.FIRST }, values));
    if (!st.base) { st.max = 0; if (st.sort === "closest") st.sort = "score"; }
    map = { box: null, group: null, active: null };
    draw();
    commit(how || "push");
  }

  /* ------------------------------------------------------------- draw -- */
  function current() {
    var a = D.results(B, st, CFG);
    if (near) {
      a.forEach(function (b) { b._d = b.lat && b.lng ? window.BFTravel.miles(near.lat, near.lng, b.lat, b.lng) : 9999; });
      a.sort(function (x, y) { return x._d - y._d; });
    }
    return a;
  }
  function set(id, v) { var n = el(id); if (n && n.textContent !== v) n.textContent = v; }
  function count(n) { return D.number(n) + " " + T[n === 1 ? "beach" : "beaches"]; }

  function draw() {
    var a = current(), filtered = D.active(st).length > 0;
    grid.innerHTML = a.slice(0, st.n).map(function (b, i) { return D.tile(b, i + 1, st, CFG); }).join("") || D.empty(B, st, CFG);
    var left = Math.max(0, a.length - st.n);
    el("rdMore").parentElement.hidden = !left;
    set("rdMoreNote", T.showRemaining.replace("%s", D.number(left)).replace("%s", D.number(a.length)));
    set("rdDirCount", count(a.length));
    set("rdDirTitle", near ? T.closestBeaches : st.region ? T.region[st.region] : T.findYourBeach);
    set("rdDirSub", near ? T.sortedByLocation : st.region ? T.byCoast : T.wholeIsland);

    var picks = el("rdPicks");
    picks.innerHTML = D.picksHtml(a, st, CFG);
    picks.hidden = !picks.innerHTML;
    var today = el("rdToday");
    if (today) today.innerHTML = D.todayHtml(a, st, CFG);
    set("rdTodayScope", filtered ? T.today_scope : T.today_all);

    var chips = el("rdChips"), html = D.chips(st, CFG);
    if (near) {
      html = '<a class="rd-x" href="' + esc(CFG.url(st)) + '" data-key="near" aria-label="' + esc(say(T.remove, { label: T.chip_near })) + '">' + esc(T.chip_near) + "</a>" + html;
    }
    chips.innerHTML = html;
    chips.hidden = !html;

    syncControls();
    syncCards();
    drawMap(a);
  }

  function syncControls() {
    ["heroSearch", "rdSearch", "rdMapSearch"].forEach(function (id) {
      var n = el(id);
      // Leave the box being typed in alone, so a trailing space survives.
      if (n && document.activeElement !== n && n.value !== st.q) n.value = st.q;
    });
    ["rdSort", "rdMapSort"].forEach(function (id) {
      var n = el(id);
      if (!n) return;
      var closest = n.querySelector('option[value="closest"]');
      closest.hidden = closest.disabled = !st.base;
      n.value = st.sort;
    });
    el("rdBase").value = st.base;
    el("rdMax").value = st.max || "";
    el("rdMax").disabled = !st.base;
    el("rdMaxHint").hidden = !!st.base;
    var form = el("rdFilterForm"), on = (st.base ? 1 : 0) + (st.max ? 1 : 0) + st.need.length;
    form.querySelectorAll('input[type="checkbox"]').forEach(function (box) {
      box.checked = st[box.name === "need[]" ? "need" : "tags"].indexOf(box.value) > -1;
      if (box.checked && box.name === "tags[]") on++;
    });
    el("rdFiltersOn").hidden = !on;
    set("rdFiltersOn", say(T.filters_on, { count: on }));
    all(".rd-home .chip[data-tag]", function (c) { c.setAttribute("aria-pressed", String(st.tags.indexOf(c.dataset.tag) > -1)); });

    var marker = el("rdMarker");
    if (marker) marker.classList.toggle("on", !!st.region);
    all(".region", function (b) {
      var on = b.dataset.region === st.region;
      b.setAttribute("aria-pressed", String(on));
      if (on && marker) {
        var pt = b.dataset.pt.split(",");
        [el("rdRing"), el("rdPin")].forEach(function (c) { c.setAttribute("cx", pt[0]); c.setAttribute("cy", pt[1]); });
      }
    });
    all(".map-region", function (b) {
      var on = b.dataset.mapRegion === st.region;
      b.classList.toggle("is-on", on);
      b.setAttribute("aria-pressed", String(on));
    });
  }

  /* --------------------------------------------------- save and compare -- */
  function syncCards() {
    if (!CFG.authed && shelf) CFG.favs = shelf.saves.list();
    all(".rd-home .bt-fav", function (f) {
      var id = f.dataset.id, on = CFG.favs.indexOf(id) > -1;
      f.classList.toggle("on", on);
      f.textContent = on ? "♥" : "♡";
      f.setAttribute("aria-pressed", String(on));
      f.setAttribute("aria-label", say(on ? T.saved : T.save, { name: byId[id].n }));
    });
    all(".rd-home .bt-cmp", function (c) {
      var id = c.dataset.id, on = !!shelf && shelf.compare.has(id);
      c.setAttribute("aria-pressed", String(on));
      c.setAttribute("aria-label", say(on ? T.compare_remove : T.compare_add, { name: byId[id].n }));
      c.textContent = on ? T.comparing : T.compare;
    });
  }
  function toast(message, type) {
    if (typeof window.showToast === "function") window.showToast(message, type, 2200);
  }
  function toggleSave(id) {
    if (!CFG.authed) {
      if (!shelf) { window.location.assign("/login"); return; }
      toast(shelf.saves.toggle(id) ? T.saved_toast : T.unsaved_toast, "success");
      return;
    }
    fetch("/api/toggle-favorite.php?format=json", {
      method: "POST",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      credentials: "same-origin",
      body: new URLSearchParams({ beach_id: id, csrf_token: CFG.csrf || "" }).toString()
    }).then(function (r) { return r.ok ? r.json() : null; }).then(function (data) {
      if (!data || data.success === false) return;
      var at = CFG.favs.indexOf(id), on = at < 0;
      if (on) CFG.favs.push(id); else CFG.favs.splice(at, 1);
      syncCards();
      if (on && typeof window.bfCelebrateBadges === "function") window.bfCelebrateBadges(data.newly_earned_badges);
      var words = window.BF_STRINGS || {};
      toast(on ? words.added_favorite : words.removed_favorite, on ? "success" : "info");
    }).catch(function () {});
  }
  document.querySelector(".rd-home").addEventListener("click", function (e) {
    var save = e.target.closest(".bt-fav"), compare = e.target.closest(".bt-cmp");
    if (save) toggleSave(save.dataset.id);
    if (compare && shelf) {
      var b = byId[compare.dataset.id];
      if (shelf.compare.toggle({ id: b.id, name: b.n, image: b.img }) === "full") toast(T.compare_full, "warning");
    }
  });
  if (shelf) shelf.on(syncCards);

  /* ---------------------------------------------------------- filters -- */
  document.addEventListener("click", function (e) {
    var chip = e.target.closest(".rd-x,.rd-x-all");
    if (!chip || e.metaKey || e.ctrlKey || e.shiftKey) return;
    e.preventDefault();
    var key = chip.dataset.key, value = chip.dataset.value, inChips = !!chip.closest("#rdChips");
    if (key === "near") { near = null; draw(); }
    else if (key === "all") { near = null; change(D.cleared(st)); }
    else change(D.without(st, key, value));
    // The control just used is gone; put the keyboard somewhere sensible.
    var next = inChips ? el("rdChips").querySelector("a") || el("rdFilters").querySelector("summary") : document.querySelector("#rdGrid a, #rdMapList a");
    if (next) next.focus({ preventScroll: true });
  });

  function jumpToDirectory() {
    var target = el("beaches");
    if (target) target.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  // Typing is one Back step however many letters it takes, and the URL is
  // written after a pause: browsers limit how often it may change.
  var typing = false, typingTimer = null;
  function saveTyping() {
    if (!typingTimer) return;
    clearTimeout(typingTimer);
    typingTimer = null;
    commit(typing ? "replace" : "push");
    typing = true;
  }
  function onSearch(value) {
    var q = value.trim().slice(0, 80);
    if (q === st.q) return;
    near = null;
    st = D.copy(st, { q: q, n: D.FIRST });
    map = { box: null, group: null, active: null };
    draw();
    clearTimeout(typingTimer);
    typingTimer = setTimeout(saveTyping, 350);
  }
  var hero = el("heroSearch"), jumped = false;
  ["heroSearch", "rdSearch", "rdMapSearch"].forEach(function (id) {
    var input = el(id);
    if (!input) return;
    input.addEventListener("input", function () {
      onSearch(input.value);
      if (input === hero && !jumped && input.value.trim().length >= 2) { jumped = true; jumpToDirectory(); }
    });
    input.addEventListener("blur", function () { saveTyping(); typing = false; });
  });
  var heroForm = document.querySelector(".rd-home .hero-search");
  if (heroForm) heroForm.addEventListener("submit", function (e) {
    e.preventDefault();
    onSearch(hero.value);
    jumpToDirectory();
    setTimeout(function () { el("rdSearch").focus({ preventScroll: true }); }, 350);
  });

  all(".rd-home .suggestions button", function (btn) {
    btn.addEventListener("click", function () {
      var tag = btn.dataset.tag;
      near = null;
      change({
        q: btn.dataset.query || "",
        tags: tag && st.tags.indexOf(tag) < 0 ? st.tags.concat(tag) : st.tags,
        sort: btn.dataset.sort || st.sort
      });
      jumpToDirectory();
    });
  });
  function toggled(list, value) { return list.indexOf(value) < 0 ? list.concat(value) : list.filter(function (x) { return x !== value; }); }
  all(".rd-home .chip[data-tag]", function (c) {
    c.addEventListener("click", function () {
      var adding = st.tags.indexOf(c.dataset.tag) < 0;
      near = null;
      change({ tags: toggled(st.tags, c.dataset.tag) });
      if (adding) jumpToDirectory();
    });
  });
  function setRegion(region) {
    near = null;
    // A town outside the new coast would only empty the list.
    var keepTown = !region || B.some(function (b) { return b.rg === region && D.fold(b.m) === D.fold(st.municipality); });
    change({ region: region, municipality: keepTown ? st.municipality : "" });
  }
  all(".region", function (b) {
    b.addEventListener("click", function () {
      setRegion(st.region === b.dataset.region ? "" : b.dataset.region);
      if (st.region) jumpToDirectory();
    });
  });
  all(".map-region", function (b) {
    b.addEventListener("click", function () { setRegion(b.dataset.mapRegion === st.region ? "" : b.dataset.mapRegion); });
  });
  ["rdSort", "rdMapSort"].forEach(function (id) {
    if (el(id)) el(id).addEventListener("change", function (e) { near = null; change({ sort: e.target.value }); });
  });
  el("rdFilterForm").addEventListener("change", function (e) {
    var f = e.target;
    if (f.name === "base") change({ base: f.value });
    else if (f.name === "max") change({ max: Number(f.value) || 0 });
    else if (f.name === "need[]") change({ need: D.needs.filter(function (n) { return n === f.value ? f.checked : st.need.indexOf(n) > -1; }) });
    else if (f.name === "tags[]") change({ tags: toggled(st.tags, f.value) });
  });
  el("rdFilterForm").addEventListener("submit", function (e) {
    e.preventDefault();
    el("rdFilters").open = false;
    if (!el("rdMapView")) jumpToDirectory();
    el("rdFilters").querySelector("summary").focus({ preventScroll: true });
  });

  function showMore() {
    var from = st.n;
    st = D.copy(st, { n: st.n + D.STEP });
    draw();
    commit("replace");
    return from;
  }
  el("rdMore").addEventListener("click", function () {
    var from = showMore(), next = grid.querySelectorAll(".btile-link")[from];
    if (next) next.focus({ preventScroll: true });
  });

  var nearMe = el("heroNearMe");
  function setNearMeLabel(label) {
    var clean = label.replace(/^⌖\s*/, "");
    nearMe.querySelector(".near-text").textContent = clean;
    nearMe.setAttribute("aria-label", clean);
    nearMe.setAttribute("title", clean);
  }
  if (nearMe) nearMe.addEventListener("click", function () {
    if (!navigator.geolocation) return;
    nearMe.disabled = true;
    setNearMeLabel(T.locating);
    navigator.geolocation.getCurrentPosition(function (pos) {
      near = { lat: pos.coords.latitude, lng: pos.coords.longitude };
      nearMe.disabled = false;
      setNearMeLabel(T.nearMe);
      // Other places would contradict "near me"; activities and must-haves stay.
      change({ region: "", municipality: "", q: "" });
      jumpToDirectory();
    }, function () {
      nearMe.disabled = false;
      setNearMeLabel(T.useMyLocation);
    }, { enableHighAccuracy: false, timeout: 8000, maximumAge: 300000 });
  });
  var jump = document.querySelector(".rd-home .hero-jump");
  if (jump) jump.addEventListener("click", function () {
    setTimeout(function () { el("rdSearch").focus({ preventScroll: true }); }, 350);
  });

  /* ------------------------------------------------------------- map -- */
  // Same transform as the island drawing (inc/island_chart.php, viewBox 560x360).
  var CHART = { lonMin: -67.271350, latMax: 18.515757, kx: 0.949895, scale: 220.8437, x0: 70.0, y0: 131.3791 };
  var FULL = { x: 0, y: 0, w: 560, h: 360 };
  var TARGET = 46;      // px between marker centres, so 44px buttons never overlap
  var CLOSEST = 5;      // narrowest view in chart units, about 2.5 km
  var pins = el("rdMapPins"), listEl = el("rdMapList"), canvas = document.querySelector(".mapcanvas");
  var pinned = [];      // markers on screen: [{x, y, ids}]
  var shownBox = FULL;

  function chartPoint(b) {
    if (!b.lat || !b.lng) return null;
    return { id: b.id, x: CHART.x0 + (b.lng - CHART.lonMin) * CHART.scale * CHART.kx, y: CHART.y0 + (CHART.latMax - b.lat) * CHART.scale };
  }
  function points(list) { return list.map(chartPoint).filter(Boolean); }
  function ratio() { return canvas.clientWidth / canvas.clientHeight; }
  /** Chart units to pixels on screen for a view, matching the SVG's own "meet" fit. */
  function toScreen(pts, box) {
    var w = canvas.clientWidth, h = canvas.clientHeight, k = Math.min(w / box.w, h / box.h);
    var ox = (w - box.w * k) / 2, oy = (h - box.h * k) / 2, edge = TARGET / 2;
    return pts.map(function (p) { return { id: p.id, x: ox + (p.x - box.x) * k, y: oy + (p.y - box.y) * k }; })
      .filter(function (p) { return p.x >= 0 && p.x <= w && p.y >= 0 && p.y <= h; })
      .map(function (p) { return { id: p.id, x: Math.max(edge, Math.min(w - edge, p.x)), y: Math.max(edge, Math.min(h - edge, p.y)) }; });
  }
  function autoBox(a) {
    var pts = [];
    if (st.region) pts = points(a.length ? a : B.filter(function (b) { return b.rg === st.region; }));
    else if ((st.q || st.municipality || near) && a.length) pts = points(near ? a.slice(0, 9) : a);
    if (!pts.length) return FULL;
    var box = D.fit(pts, ratio(), 60);
    return box.w >= FULL.w ? FULL : box;
  }

  function drawMap(a) {
    if (!pins || !listEl || !canvas.clientWidth) return;
    shownBox = map.box || autoBox(a);
    canvas.querySelector("svg").setAttribute("viewBox", [shownBox.x, shownBox.y, shownBox.w, shownBox.h].map(function (v) { return v.toFixed(2); }).join(" "));
    var pts = points(a), hadFocus = pins.contains(document.activeElement);
    // The whole directory at once: one pill per coast, as on the homepage chart.
    var coasts = shownBox === FULL && !st.region && !st.q && !near && pts.length > 80;
    pinned = coasts ? [] : D.cluster(toScreen(pts, shownBox), TARGET);
    pins.innerHTML = coasts ? coastPills(pts) : pinned.map(marker).join("");
    if (hadFocus && pins.firstElementChild) pins.firstElementChild.focus({ preventScroll: true });

    var groups = pinned.some(function (g) { return g.ids.length > 1; });
    var note = coasts ? T.mapClusterHint : groups ? T.map_hint : T.mapPinHint;
    if (a.length > pts.length) note += " " + say(T.map_nopin, { count: a.length - pts.length }) + ".";
    set("rdMapModeNote", note);
    canvas.querySelector('[data-map-zoom="out"]').disabled = canvas.querySelector('[data-map-zoom="reset"]').disabled = shownBox.w >= FULL.w;
    canvas.querySelector('[data-map-zoom="in"]').disabled = shownBox.w <= CLOSEST;

    var rows = map.group ? a.filter(function (b) { return map.group.indexOf(b.id) > -1; }) : a;
    var shown = map.group ? rows : rows.slice(0, st.n);
    listEl.innerHTML = shown.map(function (b, i) { return D.mapRow(b, i + 1, st, CFG); }).join("") || D.empty(B, st, CFG);
    el("rdMapMore").hidden = rows.length <= shown.length;
    set("rdMapCount", map.group ? say(T.map_group, { count: rows.length }) : count(a.length));
    set("rdMapSummary", near ? T.sortedByLocation : st.region ? T.region[st.region] : T.wholeIsland);
    el("rdMapAll").hidden = !map.group;
    set("rdMapAll", say(T.map_all, { count: D.number(a.length) }));
    select(map.active);
  }

  function marker(g) {
    var at = ' style="left:' + g.x.toFixed(1) + "px;top:" + g.y.toFixed(1) + 'px"';
    if (g.ids.length === 1) {
      var b = byId[g.ids[0]];
      return '<button type="button" class="map-pin"' + at + ' data-id="' + esc(b.id) + '" aria-pressed="false" aria-label="' + esc(b.n + ", " + b.m) + '"></button>';
    }
    var names = g.ids.slice(0, 3).map(function (id) { return byId[id].n; }).join(", ");
    if (g.ids.length > 3) names += " " + say(T.map_group_more, { count: g.ids.length - 3 });
    return '<button type="button" class="map-group"' + at + ' data-group="' + esc(g.ids[0]) + '" aria-label="' +
      esc(say(zoomFor(g.ids) ? T.map_group_open : T.map_group_list, { count: g.ids.length, names: names })) + '">' + g.ids.length + "</button>";
  }
  /** The view that would split a group, or null when its beaches sit too close together. */
  function zoomFor(ids) {
    var pts = points(ids.map(function (id) { return byId[id]; })), box = D.fit(pts, ratio(), CLOSEST);
    if (box.w >= shownBox.w * 0.98) return null;
    return D.cluster(toScreen(pts, box), TARGET).length > 1 ? box : null;
  }

  function coastPills(pts) {
    // Each pill sits at the middle of its coast's beaches, pushed outward from
    // the island's centre so it floats just offshore, then nudged off its
    // neighbours. All in pixels, so it works at any canvas size.
    var w = canvas.clientWidth, h = canvas.clientHeight, groups = {};
    toScreen(pts, FULL).forEach(function (p) {
      var region = byId[p.id].rg;
      if (!region) return;
      var g = groups[region] || (groups[region] = { count: 0, x: 0, y: 0 });
      g.count++; g.x += p.x; g.y += p.y;
    });
    var centre = toScreen([{ x: 248, y: 198 }], FULL)[0];
    var small = window.matchMedia("(max-width: 640px)").matches, pw = small ? 103 : 144, ph = small ? 58 : 66;
    var cx = function (v) { return Math.max(pw / 2, Math.min(w - pw / 2, v)); };
    var cy = function (v) { return Math.max(ph / 2, Math.min(h - ph / 2, v)); };
    var pills = Object.keys(groups).map(function (region) {
      var g = groups[region], x = g.x / g.count, y = g.y / g.count;
      var dx = x - centre.x, dy = y - centre.y, len = Math.sqrt(dx * dx + dy * dy) || 1;
      return { region: region, count: g.count, x: cx(x + dx / len * w * 0.06), y: cy(y + dy / len * h * 0.13) };
    });
    // Clamping inside the loop lets a pill held at the edge hand its share of
    // the separation to its neighbour on a later pass.
    for (var pass = 0; pass < 5; pass++) {
      for (var i = 0; i < pills.length; i++) {
        for (var j = i + 1; j < pills.length; j++) {
          var a = pills[i], z = pills[j], ox = pw - Math.abs(a.x - z.x), oy = ph - Math.abs(a.y - z.y);
          if (ox <= 0 || oy <= 0) continue;
          if (ox / pw < oy / ph) {
            var sx = a.x < z.x ? -1 : 1;
            a.x = cx(a.x + sx * ox / 2); z.x = cx(z.x - sx * ox / 2);
          } else {
            var sy = a.y < z.y ? -1 : 1;
            a.y = cy(a.y + sy * oy / 2); z.y = cy(z.y - sy * oy / 2);
          }
        }
      }
    }
    return pills.map(function (p) {
      return '<button type="button" class="map-cluster" style="left:' + p.x.toFixed(1) + "px;top:" + p.y.toFixed(1) + 'px" data-region="' + p.region +
        '" aria-label="' + esc(T.region[p.region] + ", " + count(p.count)) + '"><b>' + p.count + "</b><span>" + esc(T.region[p.region]) + "</span></button>";
    }).join("");
  }

  /** Mark a beach on the chart and in the list without opening anything. */
  function highlight(id) {
    pins.querySelectorAll(".map-pin").forEach(function (p) { p.classList.toggle("is-active", p.dataset.id === id); });
    pins.querySelectorAll(".map-group").forEach(function (g) {
      var group = pinned.filter(function (x) { return x.ids[0] === g.dataset.group; })[0];
      g.classList.toggle("is-active", !!group && group.ids.indexOf(id) > -1);
    });
    listEl.querySelectorAll(".map-result").forEach(function (r) { r.classList.toggle("is-active", r.dataset.id === id); });
  }
  /** Choose a beach: preview it on the chart and bring its row into view. */
  function select(id) {
    var preview = el("rdMapPreview"), b = byId[id];
    map.active = b ? id : null;
    pins.querySelectorAll(".map-pin").forEach(function (p) { p.setAttribute("aria-pressed", String(p.dataset.id === id)); });
    highlight(map.active);
    preview.hidden = !b;
    if (!b) { preview.innerHTML = ""; return; }
    var access = D.accessText(b, st, CFG);
    preview.innerHTML = '<div class="ph" style="background-image:url(\'' + esc(b.img) + '\')"></div><div class="map-preview-copy"><b>' + esc(b.n) + "</b><small>" + esc(b.m) +
      (b.rt ? " · ★ " + b.rt.toFixed(1) + (b.rc ? " (" + D.number(b.rc) + ")" : "") : "") + "</small>" +
      (access ? "<small>" + esc(access) + "</small>" : "") + "<small>" + esc(D.facilitiesText(b, CFG)) + "</small>" +
      '<div class="map-preview-do"><a href="' + esc(CFG.prefix + b.slug) + '">' + esc(T.map_open) + '</a><button class="bt-cmp" type="button" data-id="' + esc(b.id) + '"></button></div></div>' +
      '<button class="bt-fav" type="button" data-id="' + esc(b.id) + '"></button>' +
      '<button class="map-preview-x" type="button" aria-label="' + esc(T.map_close) + '">×</button>';
    syncCards();
    // The card sits at the bottom unless that would cover the chosen point.
    var spot = pinned.filter(function (g) { return g.ids.indexOf(id) > -1; })[0];
    preview.classList.toggle("is-top", !!spot && spot.y > canvas.clientHeight - preview.offsetHeight - 34);
    var row = Array.prototype.filter.call(listEl.children, function (r) { return r.dataset.id === id; })[0];
    if (!row) {
      listEl.insertAdjacentHTML("afterbegin", D.mapRow(b, current().indexOf(b) + 1, st, CFG));
      row = listEl.firstElementChild;
      row.classList.add("is-active");
    }
    // Scroll the list itself; scrollIntoView would also move the page on phones.
    var top = row.offsetTop - listEl.offsetTop;
    if (top < listEl.scrollTop || top + row.offsetHeight > listEl.scrollTop + listEl.clientHeight) listEl.scrollTop = top - 6;
  }
  function look(change) {
    Object.assign(map, change);
    drawMap(current());
    commit("replace");
  }

  if (pins && listEl) {
    pins.addEventListener("click", function (e) {
      var coast = e.target.closest(".map-cluster"), group = e.target.closest(".map-group"), pin = e.target.closest(".map-pin");
      if (coast) setRegion(coast.dataset.region);
      else if (group) {
        var ids = pinned.filter(function (g) { return g.ids[0] === group.dataset.group; })[0].ids;
        look({ group: ids, box: zoomFor(ids) || map.box, active: null });
        listEl.scrollTop = 0;
      } else if (pin) { select(pin.dataset.id); commit("replace"); }
    });
    canvas.addEventListener("click", function (e) {
      var zoom = e.target.closest("[data-map-zoom]");
      if (e.target.closest(".map-preview-x")) closePreview();
      if (!zoom) return;
      var k = zoom.dataset.mapZoom === "in" ? 0.5 : 2, w = shownBox.w * k, h = shownBox.h * k;
      var box = { x: shownBox.x + (shownBox.w - w) / 2, y: shownBox.y + (shownBox.h - h) / 2, w: w, h: h };
      if (zoom.dataset.mapZoom === "reset" || w >= FULL.w) look({ box: FULL, group: null });
      else look({ box: w < CLOSEST ? null : box, group: zoom.dataset.mapZoom === "in" ? map.group : null });
      if (zoom.disabled) canvas.querySelector("[data-map-zoom]:not(:disabled)").focus({ preventScroll: true });
    });
    canvas.addEventListener("keydown", function (e) { if (e.key === "Escape" && map.active) closePreview(); });
    var closePreview = function () {
      var pin = pins.querySelector('.map-pin[aria-pressed="true"]');
      select(null);
      commit("replace");
      if (pin) pin.focus({ preventScroll: true });
    };
    ["mouseover", "focusin"].forEach(function (type) {
      listEl.addEventListener(type, function (e) {
        var row = e.target.closest(".map-result");
        if (row) highlight(row.dataset.id);
      });
    });
    listEl.addEventListener("mouseleave", function () { highlight(map.active); });
    listEl.addEventListener("click", function (e) { if (e.target.closest(".map-result")) commit("replace"); });
    el("rdMapAll").addEventListener("click", function () {
      look({ group: null, box: null });
      var first = listEl.querySelector("a");
      if (first) first.focus({ preventScroll: true });
    });
    el("rdMapMore").addEventListener("click", function () {
      var from = showMore(), next = listEl.children[from];
      if (next) next.focus();
    });
    var resizeTimer = null;
    window.addEventListener("resize", function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () { drawMap(current()); }, 250);
    });
  }

  /* ------------------------------------------------------------- start -- */
  function syncChatFab() {
    var heroBand = document.querySelector(".rd-home .hero-band");
    if (!heroBand || !window.matchMedia("(max-width: 640px)").matches) {
      document.body.classList.remove("rd-chat-muted");
      return;
    }
    document.body.classList.toggle("rd-chat-muted", window.scrollY < heroBand.offsetHeight - 80);
  }
  syncChatFab();
  window.addEventListener("scroll", syncChatFab, { passive: true });
  window.addEventListener("resize", syncChatFab);

  window.addEventListener("popstate", function (e) {
    var next = D.parse(window.location.search, CFG);
    typing = false;
    clearTimeout(typingTimer);
    typingTimer = null;
    var top = restoreMap(e.state);
    // Moving between #anchors also fires popstate; there is nothing to redraw.
    if (D.query(next) !== D.query(st) || near) {
      near = null;
      st = next;
      draw();
    } else if (pins) drawMap(current());
    if (listEl) listEl.scrollTop = top;
    syncLinks();
  });
  // A page restored from memory may predate saves made elsewhere.
  window.addEventListener("pageshow", function (e) { if (e.persisted) syncCards(); });

  // Links written before these parameters existed settle on the current form.
  if (/[?&](near|collection|activity|has_lifeguard|amenities|(tags|need)(\[|%5B))/i.test(window.location.search)) {
    window.history.replaceState(window.history.state, "", CFG.url(st) + window.location.hash);
  }
  var top = restoreMap(window.history.state);
  syncLinks();
  syncControls();
  syncCards();
  drawMap(current());
  if (listEl && top) listEl.scrollTop = top;
})();
