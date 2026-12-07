let isRecommendationsLoading = false;
let recommendationsRequestId = 0;
let recommendationsController = null;
let recommendationsWeatherKey = null;

// Run this code after the recommendations page has fully loaded.
document.addEventListener("DOMContentLoaded", async () => {
  // Find the Refresh recommendations button.
  const loadButton = document.querySelector("#load-recommendations-btn");

  // Attach click listener if button exists
  if (loadButton) {
    loadButton.addEventListener("click", async () => {
      await loadRecommendationsFromPython();
    });
  }

  window.addEventListener("clima:active-location-changed", handleRecommendationLocationChange);
  window.addEventListener("storage", (event) => {
    if (event.key === "climaActiveLocation" || event.key === "climaUser") {
      handleRecommendationLocationChange();
    }
  });

  // Render Lucide icons.
  if (window.lucide) lucide.createIcons();

  // Automatically load recommendations when the page opens.
  // The isRecommendationsLoading guard prevents duplicate initialization.
  await loadRecommendationsFromPython();
});

function resolveRecommendationLocation(user) {
  return window.ClimaLocation.resolve(user);
}

function handleRecommendationLocationChange() {
  recommendationsRequestId += 1;
  if (recommendationsController) recommendationsController.abort();
  recommendationsController = null;
  isRecommendationsLoading = false;
  const loadButton = document.querySelector("#load-recommendations-btn");
  if (loadButton) loadButton.disabled = false;
  clearRecommendationCards();
  clearRecommendationWeatherCard("--");
  recommendationsWeatherKey = null;
  void loadRecommendationsFromPython();
}

function restartIfLocationChanged(requestId, requestKey, fallbackUser) {
  if (requestId !== recommendationsRequestId) return false;
  if (!requestKey) return false;
  if (isCurrentRecommendationRequest(requestId, requestKey, fallbackUser)) return false;
  handleRecommendationLocationChange();
  return true;
}

function isCurrentRecommendationRequest(requestId, requestKey, fallbackUser) {
  if (requestId !== recommendationsRequestId) return false;
  const latestUser = typeof window.getClimaUser === "function"
    ? window.getClimaUser()
    : fallbackUser;
  return window.ClimaLocation.resolve(latestUser).requestKey === requestKey;
}

// Both provider weather and the location-only recommendation POST share this resolved identity.
async function loadRecommendationsFromPython() {
  if (isRecommendationsLoading) return;
  isRecommendationsLoading = true;
  const requestId = ++recommendationsRequestId;
  const controller = new AbortController();
  recommendationsController = controller;

  const loadButton = document.querySelector("#load-recommendations-btn");
  let weatherLoaded = false;
  let requestKey = "";
  let user = null;

  try {
    if (loadButton) loadButton.disabled = true;
    clearRecommendationCards();
    setRecommendationStatus("Updating your recommendations...");

    user =
      typeof requireClimaAuth === "function" ? await requireClimaAuth() : null;
    if (!user) return;

    const locationInfo = resolveRecommendationLocation(user);
    requestKey = locationInfo.requestKey;
    if (locationInfo.status !== "location") {
      clearRecommendationWeatherCard("No location selected");
      setRecommendationStatus(
        locationInfo.status === "unavailable"
          ? "The selected location is unavailable. Choose a valid location on the Dashboard."
          : "Select a location to receive personalized recommendations.",
      );
      return;
    }
    if (recommendationsWeatherKey !== locationInfo.requestKey) {
      clearRecommendationWeatherCard("Loading weather...");
    }
    const targetLocationDisplay = locationInfo.display;

    const weatherQuery = window.ClimaLocation.weatherParams(locationInfo);
    if (!weatherQuery) throw new Error("location_unavailable");
    const weatherResponse = await fetch(`api.php?${weatherQuery.toString()}`, {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
      signal: controller.signal,
    });
    const weatherData = await weatherResponse.json();
    if (!weatherResponse.ok) throw new Error("weather_unavailable");
    if (restartIfLocationChanged(requestId, requestKey, user)) return;
    if (requestId !== recommendationsRequestId) return;

    updateRecommendationWeatherCard(weatherData, targetLocationDisplay);
    weatherLoaded = true;
    recommendationsWeatherKey = requestKey;

    const recommendationResponse = await fetch("backend/recommendations/generate.php", {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
      },
      credentials: "include",
      body: JSON.stringify(window.ClimaLocation.recommendationPayload(locationInfo)),
      signal: controller.signal,
    });
    const recommendationResult = await recommendationResponse.json();
    if (!recommendationResponse.ok) throw new Error("recommendation_unavailable");
    if (restartIfLocationChanged(requestId, requestKey, user)) return;
    if (requestId !== recommendationsRequestId) return;

    if (!recommendationResult || !recommendationResult.recommendations) {
      throw new Error("recommendation_unavailable");
    }
    updateRecommendationCards(recommendationResult.recommendations);
    setRecommendationStatus("Your recommendations are up to date.");
  } catch (error) {
    if (error?.name === "AbortError") return;
    if (requestId !== recommendationsRequestId) return;
    if (requestKey && restartIfLocationChanged(requestId, requestKey, user)) return;
    if (requestKey && !isCurrentRecommendationRequest(requestId, requestKey, user)) return;
    if (!weatherLoaded) {
      clearRecommendationWeatherCard("Weather information is unavailable");
      recommendationsWeatherKey = null;
    }
    clearRecommendationCards();
    setRecommendationStatus("Recommendations are temporarily unavailable. Please try again.");
  } finally {
    if (requestId === recommendationsRequestId) {
      isRecommendationsLoading = false;
      recommendationsController = null;
      if (loadButton) loadButton.disabled = false;
      if (window.lucide) lucide.createIcons();
    }
  }
}


// Update the top weather summary card using data from api.php.
function updateRecommendationWeatherCard(data, userLocation) {
  const condition = getRecommendationCondition(data);
  const description = getRecommendationCondition({ condition: data.description });
  const conditionLabel = condition
    ? formatConditionLabel(condition, description || "")
    : "Condition unavailable";

  const temperature = readRecommendationMeasurement(data.temperature);
  const feelsLike = readRecommendationMeasurement(data.feelsLike);
  const humidity = readRecommendationMeasurement(data.humidity, 0, 100);
  const windSpeed = readRecommendationMeasurement(data.windSpeed, 0);
  const temperatureText = temperature === null ? "--°C" : `${Math.round(temperature)}°C`;
  const feelsLikeText = feelsLike === null ? "--°C" : `${Math.round(feelsLike)}°C`;
  const humidityText = humidity === null ? "--%" : `${Math.round(humidity)}%`;
  const windText = windSpeed === null ? "-- m/s" : `${windSpeed} m/s`;

  // Use provider labels when present, while retaining the selected label for coordinate-only results.
  const resolvedCity = typeof data.city === "string" && data.city.trim()
    ? data.city.trim()
    : getCityFromLocation(userLocation);
  const resolvedCountry = typeof data.country === "string" ? data.country.trim() : "";
  const locationLabel = resolvedCity && resolvedCountry
    ? `${resolvedCity}, ${resolvedCountry}`
    : resolvedCity || userLocation || "Selected location";

  // Update location, temperature, and condition.
  setText("#recommendation-location", locationLabel);
  setText("#recommendation-temperature", temperatureText);
  setText("#recommendation-condition", conditionLabel);

  // Update weather detail sentence.
  setText(
    "#recommendation-weather-detail",
    `Feels like ${feelsLikeText} • Humidity ${humidityText} • Wind ${windText}`
  );

  // Update weather metrics.
  setText("#recommendation-humidity", humidityText);
  setText("#recommendation-wind", windText);
  setText("#recommendation-feels-like", feelsLikeText);

  // Update weather icon.
  const iconWrapper = document.querySelector("#recommendation-weather-icon");

  if (iconWrapper) {
    iconWrapper.innerHTML = `<i data-lucide="${getWeatherIcon(condition || "")}"></i>`;
  }
}

function clearRecommendationWeatherCard(locationMessage) {
  const isLoading = typeof locationMessage === "string" && /^loading/i.test(locationMessage);
  setText("#recommendation-location", locationMessage);
  setText("#recommendation-temperature", "--°C");
  setText("#recommendation-condition", isLoading ? "Loading weather..." : "Weather information is unavailable");
  setText(
    "#recommendation-weather-detail",
    isLoading ? "Updating weather details..." : "Weather details will appear when available.",
  );
  setText("#recommendation-humidity", "--%");
  setText("#recommendation-wind", "-- m/s");
  setText("#recommendation-feels-like", "--°C");
  const icon = document.querySelector("#recommendation-weather-icon");
  if (icon) icon.innerHTML = '<i data-lucide="cloud-off"></i>';
}

function clearRecommendationCards() {
  const unavailable = "Recommendation unavailable with the current information.";
  setText("#assistant-recommendation-text", unavailable);
  setText("#wear-recommendation-page", "Clothing");
  setText("#wear-recommendation-detail", unavailable);
  setText("#wear-recommendation-reason", unavailable);
  setText("#umbrella-recommendation-page", "Rain");
  setText("#umbrella-recommendation-detail", unavailable);
  setText("#umbrella-recommendation-reason", unavailable);
  setText("#outdoor-recommendation-page", "Outdoor plans");
  setText("#outdoor-recommendation-detail", unavailable);
  setText("#outdoor-recommendation-reason", unavailable);
  setText("#focus-recommendation-page", "Weather focus");
  setText("#focus-recommendation-detail", unavailable);
  setText("#focus-recommendation-reason", unavailable);
  ["#reason-temperature", "#reason-rain", "#reason-profile", "#reason-humidity"]
    .forEach((selector) => setText(selector, unavailable));
  setText("#personalized-explanation", unavailable);
}

// Render only finite numeric values; a legitimate zero remains a measurement.
function readRecommendationMeasurement(value, minimum = null, maximum = null) {
  if (typeof value !== "number" || !Number.isFinite(value)) return null;
  if (minimum !== null && value < minimum) return null;
  if (maximum !== null && value > maximum) return null;
  return value;
}

function getRecommendationCondition(data) {
  for (const candidate of [data.condition, data.description]) {
    if (typeof candidate !== "string") continue;
    const value = candidate.trim();
    if (value && !["unknown", "unavailable", "none", "null"].includes(value.toLowerCase())) {
      return value;
    }
  }
  return null;
}


// Display Python recommendation result on the page.
function updateRecommendationCards(recommendations) {
  if (!recommendations || typeof recommendations !== "object" || Array.isArray(recommendations)) {
    clearRecommendationCards();
    return;
  }

  const cards = recommendations.cards || {};
  const reasons = recommendations.reasons || {};

  const clothing = cards.clothing || {};
  const rain = cards.rain || {};
  const outdoor = cards.outdoor || {};
  const focus = cards.focus || {};
  const unavailable = "Recommendation unavailable with the current information.";

  // Assistant summary.
  setText(
    "#assistant-recommendation-text",
    recommendations.assistant || unavailable
  );

  // Clothing card.
  setText("#wear-recommendation-page", clothing.title || "Clothing");
  setText("#wear-recommendation-detail", clothing.detail || unavailable);
  setText("#wear-recommendation-reason", clothing.reason || unavailable);

  // Rain preparation card.
  setText("#umbrella-recommendation-page", rain.title || "Rain");
  setText("#umbrella-recommendation-detail", rain.detail || unavailable);
  setText("#umbrella-recommendation-reason", rain.reason || unavailable);

  // Outdoor activity card.
  setText("#outdoor-recommendation-page", outdoor.title || "Outdoor plans");
  setText("#outdoor-recommendation-detail", outdoor.detail || unavailable);
  setText("#outdoor-recommendation-reason", outdoor.reason || unavailable);

  // Profile-based weather guidance card.
  setText("#focus-recommendation-page", focus.title || "Weather focus");
  setText("#focus-recommendation-detail", focus.detail || unavailable);
  setText("#focus-recommendation-reason", focus.reason || unavailable);

  // Bottom explanation section.
  setText("#reason-temperature", reasons.temperature || clothing.reason || unavailable);
  setText("#reason-rain", reasons.rain || rain.reason || unavailable);
  setText("#reason-profile", reasons.profile || outdoor.profileReason || unavailable);
  setText("#reason-humidity", reasons.humidity || unavailable);

  // Final explanation paragraph.
  setText(
    "#personalized-explanation",
    recommendations.explanation || unavailable
  );
}


// Get only the city name from a saved location label.
function getCityFromLocation(location) {
  return String(location || "")
    .split(",")[0]
    .trim();
}


// Choose a Lucide icon based on the weather condition.
function getWeatherIcon(condition) {
  const normalized = String(condition || "").toLowerCase();

  if (normalized.includes("thunder")) return "cloud-lightning";
  if (normalized.includes("drizzle")) return "cloud-drizzle";
  if (normalized.includes("rain")) return "cloud-rain";
  if (normalized.includes("snow")) return "cloud-snow";
  if (normalized.includes("wind")) return "wind";
  if (normalized.includes("mist")) return "droplets";
  if (normalized.includes("fog") || normalized.includes("haze")) return "cloud-fog";
  if (normalized.includes("cloud")) return "cloud";
  if (normalized.includes("clear") || normalized.includes("sun")) return "sun";

  return "cloud";
}


// Format condition text nicely.
function formatConditionLabel(condition, description = "") {
  const text = description || condition || "Unknown";

  return String(text)
    .split(" ")
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
    .join(" ");
}


// Safely update text content on the page.
function setText(selector, value) {
  const element = document.querySelector(selector);

  if (element) {
    element.textContent = value;
  }
}


// Show a message under the weather card.
function setRecommendationStatus(message) {
  setText("#recommendations-status", message);
}
