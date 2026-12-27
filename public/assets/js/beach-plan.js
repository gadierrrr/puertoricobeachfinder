/* The beach-day page: the visitor's plan and saved list. The plan is one object
   kept on the device under "bf_beach_day"; beach facts always come from the
   server. Nothing typed here is sent anywhere unless the visitor shares it. */
(function () {
  "use strict";
  var P = window.BFPlan, root = document.getElementById("beach-day"), configNode = document.getElementById("beach-day-config");
  if (!P || !root || !configNode) return;
  var config = JSON.parse(configNode.textContent), S = config.s, KEY = "bf_beach_day", MAX_COSTS = 20, MAX_EXTRAS = 20;
  var $ = function (sel, from) { return (from || root).querySelector(sel); };
  var $$ = function (sel, from) { return Array.prototype.slice.call((from || root).querySelectorAll(sel)); };
  var setup = $("[data-planner-setup]"), detail = $("[data-planner-detail]"), other = $("[data-planner-other]");
  var plan = null, facts = config.facts, writable = true, answers = {}, request = 0;

  /* ---- device storage ---- */
  function stored() {
    try { return P.clean(JSON.parse(localStorage.getItem(KEY) || "null")); } catch (e) { return null; }
  }
  function storageWorks() {
    try { localStorage.setItem("bf_probe", "1"); localStorage.removeItem("bf_probe"); return true; } catch (e) { return false; }
  }
  var canStore = storageWorks();
  /** Keep the plan, with a plain copy for the offline page. A plan opened over another one is not kept until adopted. */
  function save() {
    if (!plan || !facts || !writable || !canStore) return showKept();
    var copy = Object.assign({}, plan, { name: facts.name, view: {
      title: P.fill(S.share_title, { name: facts.name }), lang: config.lang, sections: P.sections(plan, facts, S, true)
    } });
    try {
      localStorage.setItem(KEY, JSON.stringify(copy));
      // The address may still hold a shared plan; the kept copy replaces it.
      if (location.search) history.replaceState(null, "", location.pathname + location.hash);
    } catch (e) { canStore = false; }
    showKept();
  }
  function showKept() {
    var node = $("[data-plan-kept]");
    if (node) node.textContent = !canStore ? S.not_stored : (writable ? S.stored + ("serviceWorker" in navigator ? " " + S.offline_ready : "") : "");
  }
  function track(name, props) { if (typeof window.bfTrack === "function") window.bfTrack(name, props || {}); }

  /* ---- plan facts ---- */
  function load(beach, date, backup) {
    var key = [beach, date, backup].join("|"), mine = ++request;
    if (answers[key]) return Promise.resolve(apply(answers[key], mine));
    detail.setAttribute("aria-busy", "true");
    return fetch("/api/beach-plan.php", {
      method: "POST", body: new URLSearchParams({ view: "plan", lang: config.lang, beach: beach, date: date, backup: backup || "" })
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (!data.success) throw new Error("plan");
      answers[key] = data;
      return apply(data, mine);
    }).catch(function () {
      if (mine === request) $("[data-planner-status]").textContent = navigator.onLine === false ? S.offline_failed : S.load_failed;
      return false;
    }).finally(function () { if (mine === request) detail.removeAttribute("aria-busy"); });
  }
  function apply(data, mine) {
    if (mine !== request) return false; // a newer choice is already loading
    facts = data.facts;
    detail.innerHTML = data.html;
    $("[data-planner-status]").textContent = "";
    return true;
  }
  /** Load facts for `next` and only then make it the plan on screen. */
  function show(next, focus) {
    return load(next.beach, next.date, next.backup === "none" ? "" : next.backup).then(function (ok) {
      if (!ok) { fillSetup(); return false; }
      plan = next;
      wire();
      if (focus) { var title = $("#bday-plan-title"); if (title) title.focus(); }
      return true;
    });
  }

  /* ---- drawing ---- */
  function fillSetup() {
    if (!plan) return;
    setup.elements.beach.disabled = false;
    setup.elements.beach.value = plan.beach;
    setup.elements.date.value = plan.date;
    setup.elements.from.value = plan.from;
    $("[data-planner-beach]").textContent = facts.name;
    var pick = $("[data-planner-pick]");
    pick.textContent = S.change_beach;
    pick.classList.remove("bday-btn--main");
    var jump = $("[data-jump-plan]");
    if (jump) jump.hidden = false;
  }
  function reveal(from) { $$("[data-needs-js]", from).forEach(function (n) { n.hidden = false; }); }
  function wire() {
    if (facts.date !== plan.date) plan.date = facts.date; // the server drops past dates
    if (plan.backup !== "none" && !facts.backups.some(function (b) { return b.slug === plan.backup; })) {
      plan.backup = facts.backups.length ? facts.backups[0].slug : "";
    }
    fillSetup();
    reveal(detail);
    drawTimes(); drawTravel(); drawCosts(); drawPacking();
    $$('[name="bday-backup"]', detail).forEach(function (r) { r.checked = r.value === plan.backup; });
    $("[data-plan-notes]").value = plan.notes;
    $('[data-plan-take="share"]').hidden = typeof navigator.share !== "function";
    save();
  }
  function changed() { save(); }
  function drawTravel() {
    var travel = facts.travel[plan.from], water = P.crosses(plan, facts);
    $("[data-plan-travel]").textContent = travel ? travel.text : S.travel_pick;
    $$("[data-plan-crossing]", detail).forEach(function (n) { n.hidden = !water; });
    $$("[data-plan-no-crossing]", detail).forEach(function (n) { n.hidden = water; });
  }
  function drawTimes() {
    var shown = P.times(plan.times, facts.travel[plan.from], facts.sunset), own = false;
    P.TIME_KEYS.forEach(function (k) {
      var field = $('[data-plan-time="' + k + '"]');
      if (field !== document.activeElement) field.value = shown[k];
      own = own || Boolean(plan.times[k]);
      $('[data-plan-time-note="' + k + '"]').textContent = plan.times[k] ? S.time_yours : "";
    });
    $("[data-plan-order]").hidden = P.inOrder(shown, P.crosses(plan, facts));
    $("[data-plan-reset-times]").hidden = !own;
  }
  function field(label, value, max, mode) {
    var wrap = document.createElement("label"), text = document.createElement("span"), input = document.createElement("input");
    wrap.className = "bday-field"; text.textContent = label;
    input.type = "text"; input.value = value; input.maxLength = max; input.autocomplete = "off";
    if (mode) input.inputMode = mode;
    wrap.append(text, input);
    return { wrap: wrap, input: input };
  }
  function removeButton(label, fn) {
    var b = document.createElement("button");
    b.type = "button"; b.className = "bday-x"; b.textContent = "×"; b.setAttribute("aria-label", label);
    b.addEventListener("click", fn);
    return b;
  }
  function drawCosts() {
    var list = $("[data-plan-costs]");
    list.replaceChildren();
    plan.costs.forEach(function (cost, i) {
      var li = document.createElement("li"), error = document.createElement("small");
      var label = field(S.cost_label, cost.label, 60), amount = field(S.cost_amount, cost.amount, 12, "decimal");
      error.className = "bday-error"; error.id = "bday-cost-error-" + i; error.setAttribute("role", "status");
      function check() {
        var bad = amount.input.value.trim() !== "" && P.cents(amount.input.value) === null;
        error.textContent = bad ? S.cost_invalid : "";
        amount.input.setAttribute("aria-invalid", String(bad));
      }
      amount.input.setAttribute("aria-describedby", error.id);
      label.input.addEventListener("input", function () { cost.label = label.input.value; changed(); });
      amount.input.addEventListener("input", function () { cost.amount = amount.input.value; drawTotal(); changed(); });
      amount.input.addEventListener("change", check);
      check();
      li.append(label.wrap, amount.wrap, removeButton(S.cost_remove, function () {
        plan.costs.splice(i, 1); drawCosts(); changed(); $("[data-plan-cost-add]").focus();
      }), error);
      list.append(li);
    });
    $("[data-plan-cost-add]").hidden = plan.costs.length >= MAX_COSTS;
    drawTotal();
  }
  function drawTotal() {
    $("[data-plan-total-row]").hidden = !plan.costs.length;
    $("[data-plan-total]").textContent = P.money(P.total(plan.costs));
  }
  function drawPacking() {
    var list = $("[data-plan-packing]");
    $$("[data-plan-own]", list).forEach(function (n) { n.remove(); });
    plan.extras.forEach(function (item, i) {
      var li = document.createElement("li"), box = document.createElement("input"), label = document.createElement("label");
      li.setAttribute("data-plan-own", ""); box.type = "checkbox"; box.id = "bday-own-" + i; box.setAttribute("data-plan-packed", "own:" + item);
      label.htmlFor = box.id; label.textContent = item;
      li.append(box, label, removeButton(P.fill(S.pack_remove, { name: item }), function () {
        plan.extras.splice(i, 1);
        plan.packed = plan.packed.filter(function (k) { return k !== "own:" + item; });
        drawPacking(); changed(); $("[data-plan-extra] input").focus();
      }));
      list.append(li);
    });
    $$("[data-plan-packed]", list).forEach(function (box) { box.checked = plan.packed.indexOf(box.getAttribute("data-plan-packed")) > -1; });
  }

  /* ---- editing the plan ---- */
  detail.addEventListener("input", function (e) {
    if (e.target.matches("[data-plan-notes]")) { plan.notes = e.target.value; changed(); }
  });
  detail.addEventListener("change", function (e) {
    var t = e.target, time = t.getAttribute("data-plan-time"), packed = t.getAttribute("data-plan-packed");
    if (time) {
      if (t.value) plan.times[time] = t.value; else delete plan.times[time];
      drawTimes(); changed();
    } else if (packed) {
      plan.packed = plan.packed.filter(function (k) { return k !== packed; });
      if (t.checked) plan.packed.push(packed);
      changed();
    } else if (t.name === "bday-backup") { plan.backup = t.value; changed(); }
  });
  // A field being typed in is left alone; once left, an emptied one shows its suggestion again.
  detail.addEventListener("focusout", function (e) { if (plan && e.target.matches("[data-plan-time]")) setTimeout(function () { if (plan) drawTimes(); }, 0); });
  detail.addEventListener("submit", function (e) {
    if (!e.target.matches("[data-plan-extra]")) return;
    e.preventDefault();
    var input = $("input", e.target), item = input.value.trim();
    if (!item || plan.extras.indexOf(item) > -1 || plan.extras.length >= MAX_EXTRAS) return;
    plan.extras.push(item); input.value = ""; drawPacking(); changed();
  });
  detail.addEventListener("click", function (e) {
    var t = e.target.closest("button");
    if (!t) return;
    if (t.matches("[data-plan-reset-times]")) {
      plan.times = {}; drawTimes(); changed();
      $('[data-plan-time="arrive"]').focus();
    } else if (t.matches("[data-plan-cost-add]")) {
      plan.costs.push({ label: "", amount: "" }); drawCosts(); changed();
      $("[data-plan-costs] li:last-child input").focus();
    } else if (t.matches("[data-plan-clear]")) { clearPlan(); }
    else if (t.hasAttribute("data-plan-take")) take(t.getAttribute("data-plan-take"));
  });
  function clearPlan() {
    if (!window.confirm(S.clear_confirm)) return;
    if (writable) { try { localStorage.removeItem(KEY); } catch (e) {} }
    request++; plan = null; facts = null; writable = true;
    history.replaceState(null, "", location.pathname);
    detail.replaceChildren();
    setup.reset();
    ["beach", "date", "from"].forEach(function (n) { setup.elements[n].value = ""; });
    $("[data-planner-beach]").textContent = "";
    $("[data-planner-status]").textContent = S.cleared;
    other.hidden = true;
    var pick = $("[data-planner-pick]");
    pick.textContent = S.choose_beach; pick.classList.add("bday-btn--main"); pick.focus();
    var mine = stored();
    if (mine) offerMine(mine);
  }

  /* ---- choosing beach, date and start ---- */
  function choose(slug) {
    var next = plan ? Object.assign({}, plan, { beach: slug, backup: "", times: {}, packed: [] }) : P.blank(slug);
    if (!plan) { next.date = setup.elements.date.value; next.from = setup.elements.from.value; }
    return show(next, true).then(function (ok) { if (ok) track("beach_day_plan"); });
  }
  $("[data-planner-pick]").addEventListener("click", function () {
    BFPicker.open({ skip: facts ? [facts.id] : [], pick: function (beach) { choose(beach.slug); } });
  });
  setup.addEventListener("submit", function (e) { e.preventDefault(); });
  setup.addEventListener("change", function (e) {
    if (!plan) return;
    if (e.target.name === "from") {
      // A new start makes the visitor's own journey times wrong, but not the beach ones.
      plan.from = e.target.value;
      ["leave", "cross", "back", "home"].forEach(function (k) { delete plan.times[k]; });
      drawTravel(); drawTimes(); changed();
    } else if (e.target.name === "date") {
      if (e.target.validity && !e.target.validity.valid) return;
      show(Object.assign({}, plan, { date: e.target.value }), false);
    }
  });

  /* ---- a link opened over an existing plan ---- */
  function offerMine(mine) {
    writable = false;
    $("p", other).textContent = P.fill(S.other_plan, { name: mine.name || mine.beach });
    other.hidden = false;
    showKept();
  }
  $("[data-planner-mine]").addEventListener("click", function () {
    var mine = stored();
    if (!mine) return;
    writable = true;
    show(mine, true).then(function (ok) { if (ok) other.hidden = true; else writable = false; });
  });
  $("[data-planner-adopt]").addEventListener("click", function () {
    writable = true; other.hidden = true; save(); $("[data-planner-pick]").focus();
  });

  /* ---- taking it along ---- */
  function message(text) { $("[data-plan-status]").textContent = text; }
  function shareUrl() { return config.planUrl + "?" + P.shareQuery(plan); }
  function copy(text) {
    var manual = $("[data-plan-manual]"), box = $("textarea", manual);
    function byHand() { manual.hidden = false; box.value = text; box.focus(); box.select(); message(""); }
    manual.hidden = true;
    if (!navigator.clipboard || !navigator.clipboard.writeText) return byHand();
    navigator.clipboard.writeText(text).then(function () { message(S.copied); }, byHand);
  }
  function fillPrint() {
    var box = document.getElementById("beach-day-print");
    box.replaceChildren();
    document.body.classList.toggle("bday-has-print", Boolean(plan && facts));
    if (!plan || !facts) return;
    var h = document.createElement("h1");
    h.textContent = P.fill(S.share_title, { name: facts.name });
    box.append(h);
    P.sections(plan, facts, S, true).forEach(function (part) {
      var section = document.createElement("section"), title = document.createElement("h2"), ul = document.createElement("ul");
      title.textContent = part.title;
      part.lines.forEach(function (line) { var li = document.createElement("li"); li.textContent = line; ul.append(li); });
      section.append(title, ul); box.append(section);
    });
    var foot = document.createElement("p");
    foot.textContent = S.file_footer;
    box.append(foot);
  }
  window.addEventListener("beforeprint", fillPrint);
  function take(how) {
    var title = P.fill(S.share_title, { name: facts.name }), text = P.fill(S.share_text, { name: facts.name });
    if (facts.dateText) text += ", " + facts.dateText;
    track("beach_day_take", { method: how });
    if (how === "print") { fillPrint(); window.print(); }
    else if (how === "download") {
      var blob = new Blob([P.documentHtml(P.sections(plan, facts, S, true), title, config.lang, S.file_footer)], { type: "text/html;charset=utf-8" });
      var link = document.createElement("a"), url = URL.createObjectURL(blob);
      link.href = url; link.download = config.lang === "es" ? "dia-de-playa.html" : "beach-day.html";
      link.click();
      setTimeout(function () { URL.revokeObjectURL(url); }, 30000);
      message(S.download_done);
    }
    else if (how === "text") copy(title + "\n\n" + P.plainText(P.sections(plan, facts, S, true), S.file_footer));
    else if (how === "link") copy(shareUrl());
    else if (how === "whatsapp") window.open("https://wa.me/?text=" + encodeURIComponent(text + "\n" + shareUrl()), "_blank", "noopener");
    else if (how === "share") navigator.share({ title: title, text: text, url: shareUrl() }).catch(function () {});
  }

  /* ---- saved beaches ---- */
  var savedList = $('[data-saved-list="device"]'), savedStatus = $("[data-saved-status]"), shelfKnown = {}, shelfRequest = 0;
  var accountIds = $$('[data-shelf-source="account"]').map(function (n) { return n.getAttribute("data-shelf-id"); });
  function drawSaved() {
    var ids = BFShelf.saves.list().filter(function (id, i, all) { return accountIds.indexOf(id) < 0 && all.indexOf(id) === i; }).slice(0, 50);
    var missing = ids.filter(function (id) { return !(id in shelfKnown); });
    if (!missing.length) return paintSaved(ids);
    var mine = ++shelfRequest;
    savedStatus.textContent = S.saved_loading;
    fetch("/api/beach-plan.php", { method: "POST", body: new URLSearchParams({ view: "shelf", lang: config.lang, ids: missing.join(",") }) })
      .then(function (r) { return r.json(); }).then(function (data) {
        if (!data.success) throw new Error("shelf");
        var holder = document.createElement("template");
        holder.innerHTML = data.html;
        missing.forEach(function (id) { shelfKnown[id] = null; }); // unpublished since it was saved
        $$("[data-shelf-id]", holder.content).forEach(function (n) { shelfKnown[n.getAttribute("data-shelf-id")] = n; });
        savedStatus.textContent = "";
        if (mine === shelfRequest) drawSaved();
      }).catch(function () { savedStatus.textContent = S.saved_failed; });
  }
  function paintSaved(ids) {
    var nodes = ids.map(function (id) { return shelfKnown[id]; }).filter(Boolean).reverse();
    savedList.replaceChildren.apply(savedList, nodes);
    savedList.hidden = !nodes.length;
    $('[data-saved-heading="device"]').hidden = !nodes.length;
    $("[data-saved-empty]").hidden = Boolean(nodes.length || $('[data-shelf-source="account"]'));
    drawCompare();
  }
  function drawCompare() {
    $$("[data-shelf-compare]").forEach(function (b) {
      var on = BFShelf.compare.has(b.closest("[data-shelf-id]").getAttribute("data-shelf-id"));
      b.setAttribute("aria-pressed", String(on));
      b.textContent = on ? S.comparing : S.compare;
    });
    var chosen = BFShelf.compare.list(), go = $("[data-saved-compare]");
    go.hidden = chosen.length < 2;
    go.textContent = P.fill(S.compare_go, { count: chosen.length });
    go.href = config.compareUrl + "?beaches=" + chosen.map(function (b) { return encodeURIComponent(b.id); }).join(",");
  }
  function removeAccountSave(id) {
    var body = new URLSearchParams({ beach_id: id, csrf_token: config.csrf });
    return fetch("/api/toggle-favorite.php?format=json", { method: "POST", body: body }).then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.success) throw new Error("favorite");
        // It had already been removed elsewhere, so the toggle saved it again: undo that.
        if (d.is_favorite) return fetch("/api/toggle-favorite.php?format=json", { method: "POST", body: body });
      });
  }
  $("#saved").addEventListener("click", function (e) {
    var item = e.target.closest("[data-shelf-id]");
    if (!item) return;
    var id = item.getAttribute("data-shelf-id"), name = item.getAttribute("data-shelf-name");
    if (e.target.closest("[data-shelf-compare]")) {
      var result = BFShelf.compare.toggle({ id: id, name: name, image: item.getAttribute("data-shelf-image") });
      savedStatus.textContent = result === "full" ? S.picker_full : "";
    } else if (e.target.closest("[data-shelf-remove]")) {
      var done = function () { savedStatus.textContent = P.fill(S.removed_named, { name: name }); $("#bday-saved-title").focus(); };
      if (item.getAttribute("data-shelf-source") === "device") { BFShelf.saves.remove(id); done(); }
      else removeAccountSave(id).then(function () {
        accountIds.splice(accountIds.indexOf(id), 1); item.remove(); BFShelf.saves.remove(id); done();
        if (!accountIds.length) $('[data-saved-heading="account"]').hidden = true;
        drawSaved();
      }).catch(function () { savedStatus.textContent = S.remove_failed; });
    }
  });
  BFShelf.on(function (d) { if (d.key === "saves") drawSaved(); else drawCompare(); });

  /* ---- start ---- */
  var served = detail.innerHTML; // before any part is revealed
  reveal(root);
  $("[data-planner-submit]").hidden = true; // changes apply at once
  if (!canStore) { var blocked = $("[data-planner-blocked]"); blocked.textContent = S.saved_blocked; blocked.hidden = false; }
  drawSaved();
  var mine = stored();
  if (config.facts) {
    answers[[config.params.beach, config.params.date, config.params.backup].join("|")] = { facts: config.facts, html: served };
    var linked = Object.assign(P.blank(config.params.beach), {
      from: config.params.from, date: config.params.date, backup: config.params.backup, times: Object.assign({}, config.params.times)
    });
    if (mine && P.conflicts(mine, linked)) { plan = linked; offerMine(mine); wire(); }
    else if (mine) show(mine, false).then(function (ok) { if (!ok) { plan = linked; wire(); } });
    else { plan = linked; wire(); }
  } else if (mine) show(mine, false);
})();
