const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

class MockElement {
  constructor(tagName) {
    this.tagName = tagName;
    this.className = "";
    this.attributes = {};
    this.children = [];
    this.dataset = {};
    this.style = {};
    this.hidden = false;
    this.parentNode = null;
    this._text = "";
  }

  set textContent(value) {
    this._text = String(value);
    this.children = [];
  }

  get textContent() {
    return this._text + this.children.map((child) => child.textContent).join("");
  }

  setAttribute(name, value) {
    this.attributes[name] = String(value);
  }

  appendChild(child) {
    if (child.isFragment) {
      for (const fragmentChild of [...child.children]) this.appendChild(fragmentChild);
      child.children = [];
      return child;
    }
    child.parentNode = this;
    this.children.push(child);
    return child;
  }

  replaceChildren(...children) {
    this.children = [];
    this._text = "";
    children.forEach((child) => this.appendChild(child));
  }

  replaceWith(replacement) {
    this.replacement = replacement;
  }

  querySelector(selector) {
    if (selector === "time.message-time") {
      return findByClass(this, "message-time");
    }
    return null;
  }
}

function findByClass(node, className) {
  if ((node.className || "").split(/\s+/).includes(className)) return node;
  for (const child of node.children || []) {
    const found = findByClass(child, className);
    if (found) return found;
  }
  return null;
}

function findAllByClass(node, className, results = []) {
  if ((node.className || "").split(/\s+/).includes(className)) results.push(node);
  for (const child of node.children || []) findAllByClass(child, className, results);
  return results;
}

function findAllByTag(node, tagName, results = []) {
  if ((node.tagName || "").toLowerCase() === tagName.toLowerCase()) results.push(node);
  for (const child of node.children || []) findAllByTag(child, tagName, results);
  return results;
}

const elements = new Map();
const idElements = new Map();
let fetchCount = 0;
const document = {
  readyState: "loading",
  addEventListener() {},
  querySelector(selector) {
    if (!elements.has(selector)) {
      if (
        selector === "#assistant-messages-list" ||
        selector === "#assistant-welcome-card" ||
        selector === ".assistant-weather-panel" ||
        selector.startsWith("#weather-panel-")
      ) {
        const element = new MockElement("div");
        elements.set(selector, element);
        if (selector.startsWith("#")) idElements.set(selector.slice(1), element);
      } else {
        elements.set(selector, null);
      }
    }
    return elements.get(selector);
  },
  querySelectorAll() {
    return [];
  },
  getElementById(id) {
    if (!idElements.has(id)) idElements.set(id, new MockElement("i"));
    return idElements.get(id);
  },
  createElement(tagName) {
    return new MockElement(tagName);
  },
  createDocumentFragment() {
    const fragment = new MockElement("#fragment");
    fragment.isFragment = true;
    return fragment;
  },
};

const context = {
  document,
  window: {
    getClimaUser() { return contextUser; },
    localStorage: {
      getItem(key) { return key === "climaAccountStateUserId" ? accountMarker : null; },
    },
    sessionStorage: {
      getItem() { return null; },
      removeItem() {},
    },
  },
  fetch() {
    fetchCount++;
    throw new Error("Card rendering must not make requests.");
  },
  console,
  Intl,
  Date,
  Set,
  Object,
  Array,
};
let contextUser = { id: 11 };
let accountMarker = "11";
vm.createContext(context);

// Expose the private renderer only in this isolated VM so tests exercise the production functions.
let source = fs.readFileSync("scripts/assistant.js", "utf8");
const initialization = "  initializeMessageComposer();";
assert.ok(source.includes(initialization), "Assistant initialization hook should be present");
source = source.replace(
  initialization,
  "  window.__assistantCardTest = { createMessage, renderHistory, renderWeatherPanel, validateRecommendationCards, validateWeatherSummary, isAssistantAccountCurrent, VISUAL_ASSET_BY_ID };\n  return;\n" + initialization,
);
vm.runInContext(source, context);

const renderer = context.window.__assistantCardTest;
const weatherPanelPayload = {
  city: "Paris",
  country: "France",
  temperature: 7,
  feelsLike: 5,
  humidity: 96,
  windSpeed: 2.1,
  highTemp: 99,
  lowTemp: -99,
  timezoneOffset: 3600,
  localDate: "2026-12-08",
  dailyForecast: [{
    date: "2026-12-08",
    highTemp: 13,
    lowTemp: 4,
    coverage: "partial",
  }],
  todayGlance: [],
};
renderer.renderWeatherPanel(weatherPanelPayload, { city: "paris", display: "paris", country: "" });
assert.equal(elements.get("#weather-panel-high-low").textContent, "13°C / 4°C");
assert.equal(elements.get("#weather-panel-high-low-label").textContent, "Available forecast range");
assert.equal(elements.get("#weather-panel-city").textContent, "Paris");
weatherPanelPayload.dailyForecast = [{ date: "2026-12-07", highTemp: 13, lowTemp: 4, coverage: "complete" }];
renderer.renderWeatherPanel(weatherPanelPayload, { city: "paris", display: "paris", country: "" });
assert.equal(elements.get("#weather-panel-high-low").textContent, "--°C / --°C");
assert.equal(elements.get("#weather-panel-high-low-label").textContent, "Forecast range unavailable");
console.log("[PASS] Assistant current observations are not shown as daily extrema; only the matching local-date forecast range is rendered");
const card = (category, overrides = {}) => ({
  category,
  title: category === "clothing" ? "Warm jacket" : "Useful guidance",
  description: "A practical recommendation for the selected weather.",
  icon: { clothing: "shirt", rain: "umbrella", outdoor: "trees" }[category],
  location: { city: "Klaipėda", country: "Lithuania", display: "Klaipėda, Lithuania" },
  date_context: { type: "forecast", date: "2026-12-06", label: "tomorrow" },
  ...overrides,
});

function assistantWithCards(cards, mode = "current", expectedLocation = "Klaipėda, Lithuania") {
  return renderer.createMessage(
    "assistant",
    "Here is the advice.",
    "2026-12-05 20:00:00",
    cards,
    mode,
    expectedLocation,
  );
}

const forecastSummary = (overrides = {}) => ({
  type: "forecast",
  location: { city: "Klaipėda", country: "Lithuania", display: "Klaipėda, Lithuania" },
  records: [
    {
      date: "2026-12-06",
      coverage: "partial",
      measurements: [
        { type: "temperature", label: "Representative temperature", value: 0, unit: "°C", icon: "thermometer" },
        { type: "temperature_low", label: "Low", value: -2, unit: "°C", icon: "thermometer" },
        { type: "temperature_high", label: "High", value: 2, unit: "°C", icon: "thermometer" },
        { type: "condition", label: "Condition", value: "light snow", unit: "", icon: "cloud-snow" },
        { type: "precipitation_probability", label: "Precipitation chance", value: 35, unit: "%", icon: "droplets" },
      ],
    },
  ],
  ...overrides,
});

let message = assistantWithCards([
  card("clothing", {
    reason: "Cold sensitivity was considered.",
    items: [{ category: "outerwear", label: "a warm jacket", visual_id: "warm_jacket" }],
  }),
]);
let cardSection = findByClass(message, "assistant-recommendation-cards");
assert.ok(cardSection, "A valid immediate recommendation card is rendered");
assert.match(cardSection.textContent, /Warm jacket/);
assert.doesNotMatch(cardSection.textContent, /a warm jacket/);
assert.match(cardSection.textContent, /Klaipėda, Lithuania · Forecast · 6 Dec 2026/);
assert.equal(findByClass(cardSection, "assistant-recommendation-heading").textContent, "Recommended for you");
assert.equal(findAllByClass(cardSection, "assistant-recommendation-item-card").length, 1);
const messageContent = findByClass(message, "message-content-wrapper");
assert.deepEqual(
  messageContent.children.map((child) => child.className || child.tagName),
  ["message-bubble", "assistant-recommendation-cards", "message-time"],
  "Cards appear after the assistant text and before its timestamp",
);
console.log("[PASS] Immediate cards include supported clothing details and follow the assistant text");

const fourItems = [
  { category: "outerwear", label: "a heavy coat", visual_id: "heavy_coat" },
  { category: "layers", label: "thermal layers", visual_id: "thermal_layers" },
  { category: "lower_body", label: "comfortable trousers", visual_id: "comfortable_trousers" },
  { category: "footwear", label: "closed shoes", visual_id: "closed_shoes" },
];
message = assistantWithCards([card("clothing", { items: fourItems })]);
cardSection = findByClass(message, "assistant-recommendation-cards");
const fourItemList = findByClass(cardSection, "assistant-recommendation-items");
assert.match(fourItemList.className, /items-count-4/);
assert.deepEqual(
  findAllByClass(fourItemList, "assistant-recommendation-item-card").map((item) => item.children[1].textContent),
  ["Heavy coat", "Thermal layers", "Comfortable trousers", "Closed shoes"],
);
console.log("[PASS] Four clothing items use concise display labels and a dedicated balanced layout class");

message = assistantWithCards([card("clothing"), card("rain"), card("outdoor")]);
cardSection = findByClass(message, "assistant-recommendation-cards");
assert.equal(findAllByClass(cardSection, "assistant-recommendation-group").length, 3);
assert.deepEqual(
  findAllByTag(cardSection, "i").map((icon) => icon.attributes["data-lucide"]),
  ["shirt", "umbrella", "trees"],
);
assert.equal(findAllByClass(cardSection, "assistant-recommendation-heading").length, 1);
assert.equal(findAllByClass(cardSection, "assistant-recommendation-context").length, 1);
console.log("[PASS] Multiple supported cards render with one heading and fixed category icons");

const maliciousText = "<img src=x onerror=alert(1)>";
message = assistantWithCards([
  card("clothing", {
    title: maliciousText,
    description: "<script>unsafe()</script>",
    reason: maliciousText,
    items: [{ category: "layers", label: maliciousText, visual_id: "thermal_layers" }],
  }),
]);
cardSection = findByClass(message, "assistant-recommendation-cards");
assert.equal(findAllByTag(message, "img").length, 1);
assert.equal(findAllByClass(message, "script").length, 0);
assert.match(cardSection.textContent, /<img src=x onerror=alert\(1\)>/);
console.log("[PASS] HTML-like recommendation text is rendered as text, not markup");

message = assistantWithCards([
  card("clothing", { category: "medical" }),
  card("rain", { icon: "cloud-rain" }),
  card("outdoor", { description: "" }),
]);
assert.equal(findByClass(message, "assistant-recommendation-cards"), null);
assert.equal(findByClass(message, "message-bubble").textContent, "Here is the advice.");
console.log("[PASS] Malformed and unsupported cards are omitted without losing assistant text");

message = assistantWithCards([
  card("rain", { date_context: { type: "forecast", date: "2026-02-30" } }),
]);
assert.equal(findByClass(message, "assistant-recommendation-cards"), null);
console.log("[PASS] Invalid calendar dates are rejected before card rendering");

message = assistantWithCards([card("clothing")]);
cardSection = findByClass(message, "assistant-recommendation-cards");
assert.equal(findByClass(cardSection, "assistant-recommendation-reason"), null);
assert.equal(findByClass(cardSection, "assistant-recommendation-items"), null);
assert.equal(findAllByClass(cardSection, "assistant-recommendation-group").length, 1);
assert.match(findByClass(cardSection, "assistant-recommendation-summary").textContent, /Warm jacket/);
console.log("[PASS] Cards with missing optional reason and items remain valid");

const visualItem = {
  category: "outerwear",
  label: "a warm jacket",
  visual_id: "warm_jacket",
};
const safeVisualCards = renderer.validateRecommendationCards(
  [card("clothing", { items: [visualItem] })],
  "Klaipėda, Lithuania",
);
assert.equal(safeVisualCards[0].items[0].visual_id, "warm_jacket");
assert.equal(renderer.VISUAL_ASSET_BY_ID.warm_jacket.src, "assets/images/recommendations/outerwear/warm_jacket.webp");
message = assistantWithCards([card("clothing", { items: [visualItem] })]);
const visualImage = findAllByTag(message, "img")[0];
assert.ok(visualImage);
assert.equal(visualImage.src, renderer.VISUAL_ASSET_BY_ID.warm_jacket.src);
assert.equal(visualImage.alt, "");
assert.equal(visualImage.attributes["aria-hidden"], "true");
assert.equal(visualImage.loading, "lazy");
const visualWrap = findByClass(message, "assistant-recommendation-item-visual");
assert.equal(visualImage.hidden, true, "The Lucide fallback stays visible until a local image loads");
visualImage.onerror();
assert.equal(visualImage.hidden, true);
assert.doesNotMatch(visualWrap.className, /has-image/);
assert.equal(findByClass(message, "assistant-recommendation-item-visual-icon").attributes["data-lucide"], "shirt");
message = assistantWithCards([card("clothing", { items: [visualItem] })]);
const loadedImage = findAllByTag(message, "img")[0];
loadedImage.onload();
assert.equal(loadedImage.hidden, false);
assert.match(findByClass(message, "assistant-recommendation-item-visual").className, /has-image/);
console.log("[PASS] Rule-selected visual IDs use fixed local assets and fall back to Lucide on image failure");

const unsupportedVisual = renderer.validateRecommendationCards(
  [card("clothing", { items: [{ ...visualItem, visual_id: "../../private/photo.webp" }] })],
  "Klaipėda, Lithuania",
);
assert.equal(unsupportedVisual.length, 1);
assert.equal(unsupportedVisual[0].items[0].label, "a warm jacket");
assert.equal(Object.hasOwn(unsupportedVisual[0].items[0], "visual_id"), false);
message = assistantWithCards([card("clothing", { items: unsupportedVisual[0].items })]);
assert.equal(findAllByTag(message, "img").length, 0);
assert.ok(findByClass(message, "assistant-recommendation-item-visual-icon"));
console.log("[PASS] Unsupported visual identifiers retain text and use the existing fixed icon");

message = assistantWithCards([card("rain", {
  items: [{ category: "accessory", label: "an umbrella", visual_id: "umbrella" }],
})]);
assert.ok(findAllByTag(message, "img").some((image) => image.src.endsWith("accessories/umbrella.webp")));
assert.match(findByClass(message, "assistant-recommendation-items").className, /items-rain/);
console.log("[PASS] Rain accessories support the same fixed local-image map and compact grouping");

message = renderer.createMessage(
  "assistant",
  "Tomorrow looks cold, so dress warmly.",
  "2026-12-05 20:00:00",
  null,
  "current",
  "Klaipėda, Lithuania",
  forecastSummary(),
);
const summaryInBubble = findByClass(message, "assistant-weather-summary");
assert.ok(summaryInBubble, "A validated forecast summary is rendered inside the assistant bubble");
assert.equal(
  findByClass(summaryInBubble, "assistant-weather-summary-context").textContent,
  "Klaipėda, Lithuania · Forecast",
);
assert.equal(
  findByClass(summaryInBubble, "assistant-weather-summary-date").textContent,
  "6 Dec 2026",
);
assert.match(summaryInBubble.textContent, /-2 °C/);
assert.match(summaryInBubble.textContent, /35 %/);
assert.match(summaryInBubble.textContent, /Light snow/);
assert.match(summaryInBubble.textContent, /Partial forecast: values describe available intervals only\./);
assert.match(summaryInBubble.textContent, /Representative temperature/);
assert.deepEqual(
  findAllByTag(summaryInBubble, "i").map((icon) => icon.attributes["data-lucide"]),
  ["thermometer", "thermometer", "thermometer", "cloud-snow", "droplets"],
);
assert.equal(findByClass(message, "message-bubble").textContent.startsWith("Tomorrow looks cold"), true);
console.log("[PASS] Forecast summaries show date-matched measurements with fixed icons inside the text bubble");

const evaluatedClothingSummary = forecastSummary({
  records: [{
    date: "2026-12-06",
    measurements: [
      { type: "temperature", label: "Temperature", value: 0, unit: "°C", icon: "thermometer" },
      { type: "condition", label: "Condition", value: "Clouds", unit: "", icon: "cloud" },
    ],
  }],
});
const clothingSummaryMessage = renderer.createMessage(
  "assistant",
  "I used the selected day's forecast.",
  "2026-12-05 20:00:00",
  null,
  "current",
  "Klaipėda, Lithuania",
  evaluatedClothingSummary,
);
const clothingSummaryBubble = findByClass(clothingSummaryMessage, "assistant-weather-summary");
assert.match(clothingSummaryBubble.textContent, /Representative temperature0 °C/);
assert.match(clothingSummaryBubble.textContent, /ConditionClouds/);
assert.match(clothingSummaryBubble.textContent, /Forecast coverage was not recorded/);
assert.match(findByClass(clothingSummaryBubble, "assistant-weather-summary-date").textContent, /6 Dec 2026/);
console.log("[PASS] Date-specific clothing evidence renders its exact zero-valued forecast temperature");

const currentCard = card("clothing", {
  date_context: { type: "current_observation", date: "2026-12-06", label: "today" },
});
const forecastRainCard = card("rain", {
  date_context: { type: "forecast", date: "2026-12-06", label: "today" },
});
message = assistantWithCards([currentCard, forecastRainCard]);
cardSection = findByClass(message, "assistant-recommendation-cards");
assert.equal(findAllByClass(cardSection, "assistant-recommendation-context").length, 2);
assert.match(cardSection.textContent, /Current observations · 6 Dec 2026/);
assert.match(cardSection.textContent, /Forecast · 6 Dec 2026/);
console.log("[PASS] Same-date current and forecast cards remain separately labeled");

message = renderer.createMessage(
  "assistant",
  "Current readings are available.",
  "2026-12-05 20:00:00",
  null,
  "current",
  "Klaipėda, Lithuania",
  forecastSummary({ records: [{ date: "2026-12-06", measurements: [{ type: "temperature_high", label: "High", value: 2, unit: "K", icon: "sun" }] }] }),
);
assert.equal(findByClass(message, "assistant-weather-summary"), null);
assert.equal(findByClass(message, "message-bubble").textContent, "Current readings are available.");
console.log("[PASS] Malformed summary fields are omitted without affecting the assistant reply");

const hostileDisplay = "<img src=x onerror=alert(1)>";
message = renderer.createMessage(
  "assistant",
  "Weather details are available.",
  "2026-12-05 20:00:00",
  null,
  "current",
  hostileDisplay,
  forecastSummary({
    location: { city: hostileDisplay, display: hostileDisplay },
  }),
);
const safeSummary = findByClass(message, "assistant-weather-summary");
assert.ok(safeSummary);
assert.equal(findAllByTag(safeSummary, "img").length, 0);
assert.match(findByClass(safeSummary, "assistant-weather-summary-context").textContent, /<img src=x/);
console.log("[PASS] Untrusted summary text uses textContent and cannot create markup");

message = assistantWithCards([card("clothing")], "current", "Paris, France");
assert.equal(findByClass(message, "assistant-recommendation-cards"), null);
message = assistantWithCards(null);
assert.equal(findByClass(message, "assistant-recommendation-cards"), null);
message = assistantWithCards([]);
assert.equal(findByClass(message, "assistant-recommendation-cards"), null);
console.log("[PASS] Location-mismatched, missing, and empty card sets render as text-only replies");

const historyList = document.querySelector("#assistant-messages-list");
historyList.dataset.historyRendered = "false";
renderer.renderHistory(
  [
    {
      id: 1,
      user_prompt: "What should I wear?",
      assistant_response: "A saved recommendation.",
      created_at: "2026-12-05 20:00:00",
      weather_context: {
        location: "Klaipėda, Lithuania",
        recommendation_cards: [card("clothing")],
        weather_summary: forecastSummary(),
      },
    },
    {
      id: 2,
      user_prompt: "Thanks.",
      assistant_response: "You're welcome.",
      created_at: "2026-12-05 20:01:00",
      weather_context: { location: "Klaipėda, Lithuania" },
    },
    {
      id: 3,
      user_prompt: "An older text-only exchange",
      assistant_response: "Stored text remains supported.",
      created_at: "2026-12-05 20:02:00",
      weather_context: null,
    },
  ],
  "2026-12-05 20:00:00",
);
const historicalMessages = findAllByClass(historyList, "role-assistant");
const historicalCard = findByClass(historicalMessages[0], "assistant-recommendation-cards");
const historicalSummary = findByClass(historicalMessages[0], "assistant-weather-summary");
assert.ok(historicalCard, "Stored card snapshot is restored from weather_context");
assert.ok(historicalSummary, "Stored structured weather summary is restored from weather_context");
assert.match(historicalCard.textContent, /A practical recommendation for the selected weather\./);
assert.match(historicalCard.textContent, /6 Dec 2026/);
assert.doesNotMatch(historicalCard.textContent, /tomorrow/);
assert.equal(findByClass(historicalMessages[1], "assistant-recommendation-cards"), null);
assert.equal(findByClass(historicalMessages[2], "assistant-recommendation-cards"), null);
assert.equal(findByClass(historicalMessages[2], "assistant-weather-summary"), null);
assert.equal(fetchCount, 0, "Rendering live or historical cards must not make API requests");
console.log("[PASS] History restores saved cards with absolute dates and keeps old text-only messages compatible");

const historyLocationMismatch = assistantWithCards(
  [card("rain")],
  "history",
  "Paris, France",
);
assert.equal(findByClass(historyLocationMismatch, "assistant-recommendation-cards"), null);
assert.equal(fetchCount, 0);
console.log("[PASS] Mismatched historical location metadata is rejected without fetching data");

// A response already in flight stays attached to its own resolved location,
// even if the user's active selection changes before rendering completes.
let activeLocation = "Klaipėda, Lithuania";
const pendingResponse = Promise.resolve({
  reply: "For Klaipėda, a warm layer may help.",
  location: "Klaipėda, Lithuania",
  recommendation_cards: [card("clothing")],
});
activeLocation = "Paris, France";
pendingResponse.then((response) => {
  const pendingMessage = renderer.createMessage(
    "assistant",
    response.reply,
    "2026-12-05 20:00:00",
    response.recommendation_cards,
    "current",
    response.location,
  );
  const pendingCards = findByClass(pendingMessage, "assistant-recommendation-cards");
  assert.ok(pendingCards);
  assert.match(pendingCards.textContent, /Klaipėda, Lithuania/);
  assert.equal(activeLocation, "Paris, France");
  assert.equal(fetchCount, 0);
  console.log("[PASS] A pending response retains its original location snapshot after location change");

assert.equal(renderer.isAssistantAccountCurrent("11"), true);
accountMarker = "22";
assert.equal(renderer.isAssistantAccountCurrent("11"), false);
contextUser = { id: 22 };
assert.equal(renderer.isAssistantAccountCurrent("22"), true);
console.log("[PASS] Assistant history and chat responses can be discarded after an account switch");
});

const sendMessageStart = source.indexOf("async function sendMessage(");
const sendMessageEnd = source.indexOf("function initializeMessageComposer", sendMessageStart);
assert.ok(sendMessageStart >= 0 && sendMessageEnd > sendMessageStart);
assert.match(source.slice(sendMessageStart, sendMessageEnd), /payload\.recommendation_cards/);
assert.match(source.slice(sendMessageStart, sendMessageEnd), /payload\.weather_summary/);
console.log("[PASS] The existing sendMessage response path supplies optional cards to the message renderer");

assert.match(fs.readFileSync("style/assistant/assistant-chat.css", "utf8"), /@media \(max-width: 640px\)[\s\S]*?\.assistant-recommendation-groups/);
console.log("[PASS] Card layout includes a narrow-screen responsive rule");
const assistantCss = fs.readFileSync("style/assistant/assistant-chat.css", "utf8");
assert.match(assistantCss, /\.assistant-recommendation-items\s*\{[^}]*repeat\(3, minmax\(0, 1fr\)\)/);
assert.match(assistantCss, /\.assistant-recommendation-item-image\s*\{[^}]*object-fit:\s*contain/);
assert.match(assistantCss, /\.assistant-recommendation-item-image\s*\{[^}]*width:\s*68px/);
assert.match(assistantCss, /\.assistant-recommendation-items-count-4\s*\{[^}]*repeat\(2, minmax\(0, 1fr\)\)/);
assert.match(assistantCss, /@media \(max-width: 640px\)[\s\S]*?\.assistant-recommendation-items\s*\{[^}]*repeat\(2, minmax\(0, 1fr\)\)/);
assert.match(assistantCss, /@media \(max-width: 380px\)[\s\S]*?\.assistant-recommendation-items\s*\{[^}]*minmax\(0, 1fr\)/);
assert.match(assistantCss, /@media \(max-width: 640px\)[\s\S]*?\.assistant-recommendation-item-card\s*\{[^}]*flex-direction:\s*column/);
assert.match(assistantCss, /\.assistant-recommendation-item-card span\s*\{[^}]*word-break:\s*normal/);
assert.match(assistantCss, /\.assistant-recommendation-group-with-items\s*\{[^}]*container-type:\s*inline-size/);
assert.match(assistantCss, /@container \(max-width:\s*560px\)[\s\S]*?\.assistant-recommendation-items\s*\{[^}]*repeat\(2, minmax\(0, 1fr\)\)[\s\S]*?\.assistant-recommendation-item-card\s*\{[^}]*flex-direction:\s*column/);
assert.match(assistantCss, /@container \(max-width:\s*340px\)[\s\S]*?\.assistant-recommendation-items\s*\{[^}]*minmax\(0, 1fr\)/);
assert.doesNotMatch(assistantCss, /\.assistant-recommendation-group:not\(\.assistant-recommendation-group-with-items\)[\s\S]*?max-width:\s*320px/);
assert.match(assistantCss, /\.assistant-recommendation-groups\s*\{[^}]*minmax\(min\(100%,\s*300px\),\s*1fr\)/);
assert.match(assistantCss, /\.assistant-recommendation-groups\s*\{[^}]*min-width:\s*0/);
assert.match(assistantCss, /\.assistant-recommendation-group\s*\{[^}]*min-width:\s*0/);
assert.match(assistantCss, /\.assistant-recommendation-group-with-items\s*\{[^}]*grid-column:\s*1\s*\/\s*-1/);
assert.match(assistantCss, /@media \(max-width:\s*640px\)[\s\S]*?\.assistant-recommendation-groups\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)/);
const assistantResponsiveCss = fs.readFileSync("style/assistant/assistant-responsive.css", "utf8");
assert.match(assistantResponsiveCss, /@media \(max-width: 640px\)[\s\S]*?\.assistant-shell \.app-sidebar[\s\S]*?\.sidebar-nav[\s\S]*?overflow-x:\s*auto/);
assert.match(assistantResponsiveCss, /@media \(max-width: 640px\)[\s\S]*?\.assistant-weather-panel[\s\S]*?grid-template-columns:\s*repeat\(2/);
assert.match(assistantResponsiveCss, /@media \(max-width: 380px\)[\s\S]*?\.assistant-weather-panel[\s\S]*?grid-template-columns:\s*(?:1fr|minmax\(0, 1fr\))/);
assert.match(assistantResponsiveCss, /@media \(max-width: 640px\)[\s\S]*?\.assistant-chat-main\s*\{[^}]*min-height:\s*0/);
console.log("[PASS] Cards, sidebar navigation, weather panel, and message input have responsive layouts");
