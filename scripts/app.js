const RECENT_SEARCH_LIMIT = 10;
const DASHBOARD_RECENT_LIMIT = 2;
const ASSISTANT_PENDING_QUESTION_KEY = "climaPendingAssistantQuestion";
const ASSISTANT_QUESTION_MAX_LENGTH = 500;
let dashboardRecommendationRequestId = 0;
let dashboardWeatherRequestId = 0;
let dashboardAlertRequestId = 0;
let dashboardAlertWeatherRequestId = null;
let dashboardAlertLocationRequestKey = null;
let dashboardAuthenticatedUser = null;
let assistantNavigationStarted = false;

/**
 * Store a short-lived prompt for the Assistant, without changing the selected
 * dashboard location or placing the user's question in the page URL.
 */
function transferQuestionToAssistant(rawQuestion) {
  const question = typeof rawQuestion === "string" ? rawQuestion.trim() : "";

  if (!question) {
    return { success: false, message: "Please enter a question before continuing." };
  }

  if (Array.from(question).length > ASSISTANT_QUESTION_MAX_LENGTH) {
    return {
      success: false,
      message: "Questions must be 500 characters or fewer.",
    };
  }

  if (assistantNavigationStarted) {
    return { success: false, message: "The Weather Assistant is opening." };
  }

  try {
    // Remove any old handoff first so a storage failure cannot leave a stale
    // question waiting to be submitted during a later visit.
    window.sessionStorage.removeItem(ASSISTANT_PENDING_QUESTION_KEY);
    window.sessionStorage.setItem(
      ASSISTANT_PENDING_QUESTION_KEY,
      JSON.stringify({ question, createdAt: Date.now() }),
    );
  } catch {
    try {
      window.sessionStorage.removeItem(ASSISTANT_PENDING_QUESTION_KEY);
    } catch {
      // The navigation is still stopped if session storage is unavailable.
    }
    return {
      success: false,
      message: "Clima could not prepare your question. Please try again.",
    };
  }

  assistantNavigationStarted = true;
  try {
    window.location.assign("assistant-chat.html");
  } catch {
    assistantNavigationStarted = false;
    try {
      window.sessionStorage.removeItem(ASSISTANT_PENDING_QUESTION_KEY);
    } catch {
      // Leave the active location untouched if storage is unavailable here.
    }
    return {
      success: false,
      message: "Clima could not open the Weather Assistant. Please try again.",
    };
  }

  return { success: true };
}

function initializeDashboardAssistantNavigation() {
  const form = document.querySelector(".ai-input");
  const input = form?.querySelector("input");

  if (form && input) {
    input.addEventListener("input", () => input.setCustomValidity(""));

    form.addEventListener("submit", (event) => {
      event.preventDefault();
      input.setCustomValidity("");

      const result = transferQuestionToAssistant(input.value);
      if (!result.success) {
        input.setCustomValidity(result.message);
        input.reportValidity();
        input.focus();
      }
    });
  }

  document.querySelectorAll("[data-assistant-question]").forEach((card) => {
    card.addEventListener("click", (event) => {
      // Keep normal browser behavior for modified clicks such as opening a tab.
      if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
      ) {
        return;
      }

      event.preventDefault();
      const result = transferQuestionToAssistant(
        card.getAttribute("data-assistant-question"),
      );
      if (!result.success) window.alert(result.message);
    });
  });
}

function initializeDashboardProfileDropdown() {
  const wrapper = document.querySelector("[data-profile-menu]");
  const trigger = wrapper?.querySelector("#dashboard-profile-menu-trigger");
  const dropdown = wrapper?.querySelector("#dashboard-profile-menu-list");
  if (!wrapper || !trigger || !dropdown) return;

  function setDropdownOpen(isOpen, returnFocus = false) {
    trigger.setAttribute("aria-expanded", String(isOpen));
    dropdown.hidden = !isOpen;

    if (returnFocus) trigger.focus();
  }

  trigger.addEventListener("click", () => {
    setDropdownOpen(trigger.getAttribute("aria-expanded") !== "true");
  });

  // Tab can move through the links normally; close only after focus leaves the control and panel.
  wrapper.addEventListener("focusout", (event) => {
    if (!wrapper.contains(event.relatedTarget)) setDropdownOpen(false);
  });

  document.addEventListener("click", (event) => {
    if (
      trigger.getAttribute("aria-expanded") === "true" &&
      !wrapper.contains(event.target)
    ) {
      setDropdownOpen(false);
    }
  });

  document.addEventListener("keydown", (event) => {
    if (
      event.key === "Escape" &&
      trigger.getAttribute("aria-expanded") === "true"
    ) {
      event.preventDefault();
      setDropdownOpen(false, true);
    }
  });
}

document.addEventListener("DOMContentLoaded", async () => {
  const currentUser =
    typeof requireClimaAuth === "function" ? await requireClimaAuth() : null;
  if (!currentUser) return;
  dashboardAuthenticatedUser = currentUser;

  if (typeof updateUserInterface === "function") {
    updateUserInterface(currentUser);
  }

  initializeDashboardAssistantNavigation();
  initializeDashboardProfileDropdown();

  if (window.lucide) lucide.createIcons();

  displayDate();
  updateDashboardGreeting(currentUser);

  const cityInput = document.querySelector("#city-input");
  const searchIcon =
    document.querySelector("#search-icon") ||
    document.querySelector(".input-box .lucide-search");
  const currentLocationBtn = document.querySelector("#current-location-btn");

  if (cityInput) {
    cityInput.addEventListener("keydown", handleEnter);
  }

  if (searchIcon) {
    searchIcon.addEventListener("click", updateCity);
  }

  if (currentLocationBtn) {
    currentLocationBtn.addEventListener("click", handleCurrentLocationClick);
  }

  loadRecentSearches();
  initSearchHistoryModal();
  await loadInitialDashboardWeather(currentUser);
});

function handleEnter(event) {
  if (event.key === "Enter") {
    event.preventDefault();
    updateCity();
  }
}

function updateCity() {
  const input = document.querySelector("#city-input");
  if (!input) return;

  const city = input.value.trim();

  if (!city) {
    alert("Please enter a city name.");
    input.focus();
    return;
  }

  getWeather(city);
  input.value = "";
}

/**
 * Handle explicit user request to use browser GPS geolocation.
 * In accordance with user privacy and application requirements,
 * geolocation is NEVER triggered automatically on page load; it only runs
 * when the user explicitly clicks the current location button.
 */
async function handleCurrentLocationClick() {
  const currentLocationBtn = document.querySelector("#current-location-btn");
  if (currentLocationBtn) {
    currentLocationBtn.disabled = true;
    currentLocationBtn.style.opacity = "0.5";
  }

  try {
    const data = await getWeatherForCurrentLocation({
      saveSearch: true,
      showErrors: true,
    });

    if (!data) {
      alert("Unable to detect your current location. Please verify that browser location permissions are enabled, or enter your city manually.");
    }
  } catch (error) {
    console.error("Manual geolocation error:", error);
    alert(error.message || "Could not retrieve weather for your current location.");
  } finally {
    if (currentLocationBtn) {
      currentLocationBtn.disabled = false;
      currentLocationBtn.style.opacity = "1";
    }
  }
}

/**
 * Resolve the startup location in priority order: the user's active selection,
 * then the saved profile location. Browser geolocation remains user initiated.
 */
async function loadInitialDashboardWeather(currentUser) {
  const location = window.ClimaLocation.resolve(currentUser);
  if (location.status !== "location") {
    setDashboardWeatherUnavailable(
      "",
      location.status === "none"
        ? "Select a location to view weather."
        : "The selected location is unavailable. Choose a valid location to continue.",
    );
    return null;
  }

  // The same resolved identity is used for weather and recommendation requests.
  const requestOptions = {
    saveSearch: false,
    showErrors: false,
    locationLabel: location.city || location.display,
    locationCountry: location.country,
    location,
  };

  return location.coordinates
    ? await getWeatherAtCoordinates(
        location.coordinates.lat,
        location.coordinates.lon,
        requestOptions,
      )
    : await getWeather(location.query, requestOptions);
}

async function getWeatherForCurrentLocation(options = {}) {
  // A new location choice clears old weather and invalidates older responses immediately.
  const requestId = ++dashboardWeatherRequestId;
  setDashboardWeatherLoading("Current location");

  if (!navigator.geolocation) {
    setDashboardWeatherUnavailable(
      "Current location",
      "Browser location is unavailable.",
    );
    return null;
  }

  try {
    const position = await getBrowserPosition();
    if (requestId !== dashboardWeatherRequestId) return null;

    const { latitude, longitude } = position.coords;
    return await getWeatherAtCoordinates(
      latitude,
      longitude,
      { ...options, showErrors: false },
      requestId,
    );
  } catch (error) {
    console.log("Current location weather unavailable:", error);
    if (requestId === dashboardWeatherRequestId) {
      setDashboardWeatherUnavailable(
        "Current location",
        "Could not load live weather for this location.",
      );
    }
    return null;
  }
}

async function getWeatherAtCoordinates(
  latitude,
  longitude,
  options = {},
  existingRequestId = null,
) {
  const requestId = existingRequestId ?? ++dashboardWeatherRequestId;
  const settings = { saveSearch: true, showErrors: true, ...options };
  const location = settings.location?.status === "location"
    ? settings.location
    : window.ClimaLocation.createActiveCoordinates(latitude, longitude, {
        city: settings.locationLabel || "",
        country: settings.locationCountry || "",
        display: settings.locationLabel || "Current location",
      });
  if (location.status !== "location" || !location.coordinates) {
    if (requestId === dashboardWeatherRequestId) {
      setDashboardWeatherUnavailable(
        options.locationLabel || "Current location",
        "Could not load live weather for this location.",
      );
    }
    return null;
  }

  settings.location = location;
  settings.recommendationLocation = window.ClimaLocation.recommendationPayload(location);
  if (location.source === "active") persistDashboardActiveLocation(location);
  const params = window.ClimaLocation.weatherParams(location);
  if (!params) {
    setDashboardWeatherUnavailable(
      settings.locationLabel || "Current location",
      "The selected location is unavailable.",
      settings.locationCountry || "",
    );
    return null;
  }

  return requestAndRenderWeather(
    `api.php?${params}`,
    settings,
    requestId,
    settings.locationLabel || location.city || location.display,
    settings.locationCountry || "",
  );
}

function getBrowserPosition() {
  return new Promise((resolve, reject) => {
    navigator.geolocation.getCurrentPosition(resolve, reject, {
      enableHighAccuracy: false,
      timeout: 7000,
      maximumAge: 300000,
    });
  });
}

async function getWeather(city, options = {}) {
  const requestId = ++dashboardWeatherRequestId;
  const settings = {
    saveSearch: true,
    showErrors: true,
    ...options,
  };
  const location = settings.location?.status === "location"
    ? settings.location
    : window.ClimaLocation.createActiveCity(city);
  if (location.status !== "location") {
    setDashboardWeatherUnavailable(
      settings.locationLabel || "Selected location",
      "The selected location is unavailable. Enter a valid city name.",
      settings.locationCountry || "",
    );
    return null;
  }

  settings.location = location;
  settings.recommendationLocation = window.ClimaLocation.recommendationPayload(location);
  if (location.source === "active") persistDashboardActiveLocation(location);
  const params = window.ClimaLocation.weatherParams(location);
  if (!params) {
    setDashboardWeatherUnavailable(
      settings.locationLabel || "Selected location",
      "The selected location is unavailable.",
      settings.locationCountry || "",
    );
    return null;
  }

  return requestAndRenderWeather(
    `api.php?${params}`,
    settings,
    requestId,
    settings.locationLabel || location.city || location.display,
    settings.locationCountry || location.country,
  );
}

function persistDashboardActiveLocation(location, resolved = {}) {
  const stored = window.ClimaLocation.toStoredActive(location, resolved);
  if (!stored) return;

  try {
    if (!window.ClimaLocation.storeActiveLocation(
      location,
      dashboardAuthenticatedUser,
      sessionStorage,
      resolved,
    )) return;
    if (typeof window.dispatchEvent === "function" && typeof Event === "function") {
      window.dispatchEvent(new Event("clima:active-location-changed"));
    }
  } catch (storageError) {
    console.warn("Could not save active location to sessionStorage:", storageError);
  }
}

async function requestAndRenderWeather(
  url,
  settings,
  requestId,
  locationLabel = "",
  locationCountry = "",
) {
  setDashboardWeatherLoading(locationLabel, locationCountry);

  try {
    const data = await fetchWeather(url);
    if (requestId !== dashboardWeatherRequestId) return null;
    if (
      settings.location?.requestKey &&
      window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey !== settings.location.requestKey
    ) return null;

    renderWeather(data, settings);
    // The alert endpoint resolves measurements from the same location's server cache.
    void evaluateDashboardAlerts(requestId, settings.location?.requestKey || null);
    return data;
  } catch (error) {
    if (requestId !== dashboardWeatherRequestId) return null;
    if (
      settings.location?.requestKey &&
      window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey !== settings.location.requestKey
    ) return null;

    console.log("Error fetching the data:", error);
    setDashboardWeatherUnavailable(
      locationLabel,
      "Could not load live weather for this location.",
      locationCountry,
    );
    if (settings.showErrors) {
      alert(error.message || "Could not connect to the weather API.");
    }
    return null;
  }
}

function setDashboardWeatherLoading(locationLabel, country = "") {
  dashboardAlertRequestId += 1;
  dashboardAlertLocationRequestKey = null;
  setDashboardAlertBadge(0, false);
  setDashboardAlertCard(
    "Checking current weather",
    "Alert information will appear after the weather check.",
    "loader-circle",
    true,
  );
  setText("#city-name", locationLabel || "Loading location...");
  setText("#country", country || "Loading weather...");
  setText("#temperature", "--°C");
  setText("#feels-like", "Feels like --");
  setText("#description", "Loading weather...");
  setText("#weather-summary", "Loading weather details...");
  setWeatherDetailPlaceholders();
  setDashboardWeatherIcon("circle-help");
  setDailyForecastState("Loading...");
  setHourlyGlanceState("Loading...");
  setDashboardRecommendationsLoading(true);
}

function setDashboardWeatherUnavailable(locationLabel, message, country = "") {
  dashboardAlertRequestId += 1;
  setDashboardAlertBadge(0, false);
  const noLocation = !locationLabel && /select a location/i.test(message);
  setDashboardAlertCard(
    noLocation ? "Select a location" : "Weather measurements unavailable",
    noLocation
      ? "Choose a location to check current advisories."
      : "Current weather could not be loaded, so alert rules could not be checked.",
    noLocation ? "map-pin-off" : "cloud-off",
    false,
  );
  setText("#city-name", locationLabel || "No location selected");
  setText("#country", locationLabel ? "Weather unavailable" : country);
  setText("#temperature", "--°C");
  setText("#feels-like", "Feels like --");
  setText("#description", message);
  setText("#weather-summary", "Weather details unavailable");
  setWeatherDetailPlaceholders();
  setDashboardWeatherIcon("circle-help");
  setDailyForecastState("Forecast unavailable");
  setHourlyGlanceState("Forecast unavailable");
  setDashboardRecommendationsUnavailable(
    "Weather unavailable.",
  );
}

/** Evaluate alerts using the location identity for the weather currently displayed. */
async function evaluateDashboardAlerts(weatherRequestId, locationRequestKey = null) {
  if (
    weatherRequestId !== dashboardWeatherRequestId ||
    dashboardAlertWeatherRequestId === weatherRequestId
  ) {
    return;
  }

  if (
    !locationRequestKey ||
    window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey !== locationRequestKey
  ) return;

  dashboardAlertWeatherRequestId = weatherRequestId;
  const alertRequestId = ++dashboardAlertRequestId;
  dashboardAlertLocationRequestKey = locationRequestKey;
  setDashboardAlertBadge(0, false);
  setDashboardAlertCard(
    "Checking current advisories",
    "Evaluating available weather measurements.",
    "loader-circle",
    true,
  );

  try {
    const location = window.ClimaLocation.resolve(dashboardAuthenticatedUser);
    const locationRequest = window.ClimaLocation.recommendationPayload(location);
    if (!locationRequest || location.requestKey !== locationRequestKey) {
      setDashboardAlertUnavailable("Select a valid location to check current advisories.");
      return;
    }

    const response = await fetch("backend/alerts/generate.php", {
      method: "POST",
      credentials: "include",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
      },
      // The endpoint reads trusted weather for this identity from the shared server pipeline.
      body: JSON.stringify(locationRequest),
    });

    if (!isCurrentDashboardAlertRequest(alertRequestId, weatherRequestId)) return;
    if (response.status === 401) {
      setDashboardAlertUnavailable("Your session needs to be refreshed before alerts can be checked.");
      window.location.href = "login.html";
      return;
    }
    if (!response.ok) throw new Error("alert_evaluation_failed");

    const result = await response.json();
    if (!isCurrentDashboardAlertRequest(alertRequestId, weatherRequestId)) return;
    if (!isValidDashboardAlertResponse(result)) throw new Error("alert_response_invalid");

    renderDashboardAlertEvaluation(result.evaluation);
  } catch {
    if (!isCurrentDashboardAlertRequest(alertRequestId, weatherRequestId)) return;
    setDashboardAlertUnavailable("Current advisories could not be checked right now.");
  } finally {
    if (isCurrentDashboardAlertRequest(alertRequestId, weatherRequestId)) {
      const card = document.querySelector("#dashboard-alert-card");
      if (card) card.setAttribute("aria-busy", "false");
    }
  }
}

function isDashboardWeatherNumber(value) {
  return typeof value === "number" && Number.isFinite(value);
}

function isValidDashboardAlertResponse(result) {
  const evaluation = result?.evaluation;
  return result?.success === true &&
    result.sourceClassification === "clima_generated_advisory" &&
    evaluation && typeof evaluation === "object" && !Array.isArray(evaluation) &&
    ["complete", "incomplete", "disabled"].includes(evaluation.evaluationStatus) &&
    Array.isArray(evaluation.advisories) && evaluation.advisories.every(isValidDashboardAdvisory) &&
    ["unavailableMeasurements", "unavailablePreferences", "unsupportedAlertTypes", "unsupportedConditions"]
      .every((field) => Array.isArray(evaluation[field]) && evaluation[field].every((item) => typeof item === "string"));
}

function isValidDashboardAdvisory(advisory) {
  return advisory && typeof advisory === "object" && !Array.isArray(advisory) &&
    ["strong_wind", "cold_warning", "extreme_heat"].includes(advisory.type) &&
    ["moderate", "high"].includes(advisory.severity) &&
    typeof advisory.title === "string" && advisory.title.trim().length > 0 &&
    typeof advisory.description === "string" && advisory.description.trim().length > 0 &&
    advisory.sourceClassification === "clima_generated_advisory" &&
    advisory.timeContext === "current_observation" &&
    advisory.measurement && typeof advisory.measurement === "object" &&
    typeof advisory.measurement.name === "string" &&
    isDashboardWeatherNumber(advisory.measurement.value) &&
    typeof advisory.measurement.unit === "string";
}

function isCurrentDashboardAlertRequest(alertRequestId, weatherRequestId) {
  return alertRequestId === dashboardAlertRequestId &&
    weatherRequestId === dashboardWeatherRequestId &&
    dashboardAlertLocationRequestKey !== null &&
    window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey === dashboardAlertLocationRequestKey;
}

function renderDashboardAlertEvaluation(evaluation) {
  const advisories = evaluation.advisories;
  if (evaluation.evaluationStatus === "disabled") {
    setDashboardAlertBadge(0, false);
    setDashboardAlertCard(
      "Weather alerts disabled",
      "Enable weather alerts in Profile.",
      "bell-off",
      false,
    );
    return;
  }

  const incomplete = evaluation.evaluationStatus === "incomplete" ||
    evaluation.unavailableMeasurements.length > 0 ||
    evaluation.unavailablePreferences.length > 0 ||
    evaluation.unsupportedAlertTypes.length > 0 ||
    evaluation.unsupportedConditions.length > 0;

  if (advisories.length > 0) {
    const count = advisories.length;
    const first = advisories[0];
    const summary = `${first.title}: ${first.description}`;
    const limitations = incomplete ? dashboardAlertLimitations(evaluation) : [];
    const remaining = count > 1 ? ` ${count - 1} more current ${count === 2 ? "advisory" : "advisories"} detected.` : "";
    setDashboardAlertBadge(count, true);
    setDashboardAlertCard(
      `${count} Current ${count === 1 ? "Advisory" : "Advisories"}`,
      `${summary}${remaining}${limitations.length ? ` ${limitations.join(" ")}` : ""}`,
      "triangle-alert",
      false,
    );
    return;
  }

  setDashboardAlertBadge(0, false);
  if (incomplete) {
    const checked = getDashboardCheckedAlertTypes(evaluation);
    const unsupportedOnly = evaluation.unsupportedAlertTypes.length > 0 &&
      evaluation.unavailableMeasurements.length === 0 &&
      evaluation.unavailablePreferences.length === 0 &&
      evaluation.unsupportedConditions.length === 0;
    const hasCompletedSupportedCheck = Array.isArray(checked) && checked.length > 0;
    if (unsupportedOnly && hasCompletedSupportedCheck) {
      setDashboardAlertCard(
        "No Advisories for Supported Types",
        `No advisories were detected for supported alert types. ${dashboardAlertLimitations(evaluation).join(" ")}`,
        "circle-help",
        false,
      );
      return;
    }

    const reasons = dashboardAlertLimitations(evaluation);
    setDashboardAlertCard(
      "Alert Check Incomplete",
      reasons.length ? reasons.join(" ") : "Some selected alert types could not be evaluated.",
      "triangle-alert",
      false,
    );
    return;
  }

  setDashboardAlertCard(
    "No Current Advisories",
    "The enabled Clima rules found no applicable advisory in the available measurements.",
    "shield-check",
    false,
  );
}

function getDashboardCheckedAlertTypes(evaluation) {
  const notificationTypes = dashboardAuthenticatedUser?.notifications?.types;
  if (
    evaluation.unavailablePreferences.length > 0 ||
    !notificationTypes ||
    notificationTypes.weatherAlerts !== true ||
    !Array.isArray(notificationTypes.weatherAlertTypes) ||
    notificationTypes.weatherAlertTypes.some((type) => typeof type !== "string")
  ) {
    return null;
  }

  const selected = [...new Set(notificationTypes.weatherAlertTypes)];
  const supported = ["strong_wind", "cold_warning", "extreme_heat"];
  const expectedUnsupported = selected.filter((type) => !supported.includes(type)).sort();
  const reportedUnsupported = [...evaluation.unsupportedAlertTypes].sort();
  if (expectedUnsupported.join("\0") !== reportedUnsupported.join("\0")) return null;

  const unavailable = new Set(evaluation.unavailableMeasurements);
  const required = { strong_wind: "windSpeed", cold_warning: "temperature", extreme_heat: "temperature" };
  return supported.filter((type) => selected.includes(type) && !unavailable.has(required[type]));
}

function dashboardAlertLimitations(evaluation) {
  const messages = [];
  const unsupportedTypes = { heavy_rain: "Heavy rain alerts are not available yet." };
  const unsupportedConditions = {
    thunderstorm: "Thunderstorm conditions do not yet have matching alert rules.",
    snow: "Snow conditions do not yet have matching alert rules.",
  };
  const measurements = { temperature: "temperature", windSpeed: "wind speed" };

  if (evaluation.unavailableMeasurements.length) {
    const names = evaluation.unavailableMeasurements.map((name) => measurements[name]).filter(Boolean);
    messages.push(names.length
      ? `Required measurements unavailable: ${names.join(", ")}.`
      : "Some required weather measurements are unavailable.");
  }
  if (evaluation.unavailablePreferences.length) messages.push("Saved alert preferences could not be fully verified.");
  if (evaluation.unsupportedAlertTypes.length) {
    const names = evaluation.unsupportedAlertTypes.map((type) => unsupportedTypes[type]).filter(Boolean);
    messages.push(names.length ? names.join(" ") : "Some selected alert types are not available yet.");
  }
  if (evaluation.unsupportedConditions.length) {
    const names = evaluation.unsupportedConditions.map((condition) => unsupportedConditions[condition]).filter(Boolean);
    messages.push(names.length ? names.join(" ") : "Some conditions do not yet have matching alert rules.");
  }
  return messages;
}

function setDashboardAlertUnavailable(message) {
  setDashboardAlertBadge(0, false);
  setDashboardAlertCard("Alert Check Unavailable", message, "cloud-off", false);
}

function setDashboardAlertBadge(count, visible) {
  const badge = document.querySelector("#dashboard-alert-count");
  const link = document.querySelector("#dashboard-alert-link");
  if (badge) {
    badge.textContent = visible ? String(count) : "";
    badge.hidden = !visible || count < 1;
    badge.setAttribute("aria-hidden", String(badge.hidden));
  }
  if (link) {
    link.setAttribute(
      "aria-label",
      visible && count > 0
        ? `Open weather alerts, ${count} current ${count === 1 ? "advisory" : "advisories"}`
        : "Open weather alerts",
    );
  }
}

function setDashboardAlertCard(title, message, iconName, busy) {
  setText("#dashboard-alert-title", title);
  setText("#dashboard-alert-message", message);
  const card = document.querySelector("#dashboard-alert-card");
  if (card) card.setAttribute("aria-busy", String(busy));

  const indicator = document.querySelector("#dashboard-alert-indicator");
  if (!indicator) return;
  const icon = document.createElement("i");
  icon.setAttribute("data-lucide", iconName);
  indicator.replaceChildren(icon);
  if (window.lucide?.createIcons) window.lucide.createIcons();
}

function setWeatherDetailPlaceholders() {
  setText("#feels-like-value", "--");
  setText("#humidity-value", "--");
  setText("#wind-value", "--");
  setText("#uv-value", "--");
  setText("#air-quality-value", "--");
  setText("#sunrise-value", "--");
  setText("#sunset-value", "--");
}

function setDashboardWeatherIcon(iconName) {
  const wrapper = document.querySelector("#weather-icon-wrapper");
  if (!wrapper) return;

  const icon = document.createElement("i");
  icon.className = "location-icon-big";
  icon.setAttribute("data-lucide", iconName);
  wrapper.replaceChildren(icon);

  if (window.lucide) lucide.createIcons();
}

async function fetchWeather(url) {
  const response = await fetch(url);
  const data = await response.json();

  if (!response.ok) {
    throw new Error(data.error || "Could not load weather.");
  }

  return data;
}

function renderWeather(data, options = {}) {
  if (!data || typeof data !== "object" || Array.isArray(data)) {
    throw new Error("The weather response is incomplete.");
  }

  const saveSearch = options.saveSearch !== false;
  const temperature = getFiniteWeatherNumber(data.temperature);
  if (temperature === null) {
    throw new Error("The weather response is incomplete.");
  }

  const condition =
    typeof data.condition === "string" && data.condition.trim()
      ? data.condition.trim()
      : typeof data.description === "string" && data.description.trim()
        ? data.description.trim()
        : "";
  const description =
    typeof data.description === "string" && data.description.trim()
      ? formatCondition(data.description)
      : condition
        ? formatCondition(condition)
        : "Condition unavailable";
  const humidity = getFiniteWeatherNumber(data.humidity);
  const windSpeed = getFiniteWeatherNumber(data.windSpeed);
  const feelsLike = getFiniteWeatherNumber(data.feelsLike);
  const summary = [];

  if (humidity !== null) summary.push(`Humidity ${humidity}%`);
  if (windSpeed !== null) summary.push(`Wind ${windSpeed} m/s`);

  setText(
    "#city-name",
    typeof data.city === "string" && data.city.trim()
      ? data.city
      : options.locationLabel || "Selected location",
  );
  setText("#country", typeof data.country === "string" ? data.country : "");
  setText("#temperature", `${temperature}°C`);
  setText("#description", description);
  setText(
    "#feels-like",
    feelsLike === null ? "Feels like --" : `Feels like ${feelsLike}°C`,
  );
  setText("#feels-like-value", feelsLike === null ? "--" : `${feelsLike}°C`);
  setText(
    "#weather-summary",
    summary.length ? summary.join(" • ") : "Weather details unavailable",
  );
  setText("#high-temp", formatWeatherTemperature(data.highTemp));
  setText("#low-temp", formatWeatherTemperature(data.lowTemp));

  setDashboardWeatherIcon(condition ? getWeatherIcon(condition) : "circle-help");

  // Refresh every panel after each successful response so missing fields cannot leave old values visible.
  updateRightPanel(data);
  updateHourlyGlance({ ...data, temperature });

  loadPersonalizedDashboardGuidance(
    data,
    options.recommendationLocation,
    options.location,
  );

  if (saveSearch && options.location) {
    saveToLocalStorage(
      data.city || options.location.city,
      data.country || options.location.country,
      temperature,
      condition,
      options.location,
    );
    refreshRecentSearches();
  }

  if (options.location?.source === "active") {
    // Keep the original query or GPS pair while updating only its readable label.
    persistDashboardActiveLocation(options.location, {
      city: data.city,
      country: data.country,
    });
  }
}

function setText(selector, text) {
  const element = document.querySelector(selector);
  if (element) element.textContent = text;
}

function getFiniteWeatherNumber(value) {
  // Reject missing values before numeric conversion, because Number(null) would invent zero.
  if (
    (typeof value !== "number" && typeof value !== "string") ||
    (typeof value === "string" && value.trim() === "")
  ) {
    return null;
  }

  const number = Number(value);
  return Number.isFinite(number) ? number : null;
}

function formatWeatherTemperature(value) {
  const temperature = getFiniteWeatherNumber(value);
  return temperature === null ? "--°C" : `${temperature}°C`;
}

function getCityFromLocation(location) {
  return String(location || "")
    .split(",")[0]
    .trim();
}

function updateDashboardGreeting(user) {
  const greeting = document.querySelector(".dashboard-greeting");
  if (!greeting) return;

  const name = user?.name || "Clima User";
  const nameElement = document.createElement("span");

  nameElement.dataset.userName = "";
  nameElement.textContent = name;

  greeting.textContent = `${getTimeGreeting()}, `;
  greeting.appendChild(nameElement);
  greeting.append(" 👋");
}

function getTimeGreeting() {
  const hour = new Date().getHours();

  if (hour < 5) return "Good night";
  if (hour < 12) return "Good morning";
  if (hour < 17) return "Good afternoon";
  if (hour < 21) return "Good evening";

  return "Good night";
}

function getWeatherIcon(condition, description = "") {
  const text = `${condition} ${description}`.toLowerCase();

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

function formatDayName(dateText) {
  // Validate the calendar date so JavaScript cannot silently roll impossible dates forward.
  if (typeof dateText !== "string") return null;
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateText);
  if (!match) return null;

  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const date = new Date(Date.UTC(year, month - 1, day));
  if (!Number.isFinite(date.getTime())) return null;
  if (
    date.getUTCFullYear() !== year ||
    date.getUTCMonth() !== month - 1 ||
    date.getUTCDate() !== day
  ) {
    return null;
  }

  return date.toLocaleDateString("en-US", {
    weekday: "short",
    timeZone: "UTC",
  });
}

function formatTimeFromUnix(unixTime, timezoneOffset = null) {
  const timestamp = getFiniteWeatherNumber(unixTime);
  if (timestamp === null) return "--:--";

  const offset = getFiniteWeatherNumber(timezoneOffset);
  const useLocationTime =
    timezoneOffset !== null && timezoneOffset !== undefined && offset !== null;
  const date = new Date(
    (timestamp + (useLocationTime ? offset : 0)) * 1000,
  );
  if (!Number.isFinite(date.getTime())) return "--:--";

  if (useLocationTime) {
    return `${String(date.getUTCHours()).padStart(2, "0")}:${String(date.getUTCMinutes()).padStart(2, "0")}`;
  }

  return date.toLocaleTimeString("en-GB", {
    hour: "2-digit",
    minute: "2-digit",
  });
}

function updateRightPanel(data) {
  const humidity = getFiniteWeatherNumber(data?.humidity);
  const windSpeed = getFiniteWeatherNumber(data?.windSpeed);
  const uvIndex = data?.uvIndex;
  const airQuality = data?.airQuality;
  const sunriseValue = getFiniteWeatherNumber(data?.sunrise);
  const sunsetValue = getFiniteWeatherNumber(data?.sunset);
  const sunrise = sunriseValue !== null && sunriseValue > 0 ? sunriseValue : null;
  const sunset = sunsetValue !== null && sunsetValue > 0 ? sunsetValue : null;

  setText("#humidity-value", humidity === null ? "--" : `${humidity}%`);
  setText("#wind-value", windSpeed === null ? "--" : `${windSpeed} m/s`);
  setText(
    "#uv-value",
    formatOptionalWeatherLabel(uvIndex),
  );
  setText(
    "#air-quality-value",
    formatOptionalWeatherLabel(airQuality),
  );
  setText(
    "#sunrise-value",
    sunrise === null ? "--" : formatTimeFromUnix(sunrise, data?.timezoneOffset),
  );
  setText(
    "#sunset-value",
    sunset === null ? "--" : formatTimeFromUnix(sunset, data?.timezoneOffset),
  );

  const forecast = Array.isArray(data?.forecast)
    ? data.forecast.filter(
        (day) =>
          day &&
          typeof day === "object" &&
          !Array.isArray(day) &&
          formatDayName(day.date) !== null,
      )
    : [];

  if (forecast.length === 0) {
    setDailyForecastState("Forecast unavailable");
    return;
  }

  for (let i = 1; i <= 7; i++) {
    const dayName = document.querySelector(`#day-${i}-name`);
    const dayIcon = document.querySelector(`#day-${i}-icon`);
    const dayTemp = document.querySelector(`#day-${i}-temp`);
    if (!dayName || !dayTemp) continue;

    const forecastItem = dayName.closest(".forecast-item");
    const divider = forecastItem?.nextElementSibling?.classList.contains(
      "forecast-divider",
    )
      ? forecastItem.nextElementSibling
      : null;
    const day = forecast[i - 1];

    if (!day) {
      if (forecastItem) forecastItem.style.display = "none";
      if (divider) divider.style.display = "none";
      continue;
    }

    if (forecastItem) forecastItem.style.display = "";
    if (divider) divider.style.display = i < forecast.length ? "" : "none";

    dayName.textContent = formatDayName(day.date);
    dayTemp.textContent = formatWeatherTemperature(day.temp);
    dayTemp.title = "Representative temperature from a local three-hour forecast interval";
    dayTemp.setAttribute(
      "aria-label",
      day.temp === null || day.temp === undefined
        ? "Representative forecast temperature unavailable"
        : `Representative forecast temperature: ${formatWeatherTemperature(day.temp)}`,
    );

    if (dayIcon) {
      const condition = typeof day.condition === "string" ? day.condition : "";
      dayIcon.setAttribute(
        "data-lucide",
        condition ? getWeatherIcon(condition) : "circle-help",
      );
    }
  }

  if (window.lucide) lucide.createIcons();
}

function formatOptionalWeatherLabel(value) {
  if (typeof value === "string" && value.trim()) return value.trim();

  const number = getFiniteWeatherNumber(value);
  return number === null ? "--" : String(number);
}

function setDailyForecastState(message) {
  for (let i = 1; i <= 7; i++) {
    const dayName = document.querySelector(`#day-${i}-name`);
    const dayIcon = document.querySelector(`#day-${i}-icon`);
    const dayTemp = document.querySelector(`#day-${i}-temp`);
    if (!dayName || !dayTemp) continue;

    const forecastItem = dayName.closest(".forecast-item");
    const divider = forecastItem?.nextElementSibling?.classList.contains(
      "forecast-divider",
    )
      ? forecastItem.nextElementSibling
      : null;

    if (i === 1) {
      if (forecastItem) forecastItem.style.display = "";
      dayName.textContent = message;
      dayTemp.textContent = "--°C";
      if (dayIcon) dayIcon.setAttribute("data-lucide", "circle-help");
    } else if (forecastItem) {
      forecastItem.style.display = "none";
    }

    if (divider) divider.style.display = "none";
  }

  if (window.lucide) lucide.createIcons();
}

function updateHourlyGlance(data) {
  const hourlyList = document.querySelector(".hourly-list");
  if (!hourlyList) return;

  const currentTemperature = getFiniteWeatherNumber(data?.temperature);
  const items = currentTemperature === null
    ? []
    : [{
        label: "Now",
        temp: currentTemperature,
        condition: data.condition || data.description,
      }];

  if (Array.isArray(data?.hourly)) {
    data.hourly.slice(0, 5).forEach((item) => {
      if (!item || typeof item !== "object" || Array.isArray(item)) return;
      const temperature = getFiniteWeatherNumber(item.temp);
      if (temperature === null) return;

      items.push({
        label: formatHourlyLabel(item, data.timezoneOffset),
        temp: temperature,
        condition: item.condition || item.description || "",
      });
    });
  }

  if (items.length === 0) {
    setHourlyGlanceState("Forecast unavailable");
    return;
  }

  hourlyList.innerHTML = items.map(createHourlyItemMarkup).join("");

  if (window.lucide) lucide.createIcons();
}

function formatHourlyLabel(item, timezoneOffset) {
  if (getFiniteWeatherNumber(item.dt) !== null) {
    return formatTimeFromUnix(item.dt, timezoneOffset);
  }

  if (typeof item.time === "string" && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(item.time)) {
    return item.time.slice(11, 16);
  }

  return "--:--";
}

function createHourlyItemMarkup(item) {
  const iconName = item.condition
    ? getWeatherIcon(item.condition)
    : "circle-help";
  const temperature = formatWeatherTemperature(item.temp);

  return `
    <article class="hourly-item">
      <span>${item.label}</span>
      <i data-lucide="${iconName}"></i>
      <strong>${temperature}</strong>
    </article>
  `;
}

function setHourlyGlanceState(message) {
  const hourlyList = document.querySelector(".hourly-list");
  if (!hourlyList) return;

  hourlyList.innerHTML = `
    <article class="hourly-item">
      <span>${message}</span>
      <i data-lucide="circle-help"></i>
      <strong>--°C</strong>
    </article>
  `;

  if (window.lucide) lucide.createIcons();
}

function addRecentSearch(search) {
  const recentList = document.querySelector("#recent-list");
  if (!recentList) return;

  const newElement = document.createElement("button");
  newElement.type = "button";
  newElement.className = "location-item";

  const info = document.createElement("div");
  info.className = "location-info";
  const iconContainer = document.createElement("span");
  iconContainer.className = "location-icon";
  const icon = document.createElement("i");
  icon.setAttribute("data-lucide", "map-pin");
  iconContainer.appendChild(icon);

  const textContainer = document.createElement("div");
  const cityElement = document.createElement("div");
  cityElement.className = "location-city";
  const city = typeof search?.city === "string" && search.city.trim()
    ? search.city.trim()
    : typeof search?.display === "string" && search.display.trim()
      ? search.display.trim()
      : "Current location";
  const country = typeof search?.country === "string" ? search.country : "";
  cityElement.textContent = city.toUpperCase();
  const countryElement = document.createElement("div");
  countryElement.className = "location-country";
  countryElement.textContent = country;
  textContainer.append(cityElement, countryElement);
  info.append(iconContainer, textContainer);
  newElement.appendChild(info);
  newElement.setAttribute(
    "aria-label",
    `Select ${city}${country ? `, ${country}` : ""}`,
  );
  newElement.addEventListener("click", () => selectRecentSearch(search));

  recentList.prepend(newElement);

  if (window.lucide) lucide.createIcons();
}

function displayDate() {
  const today = new Date();
  const dateString = today.toLocaleDateString("en-GB", {
    weekday: "long",
    day: "numeric",
    month: "long",
  });

  setText("#city-date", dateString);
}

function saveToLocalStorage(city, country, temperature, condition, location) {
  const storageKey = getRecentSearchStorageKey();
  if (!storageKey) return;

  const searches = getSavedSearches();
  const newSearch = {
    city: typeof city === "string" ? city : "",
    country: typeof country === "string" ? country : "",
    display: location?.display || "",
    temperature,
    condition,
  };
  if (location?.coordinates) {
    newSearch.lat = location.coordinates.lat;
    newSearch.lon = location.coordinates.lon;
  } else if (typeof location?.query === "string") {
    newSearch.query = location.query;
  }

  const identity = location?.key || `city:${newSearch.query || newSearch.city}`;

  const filtered = searches.filter(function (search) {
    const savedLocation = search.lat !== undefined && search.lon !== undefined
      ? window.ClimaLocation.createActiveCoordinates(search.lat, search.lon)
      : window.ClimaLocation.createActiveCity(search.query || search.city);
    return savedLocation.status !== "location" || savedLocation.key !== identity;
  });

  filtered.unshift(newSearch);
  filtered.splice(RECENT_SEARCH_LIMIT);

  localStorage.setItem(storageKey, JSON.stringify(filtered));
}

function loadRecentSearches() {
  const searches = getSavedSearches();

  searches
    .slice(0, DASHBOARD_RECENT_LIMIT)
    .reverse()
    .forEach(function (search) {
      addRecentSearch(search);
    });

  const recentList = document.querySelector("#recent-list");
  if (recentList && searches.length === 0) {
    recentList.textContent = "No recent searches yet.";
  }
}

function refreshRecentSearches() {
  const recentList = document.querySelector("#recent-list");
  if (!recentList) return;

  recentList.innerHTML = "";
  loadRecentSearches();
}

function getSavedSearches() {
  const storageKey = getRecentSearchStorageKey();
  if (!storageKey) return [];

  const saved = localStorage.getItem(storageKey);

  if (!saved) return [];

  try {
    const searches = JSON.parse(saved);
    return Array.isArray(searches)
      ? searches.filter((search) => {
          if (!search || typeof search !== "object" || Array.isArray(search)) return false;
          const hasCoordinates = Object.prototype.hasOwnProperty.call(search, "lat") ||
            Object.prototype.hasOwnProperty.call(search, "lon");
          if (hasCoordinates) {
            return window.ClimaLocation.createActiveCoordinates(search.lat, search.lon).status === "location";
          }
          return window.ClimaLocation.createActiveCity(search.query || search.city).status === "location";
        })
      : [];
  } catch (error) {
    return [];
  }
}

function getRecentSearchStorageKey() {
  const userId = dashboardAuthenticatedUser?.id;
  if (typeof userId === "number" && Number.isSafeInteger(userId) && userId > 0) {
    return `climaRecentSearches:${userId}`;
  }
  if (typeof userId === "string" && /^[1-9]\d*$/.test(userId) && Number.isSafeInteger(Number(userId))) {
    return `climaRecentSearches:${Number(userId)}`;
  }
  return null;
}

function formatCondition(condition) {
  return String(condition || "Unknown")
    .split(" ")
    .map(function (word) {
      return word.charAt(0).toUpperCase() + word.slice(1);
    })
    .join(" ");
}

let searchHistoryOpener = null;

function initSearchHistoryModal() {
  const seeAll = document.querySelector("#see-all-searches");
  const modal = document.querySelector("#search-history-modal");
  const closeButton = document.querySelector("#close-search-history");

  if (!seeAll || !modal || !closeButton) return;

  seeAll.addEventListener("click", function (event) {
    if (event?.preventDefault) event.preventDefault();
    renderSearchHistory();
    modal.hidden = false;
    seeAll.setAttribute("aria-expanded", "true");
    searchHistoryOpener = seeAll;
    closeButton.focus();

    if (window.lucide) lucide.createIcons();
  });

  closeButton.addEventListener("click", function () {
    closeSearchHistoryModal(true);
  });

  modal.addEventListener("click", function (event) {
    if (event.target === modal) {
      closeSearchHistoryModal(false);
    }
  });

  modal.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
      event.preventDefault();
      closeSearchHistoryModal(true);
      return;
    }

    if (event.key === "Tab") keepSearchHistoryFocusInside(event, modal);
  });
}

function closeSearchHistoryModal(restoreFocus) {
  const modal = document.querySelector("#search-history-modal");
  const seeAll = document.querySelector("#see-all-searches");
  if (modal) modal.hidden = true;
  if (seeAll) seeAll.setAttribute("aria-expanded", "false");

  if (restoreFocus && searchHistoryOpener?.focus) searchHistoryOpener.focus();
  searchHistoryOpener = null;
}

function keepSearchHistoryFocusInside(event, modal) {
  const focusable = Array.from(
    modal.querySelectorAll('button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'),
  ).filter((element) => !element.hidden);
  if (focusable.length === 0) {
    event.preventDefault();
    modal.focus();
    return;
  }

  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
}

function selectRecentSearch(search) {
  if (!search || typeof search !== "object" || Array.isArray(search)) return false;

  const hasLatitude = Object.prototype.hasOwnProperty.call(search, "lat");
  const hasLongitude = Object.prototype.hasOwnProperty.call(search, "lon");
  const hasCoordinateIdentity = hasLatitude || hasLongitude;
  const label = typeof search.city === "string" && search.city.trim()
    ? search.city.trim()
    : typeof search.display === "string" && search.display.trim()
      ? search.display.trim()
      : "Current location";
  const country = typeof search.country === "string" ? search.country : "";

  if (hasCoordinateIdentity) {
    // A partial or invalid saved GPS pair stays unavailable; it never becomes a city request.
    const location = window.ClimaLocation.createActiveCoordinates(search.lat, search.lon, {
      city: search.city,
      country,
      display: search.display,
    });
    if (location.status !== "location") return false;

    closeSearchHistoryModal(true);
    void getWeatherAtCoordinates(location.coordinates.lat, location.coordinates.lon, {
      location,
      locationLabel: label,
      locationCountry: country,
      showErrors: false,
    });
    return true;
  }

  // Older city-only records have no stored query, so their saved city is the safest available identity.
  const query = typeof search.query === "string" && search.query.trim()
    ? search.query.trim()
    : typeof search.city === "string"
      ? search.city.trim()
      : "";
  const location = window.ClimaLocation.createActiveCity(query, country);
  if (location.status !== "location") return false;

  closeSearchHistoryModal(true);
  void getWeather(query, {
    location,
    locationLabel: label,
    locationCountry: country,
    showErrors: false,
  });
  return true;
}

function renderSearchHistory() {
  const historyList = document.querySelector("#search-history-list");
  if (!historyList) return;

  const searches = getSavedSearches();
  historyList.innerHTML = "";

  if (searches.length === 0) {
    const emptyState = document.createElement("p");
    emptyState.className = "history-empty";
    emptyState.textContent = "No recent searches yet.";
    historyList.appendChild(emptyState);
    return;
  }

  searches.forEach(function (search) {
    const item = document.createElement("button");
    item.type = "button";
    item.className = "history-item";

    const info = document.createElement("div");
    info.className = "location-info";
    const iconContainer = document.createElement("span");
    iconContainer.className = "location-icon";
    const icon = document.createElement("i");
    icon.setAttribute("data-lucide", "map-pin");
    iconContainer.appendChild(icon);

    const textContainer = document.createElement("div");
    const cityElement = document.createElement("div");
    cityElement.className = "location-city";
    cityElement.textContent = (search.city || search.display || "Current location").toUpperCase();
    const countryElement = document.createElement("div");
    countryElement.className = "location-country";
    countryElement.textContent =
      typeof search.country === "string" ? search.country : "";
    textContainer.append(cityElement, countryElement);
    info.append(iconContainer, textContainer);
    item.appendChild(info);

    item.setAttribute(
      "aria-label",
      `Select ${search.city || search.display || "Current location"}${search.country ? `, ${search.country}` : ""}`,
    );
    item.addEventListener("click", () => selectRecentSearch(search));

    historyList.appendChild(item);
  });

  if (window.lucide) lucide.createIcons();
}

async function loadPersonalizedDashboardGuidance(weatherData, locationRequest, resolvedLocation = null) {
  const requestId = ++dashboardRecommendationRequestId;
  const aiList = document.querySelector(".ai-list");
  setDashboardRecommendationsLoading();
  if (!aiList) return;

  aiList.textContent = "Updating your recommendations...";

  try {
    const response = await fetch("backend/recommendations/generate.php", {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(locationRequest),
    });
    const result = await response.json();

    if (!response.ok) {
      throw new Error(result.error || "Could not load personalized guidance.");
    }

    if (
      requestId !== dashboardRecommendationRequestId ||
      (resolvedLocation &&
        window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey !== resolvedLocation.requestKey)
    ) return;

    const recommendations = result.recommendations || {};
    const cards = recommendations.cards || {};
    const condition =
      typeof weatherData.description === "string" && weatherData.description.trim()
        ? weatherData.description.trim()
        : typeof weatherData.condition === "string"
          ? weatherData.condition.trim()
          : "";
    const clothingSummary = dashboardRecommendationSentence(cards.clothing, "clothing");
    const rainSummary = dashboardRecommendationSentence(cards.rain, "rain");
    const outdoorSummary = dashboardRecommendationSentence(cards.outdoor, "outdoor");

    setText("#wear-recommendation", clothingSummary);
    setText("#umbrella-recommendation", rainSummary);
    setText("#outdoor-recommendation", outdoorSummary);

    // The Dashboard keeps one sentence per topic; detailed evidence remains on the full recommendation pages.
    const temperature = getFiniteWeatherNumber(weatherData.temperature);
    const conditionText = condition ? formatCondition(condition).toLowerCase() : "";
    let nowDescription = "Current weather information is unavailable.";
    if (conditionText && temperature !== null) {
      nowDescription = `Current conditions are ${conditionText}, with a temperature of ${formatWeatherTemperature(temperature)}.`;
    } else if (conditionText) {
      nowDescription = `Current conditions are ${conditionText}.`;
    } else if (temperature !== null) {
      nowDescription = `It is ${formatWeatherTemperature(temperature)} right now.`;
    }
    const items = [
      {
        label: "Now",
        text: nowDescription,
      },
      { label: "Wear", text: clothingSummary },
      { label: "Rain", text: rainSummary },
      { label: "Plan", text: outdoorSummary },
    ];

    aiList.replaceChildren();
    items.forEach((item) => {
      const listItem = document.createElement("li");
      const label = document.createElement("span");
      const summary = document.createElement("span");
      label.className = "ai-list-label";
      summary.className = "ai-list-summary";
      label.textContent = item.label;
      summary.textContent = item.text;
      listItem.append(label, summary);
      aiList.appendChild(listItem);
    });
  } catch (error) {
    if (
      requestId !== dashboardRecommendationRequestId ||
      (resolvedLocation &&
        window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey !== resolvedLocation.requestKey)
    ) return;

    console.error("Could not load personalized dashboard guidance:", error);
    setDashboardRecommendationsUnavailable("Recommendations are temporarily unavailable. Please try again.");
  }
}

function dashboardRecommendationSentence(card, category) {
  const unavailableSentences = {
    clothing: "Clothing guidance is unavailable today.",
    rain: "Rain information is unavailable today.",
    outdoor: "Outdoor forecast guidance is unavailable today.",
  };
  const fallback = unavailableSentences[category] || "Weather guidance is unavailable today.";
  const title = card && typeof card.title === "string" ? card.title.trim() : "";
  const normalizedTitle = title.toLowerCase();
  const conciseRainSentences = {
    "no rain indicated": "The forecast does not currently indicate rain.",
    "low rain likelihood": "Rain looks unlikely, though the forecast can change.",
    "rain forecast information conflicts": "The rain forecast is unclear, so check again later.",
  };

  // Keep unavailable states honest and use the rule-produced detail when it contains useful advice.
  if (!title || /unavailable/i.test(title)) return fallback;
  if (category === "rain" && conciseRainSentences[normalizedTitle]) {
    return conciseRainSentences[normalizedTitle];
  }

  const detail = card && typeof card.detail === "string" ? card.detail.trim() : "";
  if (!detail) return `${title.replace(/[.!?]+$/, "")}.`;

  const sentenceEnd = detail.search(/[.!?](?:\s|$)/);
  const firstSentence = sentenceEnd >= 0 ? detail.slice(0, sentenceEnd + 1) : detail;
  return firstSentence.length <= 180 ? firstSentence : `${title.replace(/[.!?]+$/, "")}.`;
}

function setDashboardRecommendationsLoading(invalidatePending = false) {
  // New weather requests invalidate older recommendation responses for another location.
  if (invalidatePending) dashboardRecommendationRequestId += 1;
  setText("#wear-recommendation", "Waiting for weather...");
  setText("#umbrella-recommendation", "Waiting for weather...");
  setText("#outdoor-recommendation", "Waiting for weather...");

  const aiList = document.querySelector(".ai-list");
  if (aiList) aiList.textContent = "Updating your recommendations...";
}

function setDashboardRecommendationsUnavailable(message) {
  // Replace loading copy after either weather or recommendation requests fail.
  const unavailableText = message || "Recommendations are unavailable right now.";
  setText("#wear-recommendation", unavailableText);
  setText("#umbrella-recommendation", unavailableText);
  setText("#outdoor-recommendation", unavailableText);

  const aiList = document.querySelector(".ai-list");
  if (aiList) {
    aiList.textContent =
      `Personalized guidance is unavailable. ${unavailableText}`;
  }
}
