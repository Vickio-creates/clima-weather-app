const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");
const values = new Map();
const userId = "41";
const storage = {
  getItem(key) { return values.has(key) ? values.get(key) : null; },
  setItem(key, value) { values.set(key, String(value)); },
  removeItem(key) { values.delete(key); },
};
const localValues = new Map();
const localStorage = {
  getItem(key) { return localValues.has(key) ? localValues.get(key) : null; },
  setItem(key, value) { localValues.set(key, String(value)); },
  removeItem(key) { localValues.delete(key); },
};
const window = { sessionStorage: storage, localStorage };
vm.runInNewContext(
  fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"),
  { window, URLSearchParams, Number, String, Array, Object, JSON },
);
const locations = window.ClimaLocation;

function active(value) {
  storage.setItem("climaActiveLocation", JSON.stringify(value));
  storage.setItem("climaActiveLocationUserId", userId);
  return locations.resolve({ id: userId, location: "Klaipėda, Lithuania" }, storage);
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
storage.removeItem("climaActiveLocationUserId");
location = locations.resolve({ id: userId, location: "Vilnius, Lithuania" }, storage);
assert.equal(location.status, "location");
assert.equal(location.source, "profile");
assert.deepEqual(JSON.parse(JSON.stringify(locations.recommendationPayload(location))), { locationSource: "profile" });
assert.equal(locations.weatherParams(location).toString(), "city=Vilnius");
console.log("[PASS] Saved profile is used only when there is no active selection");

location = locations.resolve({ id: userId, location: "" }, storage);
assert.equal(location.status, "none");
assert.equal(locations.weatherParams(location), null);
assert.equal(locations.recommendationPayload(location), null);
console.log("[PASS] Missing active and saved locations produce an unavailable context without a default city");

storage.setItem("climaActiveLocation", JSON.stringify({ city: "Paris", query: "Paris", country: "France" }));
storage.setItem("climaActiveLocationUserId", "40");
location = locations.resolve({ id: 41, location: "Vilnius, Lithuania" }, storage);
assert.equal(location.status, "location");
assert.equal(location.source, "profile");
assert.equal(location.city, "Vilnius");
assert.equal(storage.getItem("climaActiveLocation"), null);
console.log("[PASS] A prior account's active city is discarded in favor of the current user's saved location");

location = locations.createActiveCoordinates(0, -0.75, { city: "GPS City", country: "Example" });
assert.equal(locations.storeActiveLocation(location, { id: 41 }, storage), true);
assert.equal(storage.getItem("climaActiveLocationUserId"), "41");
assert.equal(locations.resolve({ id: 41, location: "Vilnius, Lithuania" }, storage).coordinates.lon, -0.75);
console.log("[PASS] Active GPS location is owned by and persists for the authenticated account");

localStorage.setItem("climaAccountStateUserId", "42");
const oldAccountLocation = locations.resolve({ id: 41, location: "Klaipėda, Lithuania" }, storage);
assert.equal(oldAccountLocation.status, "unavailable");
assert.equal(oldAccountLocation.requestKey, "active:unavailable-location");
location = locations.resolve({ id: 42, location: "Oslo, Norway" }, storage);
assert.equal(location.source, "profile");
assert.equal(location.city, "Oslo");
console.log("[PASS] A different account cannot reuse the previous account's GPS selection");

storage.setItem("climaActiveLocation", JSON.stringify({ city: "Old Tab City" }));
storage.removeItem("climaActiveLocationUserId");
location = locations.resolve({ id: 42, location: "Riga, Latvia" }, storage);
assert.equal(location.source, "profile");
assert.equal(location.city, "Riga");
assert.equal(storage.getItem("climaActiveLocation"), null);
console.log("[PASS] Legacy active selections without an account owner safely fall back to the authenticated profile");

for (const file of ["app.html", "assistant-chat.html", "forecast.html", "recommendations.html", "alerts.html"]) {
  const html = fs.readFileSync(path.join(root, file), "utf8");
  assert.match(html, /scripts\/location-context\.js/);
  const helperIndex = html.indexOf("scripts/location-context.js");
  const consumerName = file === "app.html" ? "scripts/app.js"
    : file === "assistant-chat.html" ? "scripts/assistant.js"
      : file === "forecast.html" ? "scripts/forecast.js"
        : file === "alerts.html" ? "scripts/alerts.js" : "scripts/recommendations.js";
  assert.ok(helperIndex < html.indexOf(consumerName), `${file} loads resolver before consumer`);
}
console.log("[PASS] All five weather pages load the shared resolver before their location consumer");
console.log("\n13 passed; 0 failed.");
