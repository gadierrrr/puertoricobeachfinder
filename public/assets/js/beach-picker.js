/* The beach chooser in components/planner/beach-picker.php, used by the planner
   and compare pages. The whole list is fetched once and searched here, without
   regard to accents. <dialog> supplies the focus trap, Escape and focus return.
   BFPicker.open({ skip: [ids], full: bool, pick: function (beach) {} }) */
(function () {
  "use strict";
  var dialog = document.getElementById("beach-picker");
  if (!dialog || !window.BFPlan) return;
  var strings = JSON.parse(dialog.dataset.strings);
  var input = dialog.querySelector("[data-picker-input]"), list = dialog.querySelector("[data-picker-list]");
  var status = dialog.querySelector("[data-picker-status]"), retry = dialog.querySelector("[data-picker-retry]");
  var beaches = null, options = {};

  function load() {
    status.textContent = strings.loading;
    retry.hidden = true;
    return fetch("/api/beach-plan.php?index=1")
      .then(function (r) { if (!r.ok) throw new Error("index"); return r.json(); })
      .then(function (data) { if (!data.success) throw new Error("index"); beaches = data.beaches; render(); })
      .catch(function () { status.textContent = strings.failed; retry.hidden = false; });
  }
  function row(beach) {
    var li = document.createElement("li"), button = document.createElement("button"), img = document.createElement("img");
    var text = document.createElement("span"), name = document.createElement("strong"), town = document.createElement("small");
    button.type = "button";
    img.src = beach.image; img.alt = ""; img.width = 44; img.height = 44; img.loading = "lazy";
    img.setAttribute("data-fallback-src", "/images/beaches/placeholder-beach.webp");
    name.textContent = beach.name; town.textContent = beach.town;
    text.append(name, town); button.append(img, text); li.append(button);
    button.addEventListener("click", function () { dialog.close(); options.pick(beach); });
    return li;
  }
  function render() {
    list.replaceChildren();
    if (options.full) { status.textContent = strings.full; return; }
    if (!beaches) return;
    var skip = options.skip || [];
    var found = BFPlan.search(beaches.filter(function (b) { return skip.indexOf(b.id) < 0; }), input.value, 30);
    found.items.forEach(function (b) { list.append(row(b)); });
    var text = found.total === 0 ? strings.none : (found.total === 1 ? strings.one :
      (found.items.length < found.total ? strings.first : strings.many));
    status.textContent = BFPlan.fill(text, { count: found.total, shown: found.items.length });
  }

  input.addEventListener("input", render);
  retry.addEventListener("click", function () { load(); input.focus(); });
  dialog.querySelector("[data-picker-close]").addEventListener("click", function () { dialog.close(); });
  dialog.addEventListener("click", function (e) { if (e.target === dialog) dialog.close(); });
  // Up and down move between the field and the results; Enter in the field takes a lone match.
  dialog.addEventListener("keydown", function (e) {
    var buttons = Array.prototype.slice.call(list.querySelectorAll("button")), at = buttons.indexOf(document.activeElement);
    if (e.key === "ArrowDown" && buttons.length) { e.preventDefault(); buttons[Math.min(at + 1, buttons.length - 1)].focus(); }
    else if (e.key === "ArrowUp" && at > -1) { e.preventDefault(); (at === 0 ? input : buttons[at - 1]).focus(); }
    else if (e.key === "Enter" && e.target === input) { e.preventDefault(); if (buttons.length === 1) buttons[0].click(); }
  });

  window.BFPicker = {
    open: function (next) {
      options = next;
      input.value = "";
      dialog.showModal();
      input.focus();
      if (beaches || options.full) render(); else load();
    }
  };
})();
