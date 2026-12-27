/* Beach-day planning rules with no page attached: times, money, sharing and the
   take-away text. beach-plan.js puts them on the page; scripts/test-beach-plan.js
   runs them in node. Nothing here reads a clock, the network or a location. */
(function (host) {
  "use strict";
  var TIME_KEYS = ["leave", "cross", "arrive", "pack", "back", "home"];
  var SLUG = /^[a-z0-9][a-z0-9-]{0,150}$/;
  var DAY = 1440, STAY = 240, ARRIVE = 600, BEFORE_SUNSET = 30;

  /** Lowercase without accents, for matching only. */
  function fold(text) {
    return String(text || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().trim();
  }
  /** Beaches whose name, town or other known name contains every typed word; name matches first. */
  function search(index, query, limit) {
    var words = fold(query).split(/\s+/).filter(Boolean);
    var hits = index.filter(function (b) {
      var text = b.folded || (b.folded = fold([b.name, b.town, b.aka].join(" ")));
      return words.every(function (w) { return text.indexOf(w) > -1; });
    });
    if (words.length) {
      var q = words.join(" ");
      var rank = function (b) { var i = fold(b.name).indexOf(q); return i === 0 ? 0 : (i > 0 ? 1 : 2); };
      hits.sort(function (a, b) { return rank(a) - rank(b); });
    }
    return { total: hits.length, items: hits.slice(0, limit || 30) };
  }

  /** "HH:MM" to minutes after midnight, or null. */
  function toMinutes(value) {
    var m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(value || "");
    return m ? Number(m[1]) * 60 + Number(m[2]) : null;
  }
  function toTime(minutes) {
    var m = ((Math.round(minutes) % DAY) + DAY) % DAY;
    return ("0" + Math.floor(m / 60)).slice(-2) + ":" + ("0" + (m % 60)).slice(-2);
  }
  function showTime(value) {
    var m = toMinutes(value);
    if (m === null) return "";
    var h = Math.floor(m / 60);
    return (h % 12 || 12) + ":" + ("0" + (m % 60)).slice(-2) + (h < 12 ? " AM" : " PM");
  }

  /**
   * Fill the times the visitor has not set. A drive uses the long end of the
   * approximate range. Where water has to be crossed, or no base is chosen,
   * the journey stays empty: only the visitor knows their ferry or flight.
   */
  function times(chosen, travel, sunset) {
    var out = {}, set = {};
    TIME_KEYS.forEach(function (k) { out[k] = set[k] = toMinutes(chosen && chosen[k]); });
    var drive = travel && travel.kind === "drive" ? travel.max : null;
    if (out.arrive === null && !(travel && travel.kind === "crossing")) {
      out.arrive = set.leave !== null && drive !== null ? set.leave + drive : ARRIVE;
    }
    if (out.pack === null && out.arrive !== null) {
      var latest = toMinutes(sunset);
      out.pack = out.arrive + STAY;
      if (latest !== null && out.arrive < latest - BEFORE_SUNSET) out.pack = Math.min(out.pack, latest - BEFORE_SUNSET);
    }
    if (drive !== null) {
      if (out.leave === null) out.leave = out.arrive - drive;
      if (out.home === null) out.home = out.pack + drive;
    }
    var result = {};
    TIME_KEYS.forEach(function (k) { result[k] = out[k] === null ? "" : toTime(out[k]); });
    return result;
  }
  /** Whether this trip crosses water: depends on the start as well as the beach. */
  function crosses(plan, facts) {
    var travel = facts.travel[plan.from];
    return travel ? travel.kind === "crossing" : Boolean(facts.crossing);
  }
  /** False when two filled-in times run backwards. */
  function inOrder(shown, crossing) {
    var last = -1;
    return TIME_KEYS.every(function (k) {
      if (!crossing && (k === "cross" || k === "back")) return true;
      var m = toMinutes(shown[k]);
      if (m === null) return true;
      var ok = m >= last;
      last = m;
      return ok;
    });
  }

  /** Whole cents from "12", "$12.50" or "12,50"; null when it is not an amount. */
  function cents(value) {
    var text = String(value == null ? "" : value).replace(/[$\s]/g, "").replace(/,(?=\d{3}(?:\D|$))/g, "").replace(",", ".");
    if (!/^\d{1,6}(\.\d{1,2})?$/.test(text)) return null;
    return Math.round(Number(text) * 100);
  }
  function money(amount) { return "$" + (amount / 100).toFixed(2); }
  function total(costs) {
    return (costs || []).reduce(function (sum, c) { return sum + (cents(c.amount) || 0); }, 0);
  }

  function text(value, max) { return String(value == null ? "" : value).slice(0, max); }
  /** A stored plan, reduced to known fields of the right shape. Null when there is none. */
  function clean(raw) {
    if (!raw || typeof raw !== "object" || !SLUG.test(raw.beach || "")) return null;
    var plan = blank(raw.beach);
    plan.name = text(raw.name, 120);
    if (/^\d{4}-\d{2}-\d{2}$/.test(raw.date || "")) plan.date = raw.date;
    if (SLUG.test(raw.from || "")) plan.from = raw.from;
    if (raw.backup === "none" || SLUG.test(raw.backup || "")) plan.backup = raw.backup;
    TIME_KEYS.forEach(function (k) { if (raw.times && toMinutes(raw.times[k]) !== null) plan.times[k] = raw.times[k]; });
    (Array.isArray(raw.costs) ? raw.costs : []).slice(0, 20).forEach(function (c) {
      if (c && typeof c === "object") plan.costs.push({ label: text(c.label, 60), amount: text(c.amount, 12) });
    });
    ["packed", "extras"].forEach(function (k) {
      if (Array.isArray(raw[k])) plan[k] = raw[k].slice(0, 40).map(function (x) { return text(x, 80); }).filter(Boolean);
    });
    plan.notes = text(raw.notes, 1000);
    return plan;
  }
  function blank(beach) {
    return { beach: beach || "", name: "", date: "", from: "", backup: "", times: {}, costs: [], packed: [], extras: [], notes: "" };
  }

  /**
   * What a shared link may carry, and nothing else: beach, base town, date,
   * backup and the times the visitor set. Never notes, amounts or a position.
   */
  function shareQuery(plan) {
    var pairs = [["beach", plan.beach], ["from", plan.from], ["date", plan.date], ["backup", plan.backup === "none" ? "" : plan.backup]];
    TIME_KEYS.forEach(function (k) { pairs.push([k, plan.times[k]]); });
    return pairs.filter(function (p) { return p[1]; })
      .map(function (p) { return p[0] + "=" + encodeURIComponent(p[1]); }).join("&");
  }
  /** True when opening `incoming` would change a plan the visitor already has. */
  function conflicts(stored, incoming) {
    if (!stored || !incoming || !incoming.beach) return false;
    if (stored.beach !== incoming.beach) return true;
    return ["from", "date", "backup"].some(function (k) { return incoming[k] && incoming[k] !== stored[k]; }) ||
      TIME_KEYS.some(function (k) { return incoming.times && incoming.times[k] && incoming.times[k] !== stored.times[k]; });
  }

  function fill(template, values) {
    return String(template).replace(/:([a-z]+)/g, function (all, key) { return key in values ? values[key] : all; });
  }
  /**
   * The plan as titled lists of plain lines. Printing, copying, the download and
   * the offline page all use this one reading; copied text goes through shareText.
   * facts: text prepared by the server; s: translated labels.
   * includePrivate adds the visitor's costs and notes (their own copies only).
   */
  function sections(plan, facts, s, includePrivate) {
    var out = [], shown = times(plan.times, facts.travel[plan.from] || null, facts.sunset);
    var water = crosses(plan, facts);
    var backup = (facts.backups || []).filter(function (b) { return b.slug === plan.backup; })[0];
    function add(title, lines) {
      lines = lines.filter(Boolean);
      if (lines.length) out.push({ title: title, lines: lines });
    }
    add(facts.name + ", " + facts.town, [
      plan.date ? s.date + ": " + facts.dateText : "",
      plan.from && facts.travel[plan.from] ? s.from + ": " + facts.travel[plan.from].base : "",
      plan.from && facts.travel[plan.from] ? facts.travel[plan.from].text : ""
    ]);
    add(s.arrival, facts.arrival);
    add(s.timeline, TIME_KEYS.map(function (k) { return shown[k] && (water || (k !== "cross" && k !== "back")) ? showTime(shown[k]) + "  " + s["time_" + k] : ""; })
      .concat(shown.leave || shown.arrive ? [s.approximate] : []));
    if (backup) add(s.backup, [backup.name + ", " + backup.town, backup.reason]);
    add(s.packing, facts.packing.filter(function (p) { return water || !p.crossing; }).map(function (p) { return p.label; }).concat(plan.extras));
    add(s.conditions, facts.conditions);
    if (includePrivate) {
      var costs = plan.costs.filter(function (c) { return c.label || cents(c.amount) !== null; });
      add(s.costs, (facts.fees.length ? facts.fees : [facts.feeUnknown]).concat(costs.map(function (c) {
        var amount = cents(c.amount);
        return (c.label || s.cost) + ": " + (amount === null ? s.unconfirmed : money(amount));
      }), costs.length ? [s.total + ": " + money(total(costs))] : []));
      add(s.notes, plan.notes.split(/\r?\n/));
    }
    return out;
  }
  function plainText(list, footer) {
    return list.map(function (part) {
      return part.title.toUpperCase() + "\n" + part.lines.map(function (l) { return "- " + l; }).join("\n");
    }).concat(footer ? [footer] : []).join("\n\n");
  }
  /** "Copy as text": made to be pasted to someone else, so never costs or notes. */
  function shareText(plan, facts, s, title, footer) {
    return title + "\n\n" + plainText(sections(plan, facts, s, false), footer);
  }
  /**
   * Removes account saves. The endpoint only switches a save on or off, so a beach
   * counts as removed once the server has answered that it is not saved.
   * send(id) posts one switch and resolves to the response. The returned function
   * gives null, and sends nothing, while the same beach is still being removed.
   */
  function saveRemover(send) {
    var busy = {};
    function flip(id) {
      return send(id).then(function (r) {
        if (!r.ok) throw new Error("favorite: HTTP " + r.status);
        return r.json();
      }).then(function (d) {
        if (!d || d.success !== true || typeof d.is_favorite !== "boolean") throw new Error("favorite: no answer");
        return d.is_favorite;
      });
    }
    return function (id) {
      if (busy[id]) return null;
      busy[id] = true;
      function free() { delete busy[id]; }
      var job = flip(id)
        // It had already been removed elsewhere, so this saved it again: switch it back.
        .then(function (saved) { return saved && flip(id); })
        .then(function (saved) { if (saved) throw new Error("favorite: still saved"); });
      job.then(free, free);
      return job;
    };
  }
  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; });
  }
  /** One file with no scripts, fonts or images, so it opens with no connection. */
  function documentHtml(list, title, lang, footer) {
    var e = escapeHtml;
    return '<!DOCTYPE html>\n<html lang="' + e(lang) + '"><head><meta charset="UTF-8">' +
      '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' + e(title) + "</title><style>" +
      "body{font:17px/1.5 system-ui,sans-serif;color:#15222B;background:#F5EFDF;margin:0;padding:24px}main{max-width:640px;margin:auto}" +
      "h1{font-size:1.6rem}h2{font-size:1.1rem;margin:1.4em 0 .3em;border-bottom:1px solid #15222B33}ul{padding-left:1.2em;margin:.3em 0}" +
      "li{overflow-wrap:anywhere}@media print{body{background:#fff;padding:0}}</style></head><body><main><h1>" + e(title) + "</h1>" +
      list.map(function (part) {
        return "<h2>" + e(part.title) + "</h2><ul>" + part.lines.map(function (l) { return "<li>" + e(l) + "</li>"; }).join("") + "</ul>";
      }).join("") + "<p><small>" + e(footer || "") + "</small></p></main></body></html>\n";
  }

  var api = {
    TIME_KEYS: TIME_KEYS, fold: fold, search: search, toMinutes: toMinutes, toTime: toTime, showTime: showTime,
    times: times, crosses: crosses, inOrder: inOrder, cents: cents, money: money, total: total, clean: clean, blank: blank,
    shareQuery: shareQuery, conflicts: conflicts, fill: fill, sections: sections, plainText: plainText, shareText: shareText,
    saveRemover: saveRemover, documentHtml: documentHtml
  };
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  else host.BFPlan = api;
})(typeof window !== "undefined" ? window : this);
