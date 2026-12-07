const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");
const values = new Map();
const storage = {
  getItem(key) { return values.has(key) ? values.get(key) : null; },
  setItem(key, value) { values.set(key, String(value)); },
  removeItem(key) { values.delete(key); },
};
const window = { sessionStorage: storage };
vm.runInNewContext(
  fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"),
  { window, URLSearchParams, Number, String, Array, Object, JSON },
);
const locations = window.ClimaLocation;

function active(value) {
  storage.setItem("climaActiveLocation", JSON.stringify(value));
  return locations.resolve({ location: "Klaipėda, Lithuania" }, storage);
}

let location = active({ city: "Nantes", query: "Nantes", country: "France", display: "Nantes, France" });
assert.equal(location.status, "location");
assert.equal(location.source, "active");
assert.equal(location.query, "Nantes");
assert.equal(locations.weatherParams(location).toString(), "city=Nantes");
assert.deepEqual(JSON.parse(JSON.stringify(locations.recommendationPayload(location))), {
  locationSource: "active",
  location: { city: "Nantes" },
});
console.log("[PASS] Active city identity is shared by weather and recommendation requests");

location = active({ city: "Nantes Métropole", query: "Nantes", country: "France" });
assert.equal(location.query, "Nantes");
assert.equal(locations.weatherParams(location).toString(), "city=Nantes");
assert.deepEqual(JSON.parse(JSON.stringify(locations.recommendationPayload(location))), {
  locationSource: "active", location: { city: "Nantes" },
});
const storedCity = locations.toStoredActive(location, { city: "Nantes Métropole", country: "France" });
assert.equal(storedCity.query, "Nantes");
assert.equal(storedCity.city, "Nantes Métropole");
console.log("[PASS] Original active city query is preserved instead of rebuilding it from the display label");

location = active({ city: "Current location", display: "Current location", lat: 0, lon: -0.75 });
assert.deepEqual(JSON.parse(JSON.stringify(location.coordinates)), { lat: 0, lon: -0.75 });
assert.equal(locations.weatherParams(location).toString(), "lat=0&lon=-0.75");
assert.deepEqual(JSON.parse(JSON.stringify(locations.recommendationPayload(location))), {
  locationSource: "active",
  location: { lat: 0, lon: -0.75 },
});
console.log("[PASS] GPS coordinates, including zero and negative values, take priority");

location = locations.createActiveCoordinates(-90, 180, { city: "Tromsø" });
const storedGps = locations.toStoredActive(location, { city: "Tromsø", country: "Norway" });
assert.deepEqual(JSON.parse(JSON.stringify(storedGps)), {
  city: "Tromsø", country: "Norway", display: "Tromsø, Norway", lat: -90, lon: 180,
});
console.log("[PASS] GPS coordinates survive active-location storage updates");

location = active({ city: "Nantes", lat: 47.2 });
assert.equal(location.status, "unavailable");
assert.equal(location.source, "active");
console.log("[PASS] Incomplete GPS selection cannot fall back to city or saved profile location");

location = active({ city: "Nantes", lat: 95, lon: 2 });
assert.equal(location.status, "unavailable");
console.log("[PASS] Out-of-range GPS pair remains explicitly unavailable");

storage.removeItem("climaActiveLocation");
location = locations.resolve({ location: "Vilnius, Lithuania" }, storage);
assert.equal(location.status, "location");
assert.equal(location.source, "profile");
assert.deepEqual(JSON.parse(JSON.stringify(locations.recommendationPayload(location))), { locationSource: "profile" });
assert.equal(locations.weatherParams(location).toString(), "city=Vilnius");
console.log("[PASS] Saved profile is used only when there is no active selection");

location = locations.resolve({ location: "" }, storage);
assert.equal(location.status, "none");
console.log("[PASS] Missing active and saved locations produce an unavailable context without a default city");

for (const file of ["app.html", "assistant-chat.html", "forecast.html", "recommendations.html"]) {
  const html = fs.readFileSync(path.join(root, file), "utf8");
  assert.match(html, /scripts\/location-context\.js/);
  const helperIndex = html.indexOf("scripts/location-context.js");
  const consumerName = file === "app.html" ? "scripts/app.js"
    : file === "assistant-chat.html" ? "scripts/assistant.js"
      : file === "forecast.html" ? "scripts/forecast.js" : "scripts/recommendations.js";
  assert.ok(helperIndex < html.indexOf(consumerName), `${file} loads resolver before consumer`);
}
console.log("[PASS] All four pages load the shared resolver before their location consumer");
console.log("\n9 passed; 0 failed.");
