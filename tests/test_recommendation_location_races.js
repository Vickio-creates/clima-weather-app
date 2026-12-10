const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");
const elements = new Map();
function element(selector) {
  if (!elements.has(selector)) {
    elements.set(selector, {
      textContent: "",
      innerHTML: "",
      disabled: false,
      className: "",
      classList: { toggle() {} },
    });
  }
  return elements.get(selector);
}
const listeners = new Map();
const document = {
  addEventListener(type, callback) { listeners.set(`document:${type}`, callback); },
  querySelector: element,
};
const sessionValues = new Map([
  ["climaActiveLocation", JSON.stringify({ city: "Paris", country: "France" })],
  ["climaActiveLocationUserId", "8"],
]);
const sessionStorage = {
  getItem(key) { return sessionValues.has(key) ? sessionValues.get(key) : null; },
  setItem(key, value) { sessionValues.set(key, String(value)); },
};
let profile = { id: 8, location: "Klaipėda, Lithuania" };
const fetchCalls = [];
const pendingWeather = [];
const pendingRecommendations = [];
function deferred() {
  let resolve;
  const promise = new Promise((done) => { resolve = done; });
  return { promise, resolve };
}
const window = {
  sessionStorage,
  getClimaUser() { return profile; },
  addEventListener() {},
  lucide: { createIcons() {} },
};
const context = {
  window,
  document,
  sessionStorage,
  URLSearchParams,
  AbortController,
  lucide: { createIcons() {} },
  console: { log() {}, warn() {}, error() {} },
  requireClimaAuth: async () => profile,
  fetch(url, init = {}) {
    fetchCalls.push({ url, init });
    const request = deferred();
    (url.startsWith("api.php?") ? pendingWeather : pendingRecommendations).push(request);
    return request.promise;
  },
};
vm.createContext(context);
vm.runInContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
vm.runInContext(fs.readFileSync(path.join(root, "scripts/recommendations.js"), "utf8"), context);

function response(payload, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

async function flush() {
  await Promise.resolve();
  await Promise.resolve();
  await new Promise((resolve) => setImmediate(resolve));
}

(async () => {
  const oldRequest = context.loadRecommendationsFromPython();
  await flush();
  assert.equal(pendingWeather.length, 1);
  assert.match(fetchCalls[0].url, /city=Paris/);

  sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Vilnius", country: "Lithuania" }));
  context.handleRecommendationLocationChange();
  await flush();
  assert.equal(pendingWeather.length, 2);
  assert.match(fetchCalls[1].url, /city=Vilnius/);

  pendingWeather[0].resolve(response({ city: "Paris", country: "France", temperature: 9, condition: "Clouds" }));
  await oldRequest;
  assert.equal(pendingRecommendations.length, 0, "stale weather does not start recommendation generation");

  pendingWeather[1].resolve(response({ city: "Vilnius", country: "Lithuania", temperature: 4, condition: "Rain" }));
  await flush();
  assert.equal(pendingRecommendations.length, 1);
  assert.deepEqual(JSON.parse(fetchCalls[2].init.body), {
    locationSource: "active", location: { city: "Vilnius" },
  });
  pendingRecommendations[0].resolve(response({
    recommendations: {
      assistant: "Vilnius guidance.",
      cards: {
        clothing: { title: "Vilnius jacket", detail: "Wear a warm layer." },
        rain: { title: "Rain preparation", detail: "Rain is forecast." },
        outdoor: { title: "Outdoor plans", detail: "Plan around the rain." },
        focus: { title: "Weather focus", detail: "Check the forecast." },
      },
    },
  }));
  await flush();
  assert.equal(element("#recommendation-location").textContent, "Vilnius, Lithuania");
  assert.equal(element("#wear-recommendation-page").textContent, "Vilnius jacket");
  assert.equal(element("#recommendations-status").textContent, "Your recommendations are up to date.");
  console.log("[PASS] A location change aborts and invalidates the previous recommendation cycle");

  sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Paris", country: "France" }));
  context.handleRecommendationLocationChange();
  await flush();
  pendingWeather[2].resolve(response({ city: "Paris", country: "France", temperature: 9, condition: "Clouds" }));
  await flush();
  assert.equal(pendingRecommendations.length, 2);

  sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Nantes", country: "France" }));
  context.handleRecommendationLocationChange();
  await flush();
  pendingRecommendations[1].resolve(response({
    recommendations: { cards: { clothing: { title: "Stale Paris advice", detail: "Stale." } } },
  }));
  await flush();
  assert.notEqual(element("#wear-recommendation-page").textContent, "Stale Paris advice");
  pendingWeather[3].resolve(response({ city: "Nantes", country: "France", temperature: 12, condition: "Clouds" }));
  await flush();
  pendingRecommendations[2].resolve(response({
    recommendations: { cards: { clothing: { title: "Nantes advice", detail: "Current." } } },
  }));
  await flush();
  assert.equal(element("#recommendation-location").textContent, "Nantes, France");
  assert.equal(element("#wear-recommendation-page").textContent, "Nantes advice");
  console.log("[PASS] A late recommendation response cannot replace advice for the newly selected location");

  const failedWeatherRequest = context.loadRecommendationsFromPython();
  await flush();
  pendingWeather[4].resolve(response({ error: "rate_limited" }, 429));
  await failedWeatherRequest;
  assert.equal(element("#recommendation-temperature").textContent, "--°C");
  assert.equal(element("#recommendations-status").textContent,
    "Recommendations are temporarily unavailable. Please try again.");
  console.log("[PASS] Weather request failure clears stale weather and advice using neutral status text");

  const failedRecommendationRequest = context.loadRecommendationsFromPython();
  await flush();
  pendingWeather[5].resolve(response({ city: "Nantes", country: "France", temperature: 4, condition: "Rain" }));
  await flush();
  pendingRecommendations[3].resolve(response({ error: "server detail must not be shown" }, 503));
  await failedRecommendationRequest;
  assert.equal(element("#recommendation-temperature").textContent, "4°C");
  assert.equal(element("#wear-recommendation-detail").textContent,
    "Recommendation unavailable with the current information.");
  assert.equal(element("#recommendations-status").textContent,
    "Recommendations are temporarily unavailable. Please try again.");
  console.log("[PASS] Recommendation failure keeps validated weather while clearing advice and hiding endpoint details");

  context.updateRecommendationCards({ cards: {} });
  assert.equal(element("#wear-recommendation-detail").textContent,
    "Recommendation unavailable with the current information.");
  assert.equal(element("#assistant-recommendation-text").textContent,
    "Recommendation unavailable with the current information.");
  console.log("[PASS] Missing backend recommendation fields render neutral unavailable text, not local advice");
  console.log("\n5 passed; 0 failed.");
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
