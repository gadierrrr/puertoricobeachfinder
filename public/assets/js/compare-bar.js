/* The site-wide "beaches to compare" bar at the end of components/footer.php.
   The selection lives in BFShelf; this file draws it and keeps the function
   names other pages call through data-action. */
(function () {
  "use strict";
  var bar = document.getElementById("compare-bar"), shelf = window.BFShelf;
  if (!bar || !shelf) return;
  var list = document.getElementById("compare-beaches"), count = document.getElementById("compare-count");
  var words = bar.dataset, off = document.body.classList.contains("no-cmpbar");
  var below = document.querySelectorAll(".mob-actionbar, .beach-sticky-bar");
  function named(text, name) { return text.replace(":name", function () { return name; }); }

  function thumbnail(beach) {
    var li = document.createElement("li"), img = document.createElement("img"), name = document.createElement("span"), x = document.createElement("button");
    // Only this site's own pictures: the stored value is not trusted as a URL.
    img.src = /^\/(?!\/)/.test(beach.image || "") ? beach.image : "/images/beaches/placeholder-beach.webp";
    img.setAttribute("data-fallback-src", "/images/beaches/placeholder-beach.webp");
    img.alt = "";
    name.textContent = beach.name;
    x.type = "button"; x.textContent = "×";
    x.setAttribute("aria-label", named(words.remove, beach.name));
    x.addEventListener("click", function () {
      shelf.compare.remove(beach.id);
      var next = list.querySelector("button");
      if (next) next.focus();
    });
    li.append(img, name, x);
    return li;
  }
  /** Sit above the page's own bottom bar, and tell the chat button how high both are. */
  function place() {
    if (!bar.classList.contains("is-open")) return;
    var lift = 0;
    below.forEach(function (node) {
      var style = getComputedStyle(node);
      if (style.display !== "none" && style.position === "fixed") lift = Math.max(lift, node.offsetHeight);
    });
    document.body.style.setProperty("--cmpbar-lift", lift + "px");
    document.body.style.setProperty("--cmpbar-height", bar.offsetHeight + "px");
  }
  function updateCompareBar() {
    var beaches = shelf.compare.list(), open = beaches.length > 0 && !off;
    list.replaceChildren.apply(list, beaches.map(thumbnail));
    count.textContent = words.count.replace(":count", beaches.length);
    bar.classList.toggle("is-open", open);
    document.body.classList.toggle("has-cmpbar", open);
    place();
  }
  function updateCompareButtons() {
    document.querySelectorAll(".compare-btn").forEach(function (btn) {
      var on = shelf.compare.has(btn.dataset.beachId);
      btn.classList.toggle("active", on);
      btn.setAttribute("aria-pressed", String(on));
    });
  }
  window.updateCompareBar = updateCompareBar;
  window.updateCompareButtons = updateCompareButtons;
  window.toggleCompare = function (id, name, image, btn) {
    var result = shelf.compare.toggle({ id: id, name: name, image: image });
    if (result === "full") {
      if (typeof window.showToast === "function") window.showToast(words.full, "warning", 3000);
    } else if (btn) btn.setAttribute("aria-label", named(result === "added" ? words.remove : words.add, name));
    return result;
  };
  window.removeFromCompareBar = function (id) { shelf.compare.remove(id); };
  window.clearCompareSelection = function () { shelf.compare.clear(); };
  window.goToCompare = function () {
    var ids = shelf.compare.list().map(function (b) { return encodeURIComponent(b.id); });
    if (ids.length) window.location.href = words.url + "?beaches=" + ids.join(",");
  };

  shelf.on(function (d) { if (d.key === "compare") { updateCompareBar(); updateCompareButtons(); } });
  document.body.addEventListener("htmx:afterSwap", updateCompareButtons);
  below.forEach(function (node) { new MutationObserver(place).observe(node, { attributes: true, attributeFilter: ["class", "style", "hidden"] }); });
  window.addEventListener("resize", place);
  updateCompareBar();
  updateCompareButtons();
})();
