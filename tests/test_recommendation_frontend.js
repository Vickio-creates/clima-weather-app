const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

const elements = new Map();
const context = {
  document: {
    addEventListener() {},
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, { textContent: "", innerHTML: "" });
      return elements.get(selector);
    },
  },
  window: {},
  console,
  fetch() {},
  sessionStorage: { getItem() { return null; } },
};

vm.createContext(context);
vm.runInContext(fs.readFileSync("scripts/recommendations.js", "utf8"), context);

function renderWeather(data) {
  for (const element of elements.values()) {
    element.textContent = "";
    element.innerHTML = "";
  }
  context.testWeather = data;
  vm.runInContext(
    'updateRecommendationWeatherCard(testWeather, "Klaipėda, Lithuania")',
    context
  );
  return new Map([...elements].map(([key, value]) => [key, { ...value }]));
}

let rendered = renderWeather({
  temperature: 0,
  feelsLike: null,
  humidity: 0,
  windSpeed: 0,
  condition: "Clouds",
});
assert.equal(rendered.get("#recommendation-temperature").textContent, "0°C");
assert.equal(rendered.get("#recommendation-feels-like").textContent, "--°C");
assert.equal(rendered.get("#recommendation-humidity").textContent, "0%");
assert.equal(rendered.get("#recommendation-wind").textContent, "0 m/s");
assert.match(rendered.get("#recommendation-weather-detail").textContent, /Feels like --°C/);
console.log("[PASS] Frontend preserves legitimate zeroes and leaves missing feels-like unavailable");

rendered = renderWeather({
  temperature: NaN,
  feelsLike: Infinity,
  humidity: 101,
  windSpeed: -1,
  condition: "Unknown",
  description: "unavailable",
});
assert.equal(rendered.get("#recommendation-temperature").textContent, "--°C");
assert.equal(rendered.get("#recommendation-feels-like").textContent, "--°C");
assert.equal(rendered.get("#recommendation-humidity").textContent, "--%");
assert.equal(rendered.get("#recommendation-wind").textContent, "-- m/s");
assert.equal(rendered.get("#recommendation-condition").textContent, "Condition unavailable");
assert.match(rendered.get("#recommendation-weather-icon").innerHTML, /data-lucide="cloud"/);
console.log("[PASS] Invalid measurements and unknown conditions render neutral placeholders");

rendered = renderWeather({ temperature: -5, condition: "Snow", description: "Unknown" });
assert.equal(rendered.get("#recommendation-temperature").textContent, "-5°C");
assert.equal(rendered.get("#recommendation-feels-like").textContent, "--°C");
assert.equal(rendered.get("#recommendation-condition").textContent, "Snow");
console.log("[PASS] Frontend preserves valid negative temperatures");

(async function testSharedRecommendationRendering() {
const sharedRecommendation = {
  assistant: "An umbrella may be useful today.",
  cards: {
    clothing: { title: "Warm jacket", detail: "A warm jacket may feel comfortable." },
    rain: { title: "No rain indicated", detail: "The same-day forecast gives a 0% chance." },
    outdoor: { title: "Normal daily conditions", detail: "No major weather issue is detected." },
    focus: { title: "Personal guidance", detail: "Your saved preferences were considered." },
  },
  reasons: { temperature: "Temperature checked.", rain: "Forecast checked.", profile: "Profile checked." },
  explanation: "Guidance uses the selected local-day forecast.",
};

context.testRecommendations = sharedRecommendation;
vm.runInContext("updateRecommendationCards(testRecommendations)", context);
assert.equal(elements.get("#umbrella-recommendation-page").textContent, "No rain indicated");
assert.equal(elements.get("#outdoor-recommendation-page").textContent, "Normal daily conditions");

const dashboardElements = new Map();
function dashboardElement(selector) {
  if (!dashboardElements.has(selector)) {
    dashboardElements.set(selector, {
      textContent: "",
      children: [],
      appendChild(child) { this.children.push(child); },
      append(...children) { this.children.push(...children); },
      replaceChildren() { this.children = []; this.textContent = ""; },
    });
  }
  return dashboardElements.get(selector);
}
const dashboardContext = {
  document: {
    addEventListener() {},
    querySelector: dashboardElement,
    createElement() {
      return {
        textContent: "",
        children: [],
        append(...children) { this.children.push(...children); },
      };
    },
  },
  window: {},
  console,
  fetch: async () => ({
    ok: true,
    json: async () => ({ recommendations: sharedRecommendation }),
  }),
};
vm.createContext(dashboardContext);
vm.runInContext(fs.readFileSync("scripts/app.js", "utf8"), dashboardContext);
await dashboardContext.loadPersonalizedDashboardGuidance(
  { temperature: 7, condition: "Mist", feelsLike: 5 },
  { locationSource: "active", location: { city: "Paris" } },
);
assert.equal(dashboardElements.get("#umbrella-recommendation").textContent, "No rain indicated");
assert.equal(dashboardElements.get("#outdoor-recommendation").textContent, "Normal daily conditions");
assert.equal(elements.get("#umbrella-recommendation-page").textContent,
  dashboardElements.get("#umbrella-recommendation").textContent);
assert.equal(elements.get("#outdoor-recommendation-page").textContent,
  dashboardElements.get("#outdoor-recommendation").textContent);
console.log("[PASS] Dashboard and Recommendations render the same response categories consistently");

console.log("\n4 passed; 0 failed.");
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
