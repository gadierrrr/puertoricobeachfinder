/* Browser copy of travelEstimate() in inc/travel.php. Constants and bases come
   from travelClientConfig(); scripts/test-travel.php keeps the two equal. */
(function (root) {
  "use strict";
  function miles(aLat, aLng, bLat, bLng) {
    var R = 6371000, rad = Math.PI / 180;
    var dLat = (bLat - aLat) * rad, dLng = (bLng - aLng) * rad;
    var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
      Math.cos(aLat * rad) * Math.cos(bLat * rad) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)) / 1609.344;
  }
  /** beach: { lat, lng, island: "culebra" | "vieques" | null, boatOnly: bool } */
  function estimate(config, baseKey, beach) {
    var base = config && config.bases ? config.bases[baseKey] : null;
    var lat = Number(beach && beach.lat), lng = Number(beach && beach.lng);
    if (!base || !lat || !lng) return { kind: "unknown", miles: null, min: null, max: null };
    var m = miles(base.lat, base.lng, lat, lng);
    var shown = Math.round(m * 10) / 10;
    if (beach.boatOnly || (beach.island || null) !== (base.island || null)) {
      return { kind: "crossing", miles: shown, min: null, max: null };
    }
    var road = m * config.roadFactor;
    var minutes = Math.min(road, config.localMiles) / config.localMph * 60 +
      Math.max(0, road - config.localMiles) / config.openMph * 60;
    var low = Math.max(5, Math.round(minutes * 0.8 / 5) * 5);
    return { kind: "drive", miles: shown, min: low, max: Math.max(low + 5, Math.ceil(minutes * 1.25 / 5) * 5) };
  }
  var api = { estimate: estimate, miles: miles };
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  else root.BFTravel = api;
})(typeof window !== "undefined" ? window : this);
