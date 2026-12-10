const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

let activeLocation = null;
const elements = new Map();
const requests = [];
let currentUser = { id: 7, location: "Vilnius, Lithuania" };
const weather = {
  city: "Nantes",
  country: "France",
  temperature: 7,
  feelsLike: 3,
  humidity: 80,
  windSpeed: 2.4,
  condition: "Clouds",
  description: "overcast clouds",
};
const recommendations = {
  assistant: "A concise recommendation.",
  cards: Object.fromEntries(["clothing", "rain", "outdoor", "focus"].map((key) => [key, {
    title: "Guidance",
    detail: "Personalized guidance.",
    reason: "Supported by the available weather.",
  }])),
  reasons: { temperature: "checked", rain: "checked", profile: "checked", humidity: "checked" },
  explanation: "A deterministic result.",
};

const context = {
  console: { log: console.log, warn: console.warn, error() {} },
  URLSearchParams,
  encodeURIComponent,
  sessionStorage: {
    getItem(key) {
      if (key === "climaActiveLocation") return activeLocation;
      if (key === "climaActiveLocationUserId") return activeLocation === null ? null : "7";
      assert.fail(`Unexpected session storage key: ${key}`);
    },
  },
  document: {
    addEventListener() {},
    querySelector(selector) {
      if (!elements.has(selector)) {
        elements.set(selector, { textContent: "", innerHTML: "", disabled: false });
      }
      return elements.get(selector);
    },
  },
  window: {
    sessionStorage: {
      getItem(key) {
        if (key === "climaActiveLocation") return activeLocation;
        if (key === "climaActiveLocationUserId") return activeLocation === null ? null : "7";
        return null;
      },
      setItem() {},
    },
    getClimaUser() { return currentUser; },
  },
  AbortController,
  URLSearchParams,
  requireClimaAuth: async () => currentUser,
  async fetch(url, init = {}) {
    requests.push({ url, init });
    if (url.startsWith("api.php?")) {
      return { ok: true, json: async () => weather };
    }
    return { ok: true, json: async () => ({ recommendations }) };
  },
};

vm.createContext(context);
vm.runInContext(fs.readFileSync("scripts/location-context.js", "utf8"), context);
vm.runInContext(fs.readFileSync("scripts/recommendations.js", "utf8"), context);

async function checkActiveGpsRequest() {
  requests.length = 0;
  activeLocation = JSON.stringify({
    city: "Nantes",
    country: "France",
    display: "Nantes, France",
    lat: 47.2184,
    lon: -1.5536,
  });
  await context.loadRecommendationsFromPython();

  assert.match(requests[0].url, /lat=47\.2184&lon=-1\.5536/);
  const body = JSON.parse(requests[1].init.body);
  assert.deepEqual(body, {
    locationSource: "active",
    location: { lat: 47.2184, lon: -1.5536, city: "Nantes" },
  });
  assert.equal(Object.hasOwn(body, "weather"), false);
  console.log("[PASS] GPS weather and recommendation requests use one active coordinate identity");
}

async function checkProfileFallback() {
  requests.length = 0;
  activeLocation = null;
  await context.loadRecommendationsFromPython();
  assert.match(requests[0].url, /city=Vilnius/);
  assert.deepEqual(JSON.parse(requests[1].init.body), { locationSource: "profile" });
  console.log("[PASS] Saved profile fallback is resolved server-side for recommendations");
}

async function checkInvalidActiveLocation() {
  requests.length = 0;
  activeLocation = JSON.stringify({ city: "Nantes", lat: 95, lon: 2 });
  await context.loadRecommendationsFromPython();
  assert.equal(requests.length, 0);
  console.log("[PASS] Invalid explicit GPS location does not fall back to profile or city weather");
}

async function checkMissingLocation() {
  requests.length = 0;
  activeLocation = null;
  currentUser = { id: 7, location: "" };
  await context.loadRecommendationsFromPython();
  assert.equal(requests.length, 0, "no weather or recommendation requests are sent without a location");
  assert.match(elements.get("#recommendations-status").textContent, /Select a location/i);
  currentUser = { id: 7, location: "Vilnius, Lithuania" };
  console.log("[PASS] No active or primary location stops recommendation weather requests with clear guidance");
}

async function main() {
  await checkActiveGpsRequest();
  await checkProfileFallback();
  await checkInvalidActiveLocation();
  await checkMissingLocation();

  for (const [file, bodyExpression] of [
    ["scripts/app.js", /body:\s*JSON\.stringify\(locationRequest\)/],
    ["scripts/forecast.js", /body:\s*JSON\.stringify\(window\.ClimaLocation\.recommendationPayload\(location\)\)/],
    ["scripts/assistant.js", /body:\s*JSON\.stringify\(window\.ClimaLocation\.recommendationPayload\(location\)\)/],
  ]) {
    const source = fs.readFileSync(file, "utf8");
    assert.match(source, bodyExpression, `${file} sends a location-only request`);
    const requestStart = source.indexOf('"backend/recommendations/generate.php"');
    const requestBlock = source.slice(requestStart, requestStart + 700);
    assert.doesNotMatch(requestBlock, /body:\s*JSON\.stringify\(\{\s*weather\s*:/);
  }
  const assistantSource = fs.readFileSync("scripts/assistant.js", "utf8");
  assert.match(assistantSource, /requestBody\.location\s*=\s*chatLocation\.query\s*\|\|\s*chatLocation\.city/);
  const dashboardSource = fs.readFileSync("scripts/app.js", "utf8");
  const forecastSource = fs.readFileSync("scripts/forecast.js", "utf8");
  const recommendationsSource = fs.readFileSync("scripts/recommendations.js", "utf8");
  for (const [file, source] of [
    ["Dashboard", dashboardSource],
    ["Weather Assistant", assistantSource],
    ["Forecast", forecastSource],
    ["Recommendations", recommendationsSource],
  ]) {
    assert.match(source, /window\.ClimaLocation\.weatherParams\(/, `${file} uses the shared weather identity`);
  }
  assert.match(dashboardSource, /newSearch\.lat\s*=\s*location\.coordinates\.lat/);
  assert.match(dashboardSource, /newSearch\.lon\s*=\s*location\.coordinates\.lon/);
  assert.match(dashboardSource, /newSearch\.query\s*=\s*location\.query/);
  assert.match(dashboardSource, /search\.lat,\s*search\.lon/);
  assert.doesNotMatch(recommendationsSource, /Klaipėda|Klaipeda/);
  assert.doesNotMatch(recommendationsSource, /No rain detail available|Clima generated your daily recommendation/);
  console.log("[PASS] Assistant preserves the original city identity and Dashboard recent searches preserve GPS pairs");
  console.log("[PASS] Dashboard, Forecast, and Assistant callers send location identity instead of weather measurements");
  console.log("\n6 passed; 0 failed.");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
