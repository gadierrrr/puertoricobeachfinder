/* Compare page: the address says which beaches are shown, the shelf remembers
   them, so the choice is still there when the visitor comes back. */
(function () {
  "use strict";
  var root = document.getElementById("compare"), node = document.getElementById("compare-config"), shelf = window.BFShelf;
  if (!root || !node || !shelf) return;
  var config = JSON.parse(node.textContent), ids = config.beaches.map(function (b) { return b.id; });
  function go(list) {
    var query = list.length ? "?beaches=" + list.map(encodeURIComponent).join(",") + (config.from ? "&from=" + config.from : "") : "";
    location.assign(config.path + query);
  }

  if (config.asked) {
    // Beaches in the address win; any that no longer exist drop out here.
    shelf.compare.replace(config.beaches);
  } else if (shelf.compare.list().length) {
    location.replace(config.path + "?beaches=" + shelf.compare.list().map(function (b) { return encodeURIComponent(b.id); }).join(","));
    return;
  }

  root.querySelectorAll("[data-compare-add]").forEach(function (button) {
    button.hidden = false;
    button.addEventListener("click", function () {
      window.BFPicker.open({ skip: ids, full: ids.length >= shelf.compare.max, pick: function (beach) { go(ids.concat(beach.id)); } });
    });
  });
  // These are links; the shelf has to forget the beach before the next page reads it.
  root.addEventListener("click", function (e) {
    var remove = e.target.closest("[data-compare-remove]");
    if (remove) shelf.compare.remove(remove.getAttribute("data-compare-remove"));
    else if (e.target.closest("[data-compare-clear]")) shelf.compare.clear();
  });
  var base = root.querySelector("[data-compare-base]");
  if (base) {
    base.querySelector("button").hidden = true;
    base.addEventListener("change", function () { base.submit(); });
  }
})();
