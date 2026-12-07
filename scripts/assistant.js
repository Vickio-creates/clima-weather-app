/**
 * Clima Weather Assistant — Conversation Controller
 * =============================================
 * Displays the signed-in user's saved conversation, loads live weather into
 * the side panel, and submits questions through the existing assistant endpoint.
 */
(() => {
  const PENDING_ASSISTANT_QUESTION_KEY = "climaPendingAssistantQuestion";
  const PENDING_ASSISTANT_QUESTION_MAX_AGE_MS = 5 * 60 * 1000;
  const historyList = document.querySelector("#assistant-messages-list");
  const welcomeCard = document.querySelector("#assistant-welcome-card");
  const messagesContainer = document.querySelector("#assistant-messages-container");
  const conversationStarted = document.querySelector(
    "#assistant-conversation-started",
  );
  const messageForm = document.querySelector("#assistant-input-form");
  const messageInput = document.querySelector("#assistant-message-input");
  const sendButton = document.querySelector("#assistant-send-btn");
  const typingIndicator = document.querySelector("#assistant-typing-indicator");
  const weatherPanel = document.querySelector(".assistant-weather-panel");
  const weatherPanelTip = document.querySelector("#weather-panel-tip");
  const weatherPanelCity = document.querySelector("#weather-panel-city");
  const weatherPanelCountry = document.querySelector("#weather-panel-country");
  const weatherPanelTemperature = document.querySelector("#weather-panel-temp");
  const weatherPanelCondition = document.querySelector("#weather-panel-condition");
  const weatherPanelFeelsLike = document.querySelector("#weather-panel-feels-like");
  const weatherPanelHumidity = document.querySelector("#weather-panel-humidity");
  const weatherPanelWind = document.querySelector("#weather-panel-wind");
  const weatherPanelHighLow = document.querySelector("#weather-panel-high-low");
  const weatherPanelSunrise = document.querySelector("#weather-panel-sunrise");
  const weatherPanelSunset = document.querySelector("#weather-panel-sunset");
  const weatherPanelGlanceTemperatures = {
    morning: document.querySelector("#weather-panel-morning-temp"),
    afternoon: document.querySelector("#weather-panel-afternoon-temp"),
    evening: document.querySelector("#weather-panel-evening-temp"),
    night: document.querySelector("#weather-panel-night-temp"),
  };
  const WEATHER_PERIODS = ["morning", "afternoon", "evening", "night"];
  const WEATHER_ICON_NAMES = new Set([
    "cloud-lightning",
    "cloud-drizzle",
    "cloud-rain",
    "cloud-snow",
    "wind",
    "droplets",
    "cloud-fog",
    "cloud",
    "sun",
    "circle-help",
  ]);
  const suggestionButtons = Array.from(
    document.querySelectorAll(".assistant-suggestion-pill"),
  );

  let historyLoaded = false;
  // The transfer is consumed before any asynchronous initialization begins.
  let pendingTransferredQuestion = consumePendingAssistantQuestion();
  let isSending = false;
  let isRedirecting = false;
  let sendingBlockedUntilRefresh = false;
  let assistantNotice = null;
  let historyRecordIds = new Set();
  let historySnapshotAvailable = false;
  let weatherRequestId = 0;
  let weatherAbortController = null;
  let weatherTipRequestId = 0;
  let weatherTipAbortController = null;
  let weatherTipRequest = null;
  let weatherTipTimeout = null;
  let lastWeatherLocationKey = null;
  let weatherPanelRequest = {
    key: null,
    pending: false,
    result: null,
    promise: Promise.resolve({ available: false, key: null }),
  };
  const weatherReadinessWaiters = new Set();
  const WEATHER_READINESS_WAIT_MS = 22000;
  const WEATHER_FRESHNESS_MS = 10 * 60 * 1000;
  const WEATHER_RETRY_COOLDOWN_MS = 60 * 1000;
  const WEATHER_TIP_TIMEOUT_MS = 12 * 1000;

  // The controller is only relevant on the assistant page, and the dataset
  // guard prevents duplicate requests if this script is included more than once.
  if (!historyList || !welcomeCard) return;
  if (historyList.dataset.historyControllerInitialized === "true") return;
  historyList.dataset.historyControllerInitialized = "true";

  function showHistoryStatus(message) {
    historyList.replaceChildren();

    const status = document.createElement("p");
    status.className = "assistant-subtitle";
    status.setAttribute("role", "status");
    status.textContent = message;
    historyList.appendChild(status);
  }

  function setWelcomeVisibility(isVisible) {
    // The assistant card has an explicit display:flex rule, so set display as
    // well as the hidden property to make both states reliable across browsers.
    welcomeCard.hidden = !isVisible;
    welcomeCard.style.display = isVisible ? "" : "none";
  }

  function parseUtcTimestamp(value) {
    if (typeof value !== "string") return null;

    // The endpoint returns MySQL DATETIME values in UTC as YYYY-MM-DD HH:MM:SS.
    const match = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/.exec(value);
    if (!match) return null;

    const date = new Date(`${value.replace(" ", "T")}Z`);
    if (Number.isNaN(date.getTime())) return null;

    // Date parsing can normalise impossible calendar values, so compare the
    // parsed UTC value with the original before displaying it as a real date.
    const normalisedValue = date.toISOString().slice(0, 19).replace("T", " ");
    return normalisedValue === value ? date : null;
  }

  function formatTimestamp(value) {
    const date = parseUtcTimestamp(value);
    if (!date) return value;

    try {
      return new Intl.DateTimeFormat(undefined, {
        dateStyle: "medium",
        timeStyle: "short",
      }).format(date);
    } catch {
      // Keep the stored UTC value visible if the browser cannot format it.
      return `${value} UTC`;
    }
  }

  function isHistoryRecord(record) {
    return (
      record !== null &&
      typeof record === "object" &&
      !Array.isArray(record) &&
      Number.isSafeInteger(record.id) &&
      typeof record.user_prompt === "string" &&
      (typeof record.assistant_response === "string" ||
        record.assistant_response === null) &&
      typeof record.created_at === "string"
    );
  }

  function compareHistoryRecords(left, right) {
    // Fixed-format UTC DATETIME strings sort chronologically; IDs keep records
    // with the same timestamp in their original database order.
    if (left.created_at < right.created_at) return -1;
    if (left.created_at > right.created_at) return 1;
    return left.id - right.id;
  }

  function createMessage(role, text, createdAt) {
    const message = document.createElement("div");
    message.className = `assistant-message role-${role}`;

    if (role === "assistant") {
      const avatar = document.createElement("span");
      avatar.className = "assistant-cloud-avatar";
      avatar.setAttribute("aria-hidden", "true");

      const icon = document.createElement("i");
      icon.setAttribute("data-lucide", "cloud");
      avatar.appendChild(icon);
      message.appendChild(avatar);
    }

    const content = document.createElement("div");
    content.className = "message-content-wrapper";

    const bubble = document.createElement("div");
    bubble.className = "message-bubble";
    // Stored user and assistant text is treated only as text, never as markup.
    bubble.textContent = text;
    content.appendChild(bubble);

    const timestamp = document.createElement("time");
    timestamp.className = "message-time";
    timestamp.textContent = formatTimestamp(createdAt);

    const parsedTimestamp = parseUtcTimestamp(createdAt);
    if (parsedTimestamp) timestamp.dateTime = parsedTimestamp.toISOString();
    content.appendChild(timestamp);

    message.appendChild(content);
    return message;
  }

  function updateMessageTimestamp(message, value) {
    const date = parseUtcTimestamp(value);
    const timestamp = message.querySelector("time.message-time");
    if (!date || !timestamp) return false;

    timestamp.textContent = formatTimestamp(value);
    timestamp.dateTime = date.toISOString();
    return true;
  }

  function resolveAssistantLocation() {
    const user = typeof window.getClimaUser === "function" ? window.getClimaUser() : null;
    const location = window.ClimaLocation.resolve(user);
    if (location.status === "location") return { ...location, kind: "location" };
    if (location.status === "unavailable") {
      return {
        ...location,
        kind: "unavailable",
        message: "Weather unavailable: the selected location is incomplete or invalid.",
      };
    }
    return { ...location, kind: "none" };
  }

  function setWeatherPanelBusy(isBusy) {
    if (weatherPanel) weatherPanel.setAttribute("aria-busy", String(isBusy));
  }

  function clearWeatherMeasurements() {
    if (weatherPanelTemperature) weatherPanelTemperature.textContent = "--°C";
    if (weatherPanelFeelsLike) weatherPanelFeelsLike.textContent = "--°C";
    if (weatherPanelHumidity) weatherPanelHumidity.textContent = "--%";
    if (weatherPanelWind) weatherPanelWind.textContent = "-- m/s";
    if (weatherPanelHighLow) weatherPanelHighLow.textContent = "--°C / --°C";
    if (weatherPanelSunrise) weatherPanelSunrise.textContent = "--:--";
    if (weatherPanelSunset) weatherPanelSunset.textContent = "--:--";
    for (const temperature of Object.values(weatherPanelGlanceTemperatures)) {
      if (temperature) temperature.textContent = "--°C";
    }
    const neutralIcons = {
      "weather-panel-current-icon": "circle-help",
    };
    for (const period of WEATHER_PERIODS) {
      neutralIcons[`weather-panel-${period}-icon`] = "circle-help";
    }
    updateWeatherIcons(neutralIcons);
  }

  function showWeatherPanelState(location, message) {
    clearWeatherMeasurements();
    if (weatherPanelCity) {
      weatherPanelCity.textContent =
        location.city || location.display || "No location selected";
    }
    if (weatherPanelCountry) weatherPanelCountry.textContent = location.country || "--";
    if (weatherPanelCondition) weatherPanelCondition.textContent = message;
    setWeatherPanelBusy(false);
  }

  function setWeatherTipMessage(message) {
    if (weatherPanelTip) weatherPanelTip.textContent = message;
  }

  function clearWeatherTipTimeout(requestId = null) {
    if (
      !weatherTipTimeout ||
      (requestId !== null && weatherTipTimeout.requestId !== requestId)
    ) {
      return;
    }

    clearTimeout(weatherTipTimeout.timerId);
    weatherTipTimeout = null;
  }

  function invalidateWeatherTip(message) {
    // A tip belongs to one validated weather response, so a new location or
    // weather attempt must cancel any recommendation still being generated.
    weatherTipRequestId += 1;
    clearWeatherTipTimeout();
    if (weatherTipAbortController) weatherTipAbortController.abort();
    weatherTipAbortController = null;
    weatherTipRequest = null;
    setWeatherTipMessage(message);
  }

  function isWeatherTipObject(value) {
    return value !== null && typeof value === "object" && !Array.isArray(value);
  }

  function selectWeatherTip(responsePayload) {
    if (!isWeatherTipObject(responsePayload)) return null;
    const recommendations = responsePayload.recommendations;
    if (!isWeatherTipObject(recommendations)) return null;

    const cards = isWeatherTipObject(recommendations.cards)
      ? recommendations.cards
      : {};
    const categories = [];
    const candidates = [];

    // Prefer one existing category detail so the compact tip does not combine
    // separate clothing, rain, and outdoor recommendations into a paragraph.
    for (const category of ["clothing", "focus", "rain", "outdoor"]) {
      const card = cards[category];
      if (!isWeatherTipObject(card)) continue;
      categories.push(card);
      candidates.push(card.detail);
    }

    // Keep the engine summary as a fallback, then use a category title only if
    // the response contains no suitable complete sentence.
    candidates.push(recommendations.assistant);
    for (const card of categories) candidates.push(card.title);

    for (const candidate of candidates) {
      if (typeof candidate !== "string") continue;
      const text = candidate.trim();
      if (text !== "" && text.length <= 280) return text;
    }

    return null;
  }

  function requestPersonalizedWeatherTip(location, locationKey, sourceWeatherRequestId) {
    if (!weatherPanelTip) return Promise.resolve({ available: false });

    // Repeated calls for the same successful weather response share one POST.
    if (
      weatherTipRequest?.locationKey === locationKey &&
      weatherTipRequest?.weatherRequestId === sourceWeatherRequestId
    ) {
      return weatherTipRequest.promise;
    }

    const tipRequestId = ++weatherTipRequestId;
    clearWeatherTipTimeout();
    if (weatherTipAbortController) weatherTipAbortController.abort();
    const controller =
      typeof AbortController === "function" ? new AbortController() : null;
    let timedOut = false;
    weatherTipAbortController = controller;
    setWeatherTipMessage("Preparing your weather tip...");

    // Update the card directly because a stalled fetch may never reach catch or
    // finally, even after its AbortController is signalled.
    const timeoutId = setTimeout(() => {
      clearWeatherTipTimeout(tipRequestId);
      if (
        tipRequestId !== weatherTipRequestId ||
        sourceWeatherRequestId !== weatherRequestId ||
        resolveAssistantLocation().key !== locationKey
      ) {
        return;
      }

      timedOut = true;
      if (controller) controller.abort();
      if (weatherTipAbortController === controller) {
        weatherTipAbortController = null;
      }
      setWeatherTipMessage(
        "Personalized weather tips are temporarily unavailable.",
      );
    }, WEATHER_TIP_TIMEOUT_MS);
    weatherTipTimeout = { requestId: tipRequestId, timerId: timeoutId };

    const requestPromise = (async () => {
      try {
        // Send only the active identity; PHP reads this location's trusted cache
        // instead of treating measurements from the browser as authoritative.
        const response = await fetch("backend/recommendations/generate.php", {
          method: "POST",
          credentials: "include",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(window.ClimaLocation.recommendationPayload(location)),
          ...(controller ? { signal: controller.signal } : {}),
        });
        const result = await response.json().catch(() => null);

        if (
          timedOut ||
          tipRequestId !== weatherTipRequestId ||
          sourceWeatherRequestId !== weatherRequestId ||
          resolveAssistantLocation().key !== locationKey
        ) {
          return { available: false, superseded: true };
        }

        if (response.status === 401) {
          // Match the existing history and chat behavior for an expired session.
          invalidateWeatherTip("Personalized weather tips are temporarily unavailable.");
          redirectToLogin();
          return { available: false, unauthorized: true };
        }

        const tip = response.ok ? selectWeatherTip(result) : null;
        if (!tip) {
          setWeatherTipMessage(
            "Personalized weather tips are temporarily unavailable.",
          );
          return { available: false };
        }

        setWeatherTipMessage(tip);
        return { available: true };
      } catch (error) {
        if (
          timedOut ||
          tipRequestId !== weatherTipRequestId ||
          sourceWeatherRequestId !== weatherRequestId ||
          error?.name === "AbortError"
        ) {
          return { available: false, superseded: true };
        }

        // A tip is optional; its failure must not change the validated weather
        // panel or prevent the chat controller from continuing.
        setWeatherTipMessage(
          "Personalized weather tips are temporarily unavailable.",
        );
        return { available: false };
      } finally {
        clearWeatherTipTimeout(tipRequestId);
        if (tipRequestId === weatherTipRequestId) {
          weatherTipAbortController = null;
        }
      }
    })();

    weatherTipRequest = {
      locationKey,
      weatherRequestId: sourceWeatherRequestId,
      promise: requestPromise,
    };
    return requestPromise;
  }

  function isValidWeatherResponse(payload) {
    return (
      payload !== null &&
      typeof payload === "object" &&
      !Array.isArray(payload) &&
      typeof payload.city === "string" &&
      payload.city.trim() !== "" &&
      typeof payload.country === "string" &&
      payload.country.trim() !== "" &&
      typeof payload.condition === "string" &&
      payload.condition.trim() !== "" &&
      typeof payload.temperature === "number" &&
      Number.isFinite(payload.temperature)
    );
  }

  function formatWeatherMeasurement(value, suffix) {
    // Numeric zero is a valid observation, so only non-finite or absent values
    // are shown as unavailable.
    return typeof value === "number" && Number.isFinite(value)
      ? `${value}${suffix}`
      : `--${suffix}`;
  }

  function getWeatherIconName(condition, description = "") {
    const conditionText = typeof condition === "string" ? condition : "";
    const descriptionText = typeof description === "string" ? description : "";
    const text = `${conditionText} ${descriptionText}`.toLowerCase();

    // This follows the dashboard's condition mapping while using a neutral icon
    // whenever the API does not provide a recognisable condition.
    if (text.includes("thunder")) return "cloud-lightning";
    if (text.includes("drizzle")) return "cloud-drizzle";
    if (text.includes("rain") || text.includes("shower")) return "cloud-rain";
    if (text.includes("snow") || text.includes("sleet")) return "cloud-snow";
    if (text.includes("wind")) return "wind";
    if (text.includes("mist")) return "droplets";
    if (text.includes("fog") || text.includes("haze")) return "cloud-fog";
    if (text.includes("cloud") || text.includes("overcast")) return "cloud";
    if (text.includes("clear") || text.includes("sun")) return "sun";

    return "circle-help";
  }

  function updateWeatherIcons(iconNames) {
    for (const [iconId, requestedName] of Object.entries(iconNames)) {
      const currentIcon = document.getElementById(iconId);
      if (!currentIcon) continue;

      // Only fixed Lucide names are used; provider text is never treated as markup.
      const iconName = WEATHER_ICON_NAMES.has(requestedName)
        ? requestedName
        : "circle-help";
      const iconElement = document.createElement("i");
      iconElement.id = iconId;
      iconElement.setAttribute("data-lucide", iconName);
      iconElement.setAttribute("aria-hidden", "true");
      currentIcon.replaceWith(iconElement);
    }

    if (typeof window.lucide?.createIcons === "function") {
      try {
        window.lucide.createIcons();
      } catch {
        // Weather values remain readable if the optional icon library fails.
      }
    }
  }

  function formatWeatherTime(timestamp, timezoneOffset) {
    // The API sends Unix seconds and an offset in seconds; UTC methods avoid
    // accidentally formatting the time in the browser's own timezone.
    if (!Number.isSafeInteger(timestamp) || timestamp <= 0) return "--:--";
    if (
      !Number.isSafeInteger(timezoneOffset) ||
      timezoneOffset < -86400 ||
      timezoneOffset > 86400
    ) {
      return "--:--";
    }

    const date = new Date((timestamp + timezoneOffset) * 1000);
    if (!Number.isFinite(date.getTime())) return "--:--";

    return `${String(date.getUTCHours()).padStart(2, "0")}:${String(date.getUTCMinutes()).padStart(2, "0")}`;
  }

  function renderTodayAtAGlance(todayGlance) {
    const byPeriod = new Map();

    if (Array.isArray(todayGlance)) {
      for (const entry of todayGlance) {
        if (
          entry === null ||
          typeof entry !== "object" ||
          Array.isArray(entry) ||
          typeof entry.period !== "string"
        ) {
          continue;
        }

        const period = entry.period.trim().toLowerCase();
        if (WEATHER_PERIODS.includes(period) && !byPeriod.has(period)) {
          byPeriod.set(period, entry);
        }
      }
    }

    const iconNames = {};
    for (const period of WEATHER_PERIODS) {
      const entry = byPeriod.get(period);
      const temperature = weatherPanelGlanceTemperatures[period];
      if (temperature) {
        temperature.textContent = formatWeatherMeasurement(
          entry?.temperature,
          "°C",
        );
      }

      iconNames[`weather-panel-${period}-icon`] = getWeatherIconName(
        entry?.condition,
        entry?.description,
      );
    }

    updateWeatherIcons(iconNames);
  }

  function renderWeatherPanel(payload, location) {
    // Keep the chosen location label even when OpenWeather resolves a nearby place.
    if (weatherPanelCity) {
      weatherPanelCity.textContent = location.city || location.display || payload.city;
    }
    if (weatherPanelCountry) {
      weatherPanelCountry.textContent = location.country || payload.country;
    }
    if (weatherPanelTemperature) {
      weatherPanelTemperature.textContent = formatWeatherMeasurement(
        payload.temperature,
        "°C",
      );
    }
    if (weatherPanelCondition) weatherPanelCondition.textContent = payload.condition;
    updateWeatherIcons({
      "weather-panel-current-icon": getWeatherIconName(
        payload.condition,
        payload.description,
      ),
    });
    if (weatherPanelFeelsLike) {
      weatherPanelFeelsLike.textContent = formatWeatherMeasurement(
        payload.feelsLike,
        "°C",
      );
    }
    if (weatherPanelHumidity) {
      weatherPanelHumidity.textContent = formatWeatherMeasurement(
        payload.humidity,
        "%",
      );
    }
    if (weatherPanelWind) {
      weatherPanelWind.textContent = formatWeatherMeasurement(
        payload.windSpeed,
        " m/s",
      );
    }
    if (weatherPanelHighLow) {
      weatherPanelHighLow.textContent =
        `${formatWeatherMeasurement(payload.highTemp, "°C")} / ` +
        formatWeatherMeasurement(payload.lowTemp, "°C");
    }
    if (weatherPanelSunrise) {
      weatherPanelSunrise.textContent = formatWeatherTime(
        payload.sunrise,
        payload.timezoneOffset,
      );
    }
    if (weatherPanelSunset) {
      weatherPanelSunset.textContent = formatWeatherTime(
        payload.sunset,
        payload.timezoneOffset,
      );
    }
    renderTodayAtAGlance(payload.todayGlance);
    setWeatherPanelBusy(false);
  }

  function notifyWeatherLocationChanged(locationKey) {
    for (const notify of [...weatherReadinessWaiters]) {
      notify(locationKey);
    }
  }

  function waitForWeatherPanel(locationKey, timeoutMs) {
    const request = weatherPanelRequest;
    if (request.key !== locationKey) {
      return Promise.resolve({ available: false, locationChanged: true });
    }
    if (!request.pending) {
      return Promise.resolve(request.result || { available: false, key: locationKey });
    }

    return new Promise((resolve) => {
      let timerId = null;
      let finished = false;

      const finish = (result) => {
        if (finished) return;
        finished = true;
        if (timerId !== null) window.clearTimeout(timerId);
        weatherReadinessWaiters.delete(onLocationChanged);
        resolve(result);
      };

      const onLocationChanged = (nextLocationKey) => {
        if (nextLocationKey !== locationKey) {
          finish({ available: false, locationChanged: true });
        }
      };

      weatherReadinessWaiters.add(onLocationChanged);
      timerId = window.setTimeout(
        () => finish({ available: false, timedOut: true, key: locationKey }),
        timeoutMs,
      );
      request.promise.then(finish, () => finish({ available: false, key: locationKey }));
    });
  }

  async function waitForAssistantWeatherReadiness() {
    const deadline = Date.now() + WEATHER_READINESS_WAIT_MS;
    let location = resolveAssistantLocation();

    while (true) {
      // The loader checks freshness, reuses pending work, or starts a refresh
      // before chat reads the same city's existing cache entry.
      void loadAssistantWeatherPanel();
      const request = weatherPanelRequest;

      const remainingMs = deadline - Date.now();
      if (remainingMs <= 0) {
        return { location: resolveAssistantLocation(), result: { timedOut: true } };
      }

      const result = await waitForWeatherPanel(location.key, remainingMs);
      const latestLocation = resolveAssistantLocation();
      if (latestLocation.key !== location.key) {
        // Follow the new selection instead of waiting for an obsolete request.
        location = latestLocation;
        continue;
      }

      return { location, result };
    }
  }

  async function loadAssistantWeatherPanel(forceRefresh = false) {
    if (!weatherPanel) return;

    const location = resolveAssistantLocation();
    const locationKey = location.key || location.kind;
    const existingRequest =
      weatherPanelRequest.key === locationKey ? weatherPanelRequest : null;

    // Requests are shared for the same location, and a recent successful
    // response remains fresh for the lifetime of the current-weather cache.
    if (existingRequest?.pending) return existingRequest.promise;
    if (!forceRefresh && existingRequest?.result) {
      const now = Date.now();
      const receivedAt = existingRequest.result.receivedAt;
      const failedAt = existingRequest.result.failedAt;

      if (
        existingRequest.result.available === true &&
        Number.isFinite(receivedAt) &&
        now >= receivedAt &&
        now - receivedAt < WEATHER_FRESHNESS_MS
      ) {
        return existingRequest.result;
      }

      // A short cooldown prevents repeated focus events from creating a rapid
      // retry loop after an upstream or network failure.
      if (
        existingRequest.result.available === false &&
        Number.isFinite(failedAt) &&
        now >= failedAt &&
        now - failedAt < WEATHER_RETRY_COOLDOWN_MS
      ) {
        return existingRequest.result;
      }
    }

    const locationChanged =
      lastWeatherLocationKey !== null && locationKey !== lastWeatherLocationKey;
    lastWeatherLocationKey = locationKey;
    if (locationChanged) notifyWeatherLocationChanged(locationKey);

    const requestId = ++weatherRequestId;
    if (weatherAbortController) weatherAbortController.abort();
    weatherAbortController = null;

    if (location.kind === "none") {
      invalidateWeatherTip("Choose a location to receive a personalized weather tip.");
      showWeatherPanelState(location, "No location selected.");
      const result = { available: false, key: locationKey };
      weatherPanelRequest = { key: locationKey, pending: false, result, promise: Promise.resolve(result) };
      return result;
    }

    if (location.kind === "unavailable") {
      invalidateWeatherTip("Weather tips are temporarily unavailable.");
      showWeatherPanelState(location, location.message);
      const result = { available: false, key: locationKey };
      weatherPanelRequest = { key: locationKey, pending: false, result, promise: Promise.resolve(result) };
      return result;
    }

    invalidateWeatherTip("Preparing your weather tip...");
    clearWeatherMeasurements();
    if (weatherPanelCity) {
      weatherPanelCity.textContent = location.city || location.display || "Current location";
    }
    if (weatherPanelCountry) weatherPanelCountry.textContent = location.country || "--";
    if (weatherPanelCondition) weatherPanelCondition.textContent = "Loading weather…";
    setWeatherPanelBusy(true);

    const controller =
      typeof AbortController === "function" ? new AbortController() : null;
    weatherAbortController = controller;

    const requestPromise = (async () => {
      try {
        const query = window.ClimaLocation.weatherParams(location);
        if (!query) throw new Error("The selected location is unavailable.");
        const response = await fetch(`api.php?${query.toString()}`, {
          method: "GET",
          credentials: "include",
          headers: { Accept: "application/json" },
          ...(controller ? { signal: controller.signal } : {}),
        });
        const payload = await response.json().catch(() => null);

        if (requestId !== weatherRequestId) {
          return { available: false, superseded: true, key: locationKey };
        }
        if (!response.ok || !isValidWeatherResponse(payload)) {
          throw new Error("Weather response was unavailable or incomplete.");
        }

        renderWeatherPanel(payload, location);
        void requestPersonalizedWeatherTip(location, locationKey, requestId);
        // This timestamp records when the browser received valid data, not the
        // provider's observation time, which the current endpoint does not expose.
        return { available: true, key: locationKey, receivedAt: Date.now() };
      } catch (error) {
        if (requestId !== weatherRequestId || error?.name === "AbortError") {
          return { available: false, superseded: true, key: locationKey };
        }

        // Clear all measurements so a failed request cannot leave another city's
        // values visible under the newly selected location.
        showWeatherPanelState(location, "Weather unavailable.");
        invalidateWeatherTip("Weather tips are temporarily unavailable.");
        return { available: false, key: locationKey, failedAt: Date.now() };
      } finally {
        if (requestId === weatherRequestId) {
          setWeatherPanelBusy(false);
          weatherAbortController = null;
        }
      }
    })();

    weatherPanelRequest = {
      key: locationKey,
      pending: true,
      result: null,
      promise: requestPromise,
    };

    const result = await requestPromise;
    if (weatherPanelRequest.key === locationKey && requestId === weatherRequestId) {
      weatherPanelRequest.pending = false;
      weatherPanelRequest.result = result;
    }
    return result;
  }

  function initializeAssistantWeatherPanel() {
    if (!weatherPanel) return;

    // Reuse the existing condition field as an accessible loading and error
    // announcement without adding a new panel element or changing its layout.
    if (weatherPanelCondition) {
      weatherPanelCondition.setAttribute("role", "status");
      weatherPanelCondition.setAttribute("aria-live", "polite");
    }

    void loadAssistantWeatherPanel();

    const refreshIfLocationChanged = () => {
      void loadAssistantWeatherPanel();
    };
    window.addEventListener("clima:active-location-changed", refreshIfLocationChanged);
    window.addEventListener("clima:active-location-changed", refreshIfLocationChanged);
    window.addEventListener("focus", refreshIfLocationChanged);
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState === "visible") refreshIfLocationChanged();
    });
    window.addEventListener("storage", (event) => {
      if (event.key === "climaActiveLocation" || event.key === "climaUser") {
        refreshIfLocationChanged();
      }
    });
  }

  function isChatResponse(payload) {
    return (
      payload !== null &&
      typeof payload === "object" &&
      !Array.isArray(payload) &&
      payload.success === true &&
      Number.isSafeInteger(payload.id) &&
      payload.id > 0 &&
      typeof payload.reply === "string" &&
      payload.reply.trim() !== "" &&
      parseUtcTimestamp(payload.timestamp) !== null
    );
  }

  function isDefinitiveClientError(status) {
    // These responses reject the request before chat.php inserts a history row.
    return status >= 400 && status < 500 && status !== 408;
  }

  function consumePendingAssistantQuestion() {
    let storedPayload;
    try {
      storedPayload = window.sessionStorage.getItem(
        PENDING_ASSISTANT_QUESTION_KEY,
      );
      if (storedPayload === null) return null;

      // Removing the handoff before parsing or waiting on history prevents a
      // page refresh from automatically submitting the same Dashboard prompt.
      window.sessionStorage.removeItem(PENDING_ASSISTANT_QUESTION_KEY);
    } catch {
      return null;
    }

    try {
      const payload = JSON.parse(storedPayload);
      if (
        !payload ||
        typeof payload !== "object" ||
        Array.isArray(payload) ||
        typeof payload.question !== "string" ||
        !Number.isSafeInteger(payload.createdAt)
      ) {
        return null;
      }

      const question = payload.question.trim();
      const age = Date.now() - payload.createdAt;
      if (
        !question ||
        Array.from(question).length > 500 ||
        age < 0 ||
        age > PENDING_ASSISTANT_QUESTION_MAX_AGE_MS
      ) {
        return null;
      }

      return question;
    } catch {
      return null;
    }
  }

  function updateComposerDisabledState() {
    const shouldDisable =
      !historyLoaded || isSending || isRedirecting || sendingBlockedUntilRefresh;
    if (messageInput) messageInput.disabled = shouldDisable;
    if (sendButton) sendButton.disabled = shouldDisable;
    suggestionButtons.forEach((button) => {
      button.disabled = shouldDisable;
    });
  }

  function showAssistantNotice(message) {
    if (!messagesContainer) return;

    if (!assistantNotice) {
      assistantNotice = document.createElement("p");
      assistantNotice.className = "assistant-subtitle";
      assistantNotice.setAttribute("role", "status");
      messagesContainer.appendChild(assistantNotice);
    }

    assistantNotice.textContent = message;
    scrollToLatest();
  }

  function clearAssistantNotice() {
    assistantNotice?.remove();
    assistantNotice = null;
  }

  function scrollToLatest() {
    if (messagesContainer) {
      // The stylesheet controls smooth scrolling and disables it for reduced motion.
      messagesContainer.scrollTop = messagesContainer.scrollHeight;
    }
  }

  function redirectToLogin() {
    isRedirecting = true;

    // Clear the UI cache without making another session request or trusting it for access.
    try {
      if (typeof window.clearClimaSession === "function") {
        window.clearClimaSession();
      }
    } catch {
      // Continue to the login page if browser storage is unavailable.
    }

    window.location.href = "login.html";
  }

  function renderHistory(records, startedAt, replaceExisting = false) {
    if (historyList.dataset.historyRendered === "true" && !replaceExisting) return;

    const orderedRecords = records.slice().sort(compareHistoryRecords);
    const hasVisibleMessages = orderedRecords.some(
      (record) =>
        record.user_prompt.trim() !== "" ||
        (typeof record.assistant_response === "string" &&
          record.assistant_response.trim() !== ""),
    );

    setWelcomeVisibility(!hasVisibleMessages);
    historyList.replaceChildren();

    if (conversationStarted) {
      const startedDate = parseUtcTimestamp(startedAt);
      conversationStarted.textContent = startedDate
        ? `History from ${formatTimestamp(startedAt)}`
        : "";
    }

    const renderedMessages = document.createDocumentFragment();
    historyRecordIds = new Set(orderedRecords.map((record) => record.id));
    historySnapshotAvailable = true;
    orderedRecords.forEach((record) => {
      if (record.user_prompt.trim() !== "") {
        const userMessage = createMessage(
          "user",
          record.user_prompt,
          record.created_at,
        );
        userMessage.dataset.historyRecordId = String(record.id);
        renderedMessages.appendChild(userMessage);
      }

      if (
        typeof record.assistant_response === "string" &&
        record.assistant_response.trim() !== ""
      ) {
        const assistantMessage = createMessage(
          "assistant",
          record.assistant_response,
          record.created_at,
        );
        assistantMessage.dataset.historyRecordId = String(record.id);
        renderedMessages.appendChild(assistantMessage);
      }
    });

    historyList.appendChild(renderedMessages);
    historyList.dataset.historyRendered = "true";

    // Lucide replaces the icon placeholders after dynamically created messages exist.
    if (typeof window.lucide?.createIcons === "function") {
      try {
        window.lucide.createIcons();
      } catch {
        // An icon rendering issue should not prevent the history from appearing.
      }
    }

    scrollToLatest();
  }

  async function fetchConversationHistory() {
    // A GET request can confirm a save without creating another conversation row.
    const response = await fetch("backend/assistant/history.php", {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
    });
    const payload = await response.json().catch(() => null);

    if (response.status === 401) {
      redirectToLogin();
      return null;
    }

    if (
      !response.ok ||
      !payload ||
      payload.success !== true ||
      !Array.isArray(payload.messages)
    ) {
      throw new Error("Conversation history response was not valid.");
    }

    const validRecords = payload.messages.filter(isHistoryRecord);
    if (payload.messages.length > 0 && validRecords.length === 0) {
      throw new Error("Conversation history contained no valid message records.");
    }

    return {
      records: validRecords,
      startedAt:
        typeof payload.conversation_started === "string"
          ? payload.conversation_started
          : null,
    };
  }

  async function initializeAssistantHistory() {
    showHistoryStatus("Loading your conversation history…");
    let historyInitializedSuccessfully = false;

    try {
      // The page guard and history endpoint independently enforce the PHP session.
      const history = await fetchConversationHistory();
      if (history) {
        renderHistory(history.records, history.startedAt);
        historyInitializedSuccessfully = true;
      }
    } catch {
      // Show a stable user-facing message rather than server details.
      showHistoryStatus(
        "We couldn't load your conversation history. Please refresh the page to try again.",
      );
    } finally {
      historyLoaded = true;
      updateComposerDisabledState();

      // A transferred question uses the normal chat path only after history is
      // ready; a failed initialization consumes it without scheduling a retry.
      const questionToSubmit = pendingTransferredQuestion;
      pendingTransferredQuestion = null;
      if (historyInitializedSuccessfully && questionToSubmit) {
        void sendMessage(questionToSubmit);
      }

      // The existing auth request may refresh the profile UI cache while
      // history is loading, so resolve the saved-location fallback once more.
      void loadAssistantWeatherPanel();
    }
  }

  async function reconcileUncertainSubmission(
    messageText,
    historyIdsBeforeSend,
    hadHistorySnapshot,
  ) {
    try {
      const history = await fetchConversationHistory();
      if (!history) return;

      // Replacing the list with the endpoint's snapshot removes the optimistic
      // node and prevents saved records from being rendered twice.
      renderHistory(history.records, history.startedAt, true);

      const savedRecord = hadHistorySnapshot
        ? history.records.find(
            (record) =>
              !historyIdsBeforeSend.has(record.id) &&
              record.user_prompt === messageText,
          )
        : null;

      if (savedRecord) {
        if (messageInput) messageInput.value = "";
        clearAssistantNotice();
        showAssistantNotice("Your saved conversation has been refreshed.");
        return;
      }

      // Absence from one snapshot cannot prove that a slow request was not saved.
      if (messageInput) messageInput.value = messageText;
      sendingBlockedUntilRefresh = true;
      showAssistantNotice(
        "The conversation was refreshed, but we couldn't confirm whether this question was saved. Refresh the page and check the conversation before sending it again.",
      );
    } catch {
      if (messageInput) messageInput.value = messageText;
      sendingBlockedUntilRefresh = true;
      showAssistantNotice(
        "We couldn't verify whether your question was saved. Your question is still in the input. Refresh the page and check the conversation before sending anything else.",
      );
    }
  }

  async function sendMessage(rawMessage) {
    if (
      isSending ||
      !historyLoaded ||
      isRedirecting ||
      sendingBlockedUntilRefresh
    ) {
      return;
    }

    const messageText = typeof rawMessage === "string" ? rawMessage.trim() : "";
    if (!messageText) {
      showAssistantNotice("Please enter a question before sending.");
      messageInput?.focus();
      return;
    }

    // Array.from counts Unicode code points, matching the backend's character limit.
    if (Array.from(messageText).length > 500) {
      showAssistantNotice("Questions must be 500 characters or fewer.");
      messageInput?.focus();
      return;
    }

    const hadVisibleHistory =
      historyList.querySelector(".assistant-message") !== null;
    const historyIdsBeforeSend = new Set(historyRecordIds);
    const hadHistorySnapshot = historySnapshotAvailable;
    if (historyList.dataset.historyRendered !== "true") {
      historyList.querySelector('[role="status"]')?.remove();
    }

    clearAssistantNotice();
    const localTimestamp = new Date().toISOString().slice(0, 19).replace("T", " ");
    const userMessage = createMessage("user", messageText, localTimestamp);

    // Show the prompt immediately, but remove it if the server does not confirm a save.
    historyList.appendChild(userMessage);
    setWelcomeVisibility(false);
    if (messageInput) messageInput.value = "";

    isSending = true;
    updateComposerDisabledState();
    if (typingIndicator) typingIndicator.hidden = false;
    scrollToLatest();

    let failureMessage = "Clima couldn't send that message. Please try again.";
    let outcomeIsUncertain = false;

    try {
      const requestBody = { message: messageText };
      const weatherReadiness = await waitForAssistantWeatherReadiness();
      const chatLocation = weatherReadiness.location;

      if (weatherReadiness.result?.timedOut) {
        showAssistantNotice(
          "Weather is taking longer than expected. Your question will continue without waiting for the panel.",
        );
      } else if (
        chatLocation.kind === "location" &&
        weatherReadiness.result?.available === false
      ) {
        showAssistantNotice(
          "The panel could not confirm live weather. The assistant will use any available verified cache data.",
        );
      }

      if (chatLocation.kind === "location") {
        // Keep the label separate from the lookup so GPS weather uses the same
        // coordinates as api.php while ordinary selections remain city based.
        // The chat cache must use the same original city query as the panel, not its display label.
        if (chatLocation.query || chatLocation.city) {
          requestBody.location = chatLocation.query || chatLocation.city;
        }
        requestBody.location_display = chatLocation.display;
        requestBody.location_source = chatLocation.source;
        if (chatLocation.coordinates) {
          requestBody.lat = chatLocation.coordinates.lat;
          requestBody.lon = chatLocation.coordinates.lon;
        }
      } else if (chatLocation.kind === "unavailable") {
        // Preserve an invalid active choice explicitly so chat.php cannot replace it
        // with the saved profile location.
        requestBody.location_source = "active";
        requestBody.active_location_unavailable = true;
        requestBody.location_display = chatLocation.display;
      }

      let response;
      try {
        response = await fetch("backend/assistant/chat.php", {
          method: "POST",
          credentials: "include",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify(requestBody),
        });
      } catch {
        // The server may have completed the insert even when fetch loses its response.
        outcomeIsUncertain = true;
        throw new Error("Assistant request outcome is unknown.");
      }

      const payload = await response.json().catch(() => null);

      if (response.status === 401) {
        userMessage.remove();
        if (!hadVisibleHistory) setWelcomeVisibility(true);
        redirectToLogin();
        return;
      }

      if (response.status === 429) {
        failureMessage =
          "Clima is receiving too many requests. Please wait a moment and try again.";
        throw new Error("Assistant request was rate limited.");
      }

      if (response.status === 503) {
        failureMessage =
          "The Weather Assistant is temporarily unavailable. Please try again shortly.";
        throw new Error("Assistant service is temporarily unavailable.");
      }

      if (isDefinitiveClientError(response.status)) {
        throw new Error("Assistant response was not successful.");
      }

      if (!response.ok || !isChatResponse(payload)) {
        // Server errors and malformed success bodies can occur after persistence.
        outcomeIsUncertain = true;
        throw new Error("Assistant response did not confirm the save.");
      }

      updateMessageTimestamp(userMessage, payload.timestamp);
      userMessage.dataset.messageId = String(payload.id);
      userMessage.dataset.historyRecordId = String(payload.id);
      historyRecordIds.add(payload.id);

      const assistantMessage = createMessage(
        "assistant",
        payload.reply,
        payload.timestamp,
      );
      historyList.appendChild(assistantMessage);
      clearAssistantNotice();

      if (typeof window.lucide?.createIcons === "function") {
        try {
          window.lucide.createIcons();
        } catch {
          // Icon rendering is optional and must not hide a confirmed reply.
        }
      }
    } catch {
      userMessage.remove();
      if (outcomeIsUncertain) {
        if (!hadVisibleHistory) setWelcomeVisibility(true);
        await reconcileUncertainSubmission(
          messageText,
          historyIdsBeforeSend,
          hadHistorySnapshot,
        );
      } else {
        if (messageInput) messageInput.value = messageText;
        if (!hadVisibleHistory) setWelcomeVisibility(true);
        showAssistantNotice(failureMessage);
      }
    } finally {
      if (typingIndicator) typingIndicator.hidden = true;
      isSending = false;
      updateComposerDisabledState();
      scrollToLatest();
    }
  }

  function initializeMessageComposer() {
    if (messageForm) {
      messageForm.addEventListener("submit", (event) => {
        event.preventDefault();
        void sendMessage(messageInput?.value ?? "");
      });
    }

    // Suggested questions use the same send path as typed messages.
    suggestionButtons.forEach((button) => {
      button.addEventListener("click", () => {
        void sendMessage(button.textContent ?? "");
      });
    });

    updateComposerDisabledState();
  }

  initializeMessageComposer();

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initializeAssistantWeatherPanel, {
      once: true,
    });
    document.addEventListener("DOMContentLoaded", initializeAssistantHistory, {
      once: true,
    });
  } else {
    initializeAssistantWeatherPanel();
    initializeAssistantHistory();
  }
})();
