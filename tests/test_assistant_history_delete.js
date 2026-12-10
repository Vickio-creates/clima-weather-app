const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

let focusedElement = null;

class MockElement {
  constructor(tagName) {
    this.tagName = tagName;
    this.className = "";
    this.attributes = {};
    this.children = [];
    this.dataset = {};
    this.style = {};
    this.hidden = false;
    this.disabled = false;
    this.value = "";
    this.open = false;
    this.parentNode = null;
    this.listeners = new Map();
    this._text = "";
  }

  set textContent(value) {
    this._text = String(value);
    this.children = [];
  }

  get textContent() {
    return this._text + this.children.map((child) => child.textContent).join("");
  }

  setAttribute(name, value) { this.attributes[name] = String(value); }
  addEventListener(name, callback) { this.listeners.set(name, callback); }
  focus() { focusedElement = this; }
  showModal() { this.open = true; }
  close() {
    if (!this.open) return;
    this.open = false;
    this.dispatch("close");
  }

  dispatch(name) {
    const callback = this.listeners.get(name);
    if (!callback) return undefined;
    if (name !== "cancel") return callback({ preventDefault() {} });

    let prevented = false;
    const result = callback({ preventDefault() { prevented = true; } });
    if (!prevented) this.close();
    return result;
  }

  remove() {
    if (this.parentNode) {
      this.parentNode.children = this.parentNode.children.filter((child) => child !== this);
    }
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

  querySelector(selector) {
    if (selector === "time.message-time") return findByClass(this, "message-time");
    if (selector === ".assistant-message") return findByClass(this, "assistant-message");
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

const elements = new Map();
for (const selector of [
  "#assistant-messages-list",
  "#assistant-welcome-card",
  "#assistant-messages-container",
  "#assistant-conversation-started",
  "#assistant-clear-btn",
  "#assistant-clear-dialog",
  "#assistant-clear-cancel",
  "#assistant-clear-confirm",
  "#assistant-clear-dialog-error",
  "#assistant-message-input",
  "#assistant-send-btn",
  "#weather-panel-temp",
]) {
  elements.set(selector, new MockElement("div"));
}
elements.get("#weather-panel-temp").textContent = "7°C";

const sessionValues = new Map([[
  "climaActiveLocation",
  JSON.stringify({ city: "Paris", country: "France" }),
]]);
const localValues = new Map([["climaAccountStateUserId", "11"]]);
let nativeConfirmCount = 0;
let fetchImplementation = async () => { throw new Error("Unexpected request"); };

const document = {
  readyState: "loading",
  addEventListener() {},
  querySelector(selector) { return elements.get(selector) || null; },
  querySelectorAll() { return []; },
  createElement(tagName) { return new MockElement(tagName); },
  createDocumentFragment() {
    const fragment = new MockElement("#fragment");
    fragment.isFragment = true;
    return fragment;
  },
};

const context = {
  document,
  window: {
    getClimaUser() { return { id: 11 }; },
    confirm() { nativeConfirmCount += 1; return true; },
    localStorage: { getItem(key) { return localValues.get(key) ?? null; } },
    sessionStorage: {
      getItem(key) { return sessionValues.get(key) ?? null; },
      removeItem(key) { sessionValues.delete(key); },
    },
    ClimaLocation: { resolve() { return { status: "none", kind: "none", key: "none" }; } },
  },
  fetch(...args) { return fetchImplementation(...args); },
  console,
  Intl,
  Date,
  Set,
  Object,
  Array,
  AbortController,
};
vm.createContext(context);

let source = fs.readFileSync("scripts/assistant.js", "utf8");
const initialization = "  initializeMessageComposer();";
assert.ok(source.includes(initialization));
source = source.replace(
  initialization,
  "  window.__historyDeleteTest = { initializeMessageComposer, clearConversationHistory, fetchConversationHistory, renderHistory, sendMessage, updateComposerDisabledState, setHistoryLoaded(value) { historyLoaded = value; updateComposerDisabledState(); }, setRecordIds(ids) { historyRecordIds = new Set(ids); updateComposerDisabledState(); }, getRecordIds() { return [...historyRecordIds]; } };\n  return;\n" + initialization,
);
vm.runInContext(source, context);

const controller = context.window.__historyDeleteTest;
const historyList = elements.get("#assistant-messages-list");
const welcomeCard = elements.get("#assistant-welcome-card");
const clearButton = elements.get("#assistant-clear-btn");
const dialog = elements.get("#assistant-clear-dialog");
const cancelButton = elements.get("#assistant-clear-cancel");
const confirmButton = elements.get("#assistant-clear-confirm");
const clearError = elements.get("#assistant-clear-dialog-error");
const messagesContainer = elements.get("#assistant-messages-container");
const conversationStarted = elements.get("#assistant-conversation-started");
const messageInput = elements.get("#assistant-message-input");
const sendButton = elements.get("#assistant-send-btn");

function seedConversation() {
  const message = new MockElement("div");
  message.className = "assistant-message role-assistant";
  message.appendChild(new MockElement("div")).className = "assistant-recommendation-cards";
  historyList.replaceChildren(message);
  historyList.dataset.historyRendered = "true";
  welcomeCard.hidden = true;
  welcomeCard.style.display = "none";
  conversationStarted.textContent = "History from 9 Dec 2026";
  controller.setRecordIds([41]);
  return message;
}

function response(status, payload) {
  return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

function expectOpenModal() {
  assert.equal(dialog.open, true);
  assert.equal(focusedElement, cancelButton, "The safe Cancel action receives initial focus");
}

async function run() {
  controller.setHistoryLoaded(true);
  controller.initializeMessageComposer();

  const canceledMessage = seedConversation();
  let requestCount = 0;
  fetchImplementation = async () => { requestCount++; return response(200, { success: true, deleted_count: 1 }); };
  clearButton.dispatch("click");
  expectOpenModal();
  assert.equal(requestCount, 0, "Opening the modal must not send DELETE");
  cancelButton.dispatch("click");
  assert.equal(dialog.open, false);
  assert.equal(focusedElement, clearButton, "Cancel returns focus to the trigger");
  assert.equal(requestCount, 0);
  assert.equal(historyList.children[0], canceledMessage);
  console.log("[PASS] Custom modal opens; Cancel closes it without deleting and restores focus");

  seedConversation();
  clearButton.dispatch("click");
  expectOpenModal();
  dialog.dispatch("cancel");
  assert.equal(dialog.open, false, "Escape closes the native modal dialog before deletion");
  assert.equal(focusedElement, clearButton);
  assert.equal(requestCount, 0);
  assert.equal(historyList.children.length, 1);
  console.log("[PASS] Escape dismisses the modal without deleting conversation data");

  controller.setRecordIds([]);
  assert.equal(clearButton.disabled, true, "The clear trigger is disabled when history is empty");
  clearButton.dispatch("click");
  assert.equal(dialog.open, false);
  assert.equal(requestCount, 0);
  console.log("[PASS] Empty conversation history does not open a confirmation or send a request");

  const savedLocation = sessionValues.get("climaActiveLocation");
  const savedWeather = elements.get("#weather-panel-temp").textContent;
  const deletedMessage = seedConversation();
  let deleteRequest;
  let resolveDelete;
  fetchImplementation = async (url, options) => {
    requestCount++;
    deleteRequest = { url, options };
    return new Promise((resolve) => { resolveDelete = resolve; });
  };
  clearButton.dispatch("click");
  expectOpenModal();
  const deletion = confirmButton.dispatch("click");
  assert.equal(deleteRequest.url, "backend/assistant/history.php");
  assert.equal(deleteRequest.options.method, "DELETE");
  assert.equal(deleteRequest.options.credentials, "include");
  assert.equal(deleteRequest.options.body, undefined, "The secure request remains bodyless");
  assert.equal(deleteRequest.options.headers["Content-Type"], undefined);
  assert.equal(confirmButton.textContent, "Clearing...");
  assert.equal(confirmButton.disabled, true);
  assert.equal(cancelButton.disabled, true);
  await confirmButton.dispatch("click");
  assert.equal(requestCount, 1, "A second confirmation cannot start another deletion request");

  resolveDelete(response(200, { success: true, deleted_count: 1 }));
  await deletion;
  assert.equal(dialog.open, false, "The modal closes after confirmed deletion succeeds");
  assert.equal(historyList.children.length, 0, "Messages and recommendation cards are removed");
  assert.equal(historyList.dataset.historyRendered, "true");
  assert.equal(welcomeCard.hidden, false, "The existing welcome state is restored");
  assert.equal(conversationStarted.textContent, "");
  assert.deepEqual(Array.from(controller.getRecordIds()), []);
  assert.equal(sessionValues.get("climaActiveLocation"), savedLocation, "Active location is preserved");
  assert.equal(elements.get("#weather-panel-temp").textContent, savedWeather, "Weather panel is preserved");
  assert.equal(messageInput.disabled, false, "A new conversation can be started");
  assert.equal(sendButton.disabled, false);
  assert.equal(focusedElement, messageInput, "Focus moves to the composer when the emptied trigger becomes disabled");
  assert.notEqual(deletedMessage, historyList.children[0]);
  console.log("[PASS] Explicit confirmation deletes once, restores the welcome state, and preserves location/weather");

  const retainedMessage = seedConversation();
  fetchImplementation = async () => response(500, { success: false, error: "private server detail" });
  clearButton.dispatch("click");
  expectOpenModal();
  await confirmButton.dispatch("click");
  assert.equal(dialog.open, true, "A failed deletion leaves the modal open for retry or cancellation");
  assert.equal(historyList.children[0], retainedMessage, "Failure preserves messages and cards");
  assert.deepEqual(Array.from(controller.getRecordIds()), [41]);
  assert.equal(clearError.hidden, false);
  assert.match(clearError.textContent, /We couldn't clear your conversation/);
  assert.doesNotMatch(clearError.textContent, /private server detail/);
  assert.equal(confirmButton.textContent, "Clear conversation", "Retry is available after failure");
  cancelButton.dispatch("click");
  assert.equal(dialog.open, false);
  console.log("[PASS] Failed deletion preserves history, gives a safe error, and allows retry or Cancel");

  seedConversation();
  let resolveOldHistory;
  fetchImplementation = (url, options) => {
    if (options.method === "GET") {
      return new Promise((resolve) => { resolveOldHistory = resolve; });
    }
    return Promise.resolve(response(200, { success: true, deleted_count: 1 }));
  };
  const oldHistoryRequest = controller.fetchConversationHistory();
  clearButton.dispatch("click");
  await confirmButton.dispatch("click");
  resolveOldHistory(response(200, {
    success: true,
    messages: [{
      id: 41,
      user_prompt: "Old question",
      assistant_response: "Old answer",
      created_at: "2026-12-09 10:00:00",
      weather_context: null,
    }],
    conversation_started: "2026-12-09 10:00:00",
  }));
  assert.equal(await oldHistoryRequest, null, "A pre-deletion history result is invalidated");
  assert.equal(historyList.children.length, 0, "A stale history response cannot restore deleted messages");
  console.log("[PASS] Stale history responses cannot restore a conversation after deletion");

  fetchImplementation = async (url, options) => {
    assert.equal(url, "backend/assistant/chat.php");
    assert.equal(options.method, "POST");
    return response(200, {
      success: true,
      id: 52,
      reply: "What would you like to know?",
      intent: "general",
      location: "",
      timestamp: "2026-12-09 12:00:00",
    });
  };
  await controller.sendMessage("A new question");
  assert.equal(historyList.children.length, 2, "A new exchange works after clearing");
  assert.ok(findByClass(historyList, "assistant-message"));
  assert.equal(nativeConfirmCount, 0, "The implementation no longer calls window.confirm");
  console.log("[PASS] A new conversation can begin and the native browser confirmation is unused");

  const html = fs.readFileSync("assistant-chat.html", "utf8");
  const css = fs.readFileSync("style/assistant/assistant-chat.css", "utf8");
  assert.match(html, /<dialog[^>]*id="assistant-clear-dialog"[^>]*aria-modal="true"/s);
  assert.match(html, /Clear conversation\?/);
  assert.match(html, /Are you sure you want to delete your Weather Assistant conversation history\? This action cannot be undone\./);
  assert.match(css, /\.assistant-confirm-dialog::backdrop[\s\S]*?backdrop-filter:\s*blur\(4px\)/);
  assert.match(css, /\.assistant-confirm-dialog button:focus-visible/);
  assert.match(css, /@media \(max-width: 380px\)[\s\S]*?\.assistant-confirm-dialog/);
  console.log("[PASS] Dialog semantics, exact copy, focus styling, backdrop blur, and narrow-screen CSS are present");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
