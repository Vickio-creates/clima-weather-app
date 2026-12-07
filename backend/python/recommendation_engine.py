import json
import math
import sys
from datetime import date


RAIN_PROBABILITY_CONCERN_THRESHOLD = 40


# Read JSON input sent from PHP.
def read_input():
    try:
        raw_data = sys.stdin.read()

        if not raw_data:
            return {}

        return json.loads(raw_data)
    except Exception:
        return {}


def _read_measurement(weather, name, minimum=None, maximum=None):
    """Return a numeric observation and its availability state without coercion."""
    if not isinstance(weather, dict) or name not in weather:
        return None, "missing"

    value = weather[name]
    if value is None:
        return None, "null"
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return None, "invalid"

    try:
        if not math.isfinite(value):
            return None, "invalid"
    except (OverflowError, TypeError, ValueError):
        return None, "invalid"

    if minimum is not None and value < minimum:
        return None, "invalid"
    if maximum is not None and value > maximum:
        return None, "invalid"

    return value, None


def _read_condition(weather, name):
    """Treat absent, malformed, and explicit unknown condition labels as unavailable."""
    if not isinstance(weather, dict) or name not in weather:
        return None, "missing"

    value = weather[name]
    if value is None:
        return None, "null"
    if not isinstance(value, str):
        return None, "invalid"

    value = value.strip()
    if not value or value.casefold() in {"unknown", "unavailable", "none", "null"}:
        return None, "unknown"
    if len(value) > 100:
        return None, "invalid"

    return value, None


def _issue_description(name, issue):
    labels = {
        "temperature": "temperature",
        "feelsLike": "feels-like temperature",
        "humidity": "humidity",
        "windSpeed": "wind speed",
        "condition": "weather condition",
        "precipitationProbability": "precipitation probability",
        "rainAmount": "rainfall amount",
        "sameDayForecast": "same-day forecast",
    }
    label = labels.get(name, name)
    descriptions = {
        "missing": f"no {label} measurement was provided",
        "null": f"the {label} measurement was unavailable",
        "invalid": f"the {label} measurement was invalid",
        "unknown": f"a reliable {label} was not provided",
        "sameDayForecast": "no forecast record matched the location's local date",
    }
    return descriptions.get(issue, f"a valid {label} measurement was not provided")


def _unavailable_advice(category, missing, include_items=False):
    """Keep the existing card contract while explaining which evidence is absent."""
    problems = [
        _issue_description(name, issue)
        for name, issue in missing.items()
        if issue
    ]
    explanation = " and ".join(problems) or "required weather information was unavailable"
    result = {
        "title": f"{category} guidance unavailable",
        "detail": f"{category} guidance is unavailable because {explanation}.",
        "reason": f"No recommendation was generated without the required evidence: {explanation}.",
    }
    if include_items:
        result["items"] = []
    return result


# These conversion helpers remain for the Assistant's shared imports. Their default
# is now missing, so invalid data cannot silently become a measurement.
def to_int(value, default=None):
    number, issue = _read_measurement({"value": value}, "value")
    if issue:
        return default
    try:
        return int(round(number))
    except (OverflowError, TypeError, ValueError):
        return default


def to_float(value, default=None):
    number, issue = _read_measurement({"value": value}, "value")
    return default if issue else float(number)


# Check if a saved preference list contains a specific value.
def has_preference(preference_list, value):
    if not isinstance(preference_list, list):
        return False

    return any(
        str(item).lower() == str(value).lower()
        for item in preference_list
    )


def is_valid_precipitation_probability(value):
    """Accept only finite percentages reported within the provider's 0–100 range."""
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return False
    try:
        return math.isfinite(value) and 0 <= value <= 100
    except (OverflowError, TypeError, ValueError):
        return False


def is_valid_rain_amount(value):
    """Accept only finite, non-negative precipitation amounts reported by the forecast."""
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return False
    try:
        return math.isfinite(value) and value >= 0
    except (OverflowError, TypeError, ValueError):
        return False


def is_rain_probability_significant(value):
    """Use the assistant's existing 40% boundary for a notable rain possibility."""
    return (
        is_valid_precipitation_probability(value)
        and value >= RAIN_PROBABILITY_CONCERN_THRESHOLD
    )


# Mist alone is not treated as confirmed precipitation for recommendation rules.
def is_rainy_condition(condition):
    condition = str(condition or "").lower()

    rainy_words = [
        "rain",
        "drizzle",
        "thunderstorm",
        "snow",
        "shower"
    ]

    return any(word in condition for word in rainy_words)


def is_forecast_rain_condition(condition):
    """Identify forecast conditions that specifically describe rain."""
    condition_text = str(condition or "").lower()
    rain_words = ("rain", "drizzle", "thunderstorm", "shower")
    return any(word in condition_text for word in rain_words)


def is_forecast_precipitation_condition(condition):
    """Identify forecast conditions that directly describe falling precipitation."""
    condition_text = str(condition or "").lower()
    precipitation_words = ("snow", "sleet", "hail")
    return is_forecast_rain_condition(condition_text) or any(
        word in condition_text for word in precipitation_words
    )


def classify_forecast_rain(condition, precipitation_probability=None, rain_amount=None):
    """Classify one forecast record using the evidence already used for rain advice."""
    probability_valid = is_valid_precipitation_probability(precipitation_probability)
    amount_valid = is_valid_rain_amount(rain_amount)
    amount_indicates_rain = amount_valid and rain_amount > 0
    forecast_wet_condition = is_forecast_precipitation_condition(condition)

    if probability_valid and precipitation_probability == 0 and (forecast_wet_condition or amount_indicates_rain):
        return "conflicting"
    if probability_valid and precipitation_probability == 0:
        return "unlikely"
    if (
        probability_valid
        and not forecast_wet_condition
        and not amount_indicates_rain
        and not is_rain_probability_significant(precipitation_probability)
    ):
        return "unlikely"
    if (
        forecast_wet_condition
        or amount_indicates_rain
        or is_rain_probability_significant(precipitation_probability)
    ):
        return "indicated"
    return "unavailable"


def _is_iso_local_date(value):
    """Accept only a real local calendar date supplied with the cached forecast."""
    if not isinstance(value, str):
        return False
    try:
        return date.fromisoformat(value).isoformat() == value
    except ValueError:
        return False


# Format weather condition text nicely.
def format_condition(condition):
    return str(condition or "Unknown").title()


def _clothing_result(title, detail, reason, items):
    """Keep the existing card fields while adding reusable, neutral clothing items."""
    return {
        "title": title,
        "detail": detail,
        "reason": reason,
        "items": items,
    }


# Create clothing recommendation.
def get_clothing_advice(
    temperature,
    condition,
    clothing_preferences,
    weather_sensitivities=None,
    temperature_issue=None,
):
    rainy = is_rainy_condition(condition)

    prefers_waterproof = has_preference(clothing_preferences, "Waterproof")
    prefers_warm = has_preference(clothing_preferences, "Warm Clothing")
    prefers_light = has_preference(clothing_preferences, "Light Clothing")
    cold_sensitive = has_preference(weather_sensitivities, "Sensitive to Cold")
    heat_sensitive = has_preference(weather_sensitivities, "Sensitive to Heat")

    # Rain and waterproof preference get priority.
    if rainy and prefers_waterproof:
        return _clothing_result(
            "Waterproof outfit",
            "Rainy or wet conditions are possible, so waterproof clothing is a good choice.",
            "Rain is detected and your profile includes waterproof clothing.",
            [{"category": "outerwear", "label": "a waterproof jacket or coat"}],
        )

    if temperature is None:
        return _unavailable_advice(
            "Clothing",
            {"temperature": temperature_issue or "missing"},
            include_items=True,
        )

    if temperature <= 12 and cold_sensitive:
        return _clothing_result(
            "Extra warmth recommended",
            "Based on your cold sensitivity, an extra layer may feel more comfortable.",
            f"The temperature is {temperature}°C and your profile notes cold sensitivity.",
            [
                {"category": "outerwear", "label": "a warm jacket"},
                {"category": "layers", "label": "an extra warm layer"},
                {"category": "lower_body", "label": "comfortable trousers or another preferred lower-body option"},
                {"category": "footwear", "label": "closed shoes"},
            ],
        )

    if temperature >= 24 and heat_sensitive:
        return _clothing_result(
            "Light clothing recommended",
            "Based on your heat sensitivity, lighter clothing may feel more comfortable.",
            f"The temperature is {temperature}°C and your profile notes heat sensitivity.",
            [
                {"category": "main_clothing", "label": "a light, breathable top"},
                {"category": "lower_body", "label": "lightweight trousers or another comfortable lower-body option"},
            ],
        )

    # Cold weather and warm clothing preference.
    if temperature <= 10 and prefers_warm:
        return _clothing_result(
            "Warm clothing recommended",
            "The temperature is low, so warm clothing will help you stay comfortable.",
            f"{temperature}°C is cold, and your profile includes warm clothing.",
            [
                {"category": "outerwear", "label": "a warm jacket"},
                {"category": "layers", "label": "a warm mid-layer"},
                {"category": "lower_body", "label": "comfortable trousers or another preferred lower-body option"},
                {"category": "footwear", "label": "closed shoes"},
            ],
        )

    # Warm weather and light clothing preference.
    if temperature >= 24 and prefers_light:
        return _clothing_result(
            "Light clothing recommended",
            "The weather is warm, so light clothing is more comfortable.",
            f"{temperature}°C is warm, and your profile includes light clothing.",
            [
                {"category": "main_clothing", "label": "a lightweight top"},
                {"category": "lower_body", "label": "lightweight trousers or another comfortable lower-body option"},
            ],
        )

    # General temperature-based recommendation.
    if temperature <= 0:
        return _clothing_result(
            "Heavy coat and layers",
            "Very cold weather requires strong protection from the cold.",
            f"{temperature}°C is very cold, so heavy layers are recommended.",
            [
                {"category": "outerwear", "label": "a heavy coat"},
                {"category": "layers", "label": "warm layers"},
                {"category": "lower_body", "label": "comfortable trousers or another preferred lower-body option"},
                {"category": "footwear", "label": "closed shoes"},
            ],
        )

    if temperature <= 10:
        return _clothing_result(
            "Warm jacket",
            "A warm jacket is recommended for low temperatures.",
            f"{temperature}°C is cold enough to need a warm jacket.",
            [
                {"category": "outerwear", "label": "a warm jacket"},
                {"category": "lower_body", "label": "comfortable trousers or another preferred lower-body option"},
                {"category": "footwear", "label": "closed shoes"},
            ],
        )

    if temperature <= 20:
        return _clothing_result(
            "Light layers",
            "A light layer should feel comfortable in these mild conditions.",
            f"{temperature}°C feels mild and comfortable.",
            [
                {"category": "outerwear", "label": "a light jacket or cardigan"},
                {"category": "lower_body", "label": "comfortable trousers or another preferred lower-body option"},
                {"category": "footwear", "label": "comfortable everyday footwear"},
            ],
        )

    if temperature <= 28:
        return _clothing_result(
            "T-shirt or light outfit",
            "The temperature is warm, so lighter clothing should be comfortable.",
            f"{temperature}°C is warm, so light clothing is suitable.",
            [
                {"category": "main_clothing", "label": "a T-shirt or other light top"},
                {"category": "lower_body", "label": "comfortable trousers or another preferred lower-body option"},
                {"category": "footwear", "label": "comfortable everyday footwear"},
            ],
        )

    return _clothing_result(
        "Light breathable clothing",
        "Hot weather can feel uncomfortable, so breathable clothing is recommended.",
        f"{temperature}°C is hot, so breathable clothing helps reduce heat discomfort.",
        [
            {"category": "main_clothing", "label": "a breathable, lightweight top"},
            {"category": "lower_body", "label": "lightweight trousers or another comfortable lower-body option"},
            {"category": "footwear", "label": "comfortable everyday footwear"},
        ],
    )


# Create rain preparation recommendation.
def get_rain_advice(
    condition,
    clothing_preferences,
    weather_focus,
    weather_sensitivities=None,
    precipitation_probability=None,
    is_forecast=False,
    rain_amount=None,
):
    rainy = is_rainy_condition(condition)

    prefers_waterproof = has_preference(clothing_preferences, "Waterproof")
    rain_focus_enabled = has_preference(weather_focus, "Rain Alerts")
    rain_sensitive = has_preference(weather_sensitivities, "Sensitive to Rain")
    snow_sensitive = has_preference(weather_sensitivities, "Sensitive to Snow")

    # Forecast probability is optional so existing current-weather callers keep their original decisions.
    if is_forecast or precipitation_probability is not None or rain_amount is not None:
        forecast_state = classify_forecast_rain(
            condition,
            precipitation_probability,
            rain_amount,
        )

        # Conflicting provider fields should be reported without turning them into confident advice.
        if forecast_state == "conflicting":
            return {
                "title": "Rain forecast information conflicts",
                "detail": (
                    "The forecast lists wet weather or rain but also gives a 0% chance. "
                    "Those details do not agree, so check the forecast again closer to the time."
                ),
                "reason": "The selected forecast condition or rain amount disagrees with its zero probability."
            }

        if (
            forecast_state == "unlikely"
            and is_valid_precipitation_probability(precipitation_probability)
            and precipitation_probability == 0
        ):
            return {
                "title": "No rain indicated",
                "detail": "Rain looks unlikely with a 0% forecast chance, though forecasts can change.",
                "reason": "The selected forecast record reports zero precipitation probability."
            }

        if forecast_state == "unlikely":
            return {
                "title": "Low rain likelihood",
                "detail": (
                    f"Rain looks unlikely with a {precipitation_probability:g}% forecast chance, "
                    "though conditions can change."
                ),
                "reason": "The selected forecast reports a probability below the existing 40% concern threshold."
            }

        if forecast_state == "unavailable":
            return {
                "title": "Rain information unavailable",
                "detail": "This forecast does not include enough rain information for tailored precautions.",
                "reason": "No wet condition, positive rain amount, or significant valid probability is available."
            }

        if prefers_waterproof:
            return {
                "title": "Waterproof protection may help",
                "detail": (
                    "Given your waterproof-clothing preference, a waterproof layer may be a practical option."
                ),
                "reason": "Forecast rain risk is combined with the saved waterproof clothing preference."
            }

        if rain_sensitive or ("snow" in str(condition or "").lower() and snow_sensitive):
            return {
                "title": "Wet-weather sensitivity noted",
                "detail": (
                    "Given your saved weather sensitivity, a covered route or waterproof layer "
                    "may feel more comfortable if wet weather develops."
                ),
                "reason": "The selected forecast indicates wet weather and the profile records a matching sensitivity."
            }

        if rain_focus_enabled:
            return {
                "title": "Rain focus active",
                "detail": "With Rain Alerts in your saved preferences, carrying an umbrella may be useful.",
                "reason": "Forecast rain risk is combined with the saved Rain Alerts preference."
            }

        return {
            "title": "Rain precaution",
            "detail": "Bringing an umbrella may be useful.",
            "reason": "The selected forecast indicates wet weather."
        }

    if rainy and prefers_waterproof:
        return {
            "title": "Use waterproof protection",
            "detail": "Rainy or wet weather is detected, and your profile includes waterproof clothing.",
            "reason": "Rain is detected and your saved clothing preference includes waterproof protection."
        }

    condition_text = str(condition or "").lower()
    rain_condition = any(
        word in condition_text
        for word in ["rain", "drizzle", "thunderstorm", "shower"]
    )
    snow_condition = "snow" in condition_text

    if (rain_condition and rain_sensitive) or (snow_condition and snow_sensitive):
        return {
            "title": "Plan for wet weather",
            "detail": "Your weather sensitivity is saved, so Clima highlights waterproof clothing or a covered route.",
            "reason": "The current forecast includes wet weather and your profile includes a matching sensitivity."
        }

    if rainy and rain_focus_enabled:
        return {
            "title": "Umbrella recommended",
            "detail": "Rain is detected, and Rain Alerts are enabled in your saved weather preferences.",
            "reason": "Rain is part of your saved weather focus, so Clima highlights rain preparation."
        }

    if rainy:
        return {
            "title": "Umbrella recommended",
            "detail": "Rainy or wet conditions are possible, so carrying an umbrella is a good idea.",
            "reason": "The current weather condition suggests rain or wet weather."
        }

    return {
        "title": "Umbrella not needed now",
        "detail": "Current conditions do not strongly indicate rain.",
        "reason": "No strong indication of rain is detected at the moment."
    }


# Check whether the user's profile suggests outdoor movement.
def has_outdoor_profile(activities, main_activity):
    main_activity = str(main_activity or "").lower()

    return (
        has_preference(activities, "Outdoor Worker")
        or has_preference(activities, "Construction Worker")
        or has_preference(activities, "Athlete")
        or has_preference(activities, "Traveler")
        or has_preference(activities, "Student")
        or "walking" in main_activity
        or "sport" in main_activity
        or "travel" in main_activity
    )


# Create outdoor activity recommendation.
def get_outdoor_advice(
    temperature,
    condition,
    wind_speed,
    humidity,
    activities,
    main_activity,
    measurement_issues=None,
    forecast_rain_state=None,
    forecast_rain_probability=None,
):
    rainy = is_rainy_condition(condition)
    outdoor_profile = has_outdoor_profile(activities, main_activity)
    issues = measurement_issues or {}

    missing = {}
    if not isinstance(condition, str) or not condition.strip() or condition.casefold() == "unknown":
        missing["condition"] = issues.get("condition", "unknown")
    if wind_speed is None:
        missing["windSpeed"] = issues.get("windSpeed", "missing")
    if temperature is None:
        missing["temperature"] = issues.get("temperature", "missing")
    elif temperature >= 28 and humidity is None:
        missing["humidity"] = issues.get("humidity", "missing")

    if forecast_rain_state in {"conflicting", "indicated"} and missing:
        unavailable = _unavailable_advice("Outdoor", missing)
        unavailable["profileReason"] = (
            "Saved activity preferences were retained, but the available measurements "
            "were not sufficient to assess general outdoor conditions."
        )
        return unavailable

    if forecast_rain_state == "conflicting":
        return {
            "title": "Check the forecast before outdoor plans",
            "detail": "The forecast gives conflicting precipitation details, so check updated conditions before planning outdoor time.",
            "reason": "The selected local-day forecast contains precipitation fields that do not agree.",
            "profileReason": "Your saved activity profile is considered, but conflicting forecast evidence limits the advice."
        }

    if forecast_rain_state == "indicated":
        return {
            "title": "Plan outdoor time carefully",
            "detail": "The selected local-day forecast indicates precipitation, so a covered route or flexible outdoor plans may help.",
            "reason": "The same local-day forecast evidence used for rain preparation also indicates precipitation.",
            "profileReason": (
                "Your outdoor profile makes the forecast relevant to daily plans."
                if outdoor_profile
                else "Forecast precipitation is considered for general outdoor movement."
            )
        }

    if forecast_rain_state == "unlikely" and rainy:
        probability_text = (
            f"a {forecast_rain_probability:g}% chance"
            if is_valid_precipitation_probability(forecast_rain_probability)
            else "no rain indicated"
        )
        return {
            "title": "Precipitation observed now; forecast is drier",
            "detail": (
                f"Precipitation is being observed now, although the same-day forecast gives {probability_text}. "
                "Consider current conditions for immediate plans."
            ),
            "reason": "The current observation and the selected local-day forecast describe different time evidence.",
            "profileReason": "Your outdoor profile is considered alongside the current observation and forecast."
        }

    if rainy:
        current_detail = (
            "Precipitation is being observed now, but same-day forecast information is unavailable. "
            "A covered route may be more comfortable for immediate plans."
            if forecast_rain_state == "unavailable"
            else "Precipitation is being observed now, so covered routes or flexible plans may be more comfortable."
        )
        return {
            "title": "Precipitation observed now",
            "detail": current_detail,
            "reason": "The current observation reports precipitation; forecast evidence is described separately when available.",
            "profileReason": (
                "Your profile includes outdoor activity, so Clima considers the current precipitation."
                if outdoor_profile
                else "Your profile is considered together with the current precipitation condition."
            )
        }

    if wind_speed is not None and wind_speed >= 10:
        return {
            "title": "Be careful outdoors",
            "detail": "Wind speed is high, so outdoor activities may feel uncomfortable.",
            "reason": f"{wind_speed} m/s wind may affect outdoor comfort.",
            "profileReason": (
                "Your outdoor profile makes wind conditions more important."
                if outdoor_profile
                else "Wind is considered because it affects daily movement."
            )
        }

    if temperature is not None and humidity is not None and temperature >= 28 and humidity >= 75:
        return {
            "title": "Keep activities light",
            "detail": "Warm and humid weather can make outdoor activity tiring.",
            "reason": "High temperature and humidity can increase discomfort.",
            "profileReason": (
                "Your outdoor profile makes heat and humidity more important."
                if outdoor_profile
                else "Clima considers heat and humidity for general comfort."
            )
        }

    if missing:
        unavailable = _unavailable_advice("Outdoor", missing)
        unavailable["profileReason"] = (
            "Saved activity preferences were retained, but the available measurements "
            "were not sufficient to assess general outdoor conditions."
        )
        return unavailable

    if forecast_rain_state == "unavailable":
        return {
            "title": "Outdoor forecast information unavailable",
            "detail": (
                "Current conditions are available, but same-day precipitation forecast information is incomplete. "
                "Current observations alone do not describe the rest of the day."
            ),
            "reason": "No complete same-day precipitation evidence was available for outdoor planning.",
            "profileReason": "Saved activity preferences were retained, but the forecast could not support a full-day assessment."
        }

    if outdoor_profile:
        return {
            "title": "Good for outdoor plans",
            "detail": "The weather looks suitable for your activity profile.",
            "reason": "No strong rain, wind, or heat issue is detected.",
            "profileReason": "Your saved profile includes outdoor activities or walking."
        }

    return {
        "title": "Normal daily conditions",
        "detail": "No major weather issue is detected for general daily movement.",
        "reason": "The current conditions look acceptable for normal movement.",
        "profileReason": "Clima uses your profile activity together with the current weather."
    }


# Create weather focus recommendation.
def get_weather_focus_advice(
    temperature,
    condition,
    wind_speed,
    humidity,
    weather_focus,
    weather_sensitivities=None,
    measurement_issues=None,
):
    issues = measurement_issues or {}
    rainy = is_rainy_condition(condition)

    cold_sensitive = has_preference(weather_sensitivities, "Sensitive to Cold")
    heat_sensitive = has_preference(weather_sensitivities, "Sensitive to Heat")
    rain_sensitive = has_preference(weather_sensitivities, "Sensitive to Rain")
    wind_sensitive = has_preference(weather_sensitivities, "Sensitive to Wind")
    snow_sensitive = has_preference(weather_sensitivities, "Sensitive to Snow")
    pollen_sensitive = has_preference(weather_sensitivities, "Sensitive to Pollen")
    poor_air_sensitive = has_preference(
        weather_sensitivities,
        "Sensitive to Poor Air Quality"
    )

    # Preserve old weather_focus values for existing profiles while new sensitivities
    # use their dedicated field.
    rain_focus = has_preference(weather_focus, "Rain Alerts")
    wind_focus = has_preference(weather_focus, "Strong Wind Alerts")
    air_focus = has_preference(weather_focus, "Air Quality Alerts")

    condition_text = condition.lower() if isinstance(condition, str) else ""

    # With no usable observation, the focus card must not imply that checks found no issue.
    if not condition_text and temperature is None and wind_speed is None and humidity is None:
        missing = {
            "condition": issues.get("condition", "missing"),
            "temperature": issues.get("temperature", "missing"),
            "windSpeed": issues.get("windSpeed", "missing"),
            "humidity": issues.get("humidity", "missing"),
        }
        return _unavailable_advice("Personal weather focus", missing)

    if snow_sensitive and "snow" in condition_text:
        return {
            "title": "Snow sensitivity noted",
            "detail": "Snow is in the forecast; allow extra time and consider suitable footwear.",
            "reason": "Your profile notes snow sensitivity and the current condition includes snow."
        }

    rain_condition = any(
        word in condition_text
        for word in ["rain", "drizzle", "thunderstorm", "shower"]
    )

    if (rain_sensitive and rain_condition) or (rain_focus and rainy):
        if rain_sensitive and rain_condition:
            return {
                "title": "Rain sensitivity noted",
                "detail": "Rain is in the forecast; a covered route or waterproof layer may feel more comfortable.",
                "reason": "Your profile notes rain sensitivity and the current condition is wet."
            }
        return {
            "title": "Rain focus active",
            "detail": "Rain is part of your saved weather focus, so Clima highlights rain preparation.",
            "reason": "Your profile includes Rain Alerts and rainy conditions are detected."
        }

    if (wind_sensitive or wind_focus) and wind_speed is not None and wind_speed >= 10:
        if wind_sensitive:
            return {
                "title": "Wind sensitivity noted",
                "detail": "Wind is strong; a sheltered route may feel more comfortable.",
                "reason": f"Wind speed is {wind_speed} m/s and your profile notes wind sensitivity."
            }
        return {
            "title": "Wind focus active",
            "detail": "Strong wind is part of your saved weather focus, so Clima warns you to be careful.",
            "reason": f"Wind speed is {wind_speed} m/s and Strong Wind Alerts are enabled."
        }

    if cold_sensitive and temperature is not None and temperature <= 12:
        return {
            "title": "Cold sensitivity noted",
            "detail": "An extra layer may feel more comfortable in these conditions.",
            "reason": f"The temperature is {temperature}°C and your profile notes cold sensitivity."
        }

    if heat_sensitive and temperature is not None and temperature >= 24:
        return {
            "title": "Heat sensitivity noted",
            "detail": "Lighter clothing may feel more comfortable in these conditions.",
            "reason": f"The temperature is {temperature}°C and your profile notes heat sensitivity."
        }

    if air_focus and humidity is not None and humidity >= 85:
        return {
            "title": "Air comfort reminder",
            "detail": "Air quality data is limited for now, but high humidity may affect comfort.",
            "reason": f"Humidity is {humidity}%, and your profile includes Air Quality Alerts."
        }

    if pollen_sensitive or poor_air_sensitive:
        return {
            "title": "Environmental forecast unavailable",
            "detail": "Your environmental sensitivities are saved, but current weather data does not include pollen or air-quality forecasts.",
            "reason": "Clima needs pollen or air-quality measurements before it can tailor advice for these sensitivities."
        }

    missing = {}
    if (snow_sensitive or rain_sensitive or rain_focus) and not condition_text:
        missing["condition"] = issues.get("condition", "unknown")
    if (wind_sensitive or wind_focus) and wind_speed is None:
        missing["windSpeed"] = issues.get("windSpeed", "missing")
    if (cold_sensitive or heat_sensitive) and temperature is None:
        missing["temperature"] = issues.get("temperature", "missing")
    if air_focus and humidity is None:
        missing["humidity"] = issues.get("humidity", "missing")

    if missing:
        return _unavailable_advice("Personal weather focus", missing)

    return {
        "title": "No matching condition right now",
        "detail": "Current weather data does not show a condition that matches your saved sensitivities.",
        "reason": "No supported sensitivity-related condition is currently present."
    }


# Create humidity explanation.
def get_humidity_reason(humidity):
    if humidity is None:
        return "Humidity guidance is unavailable because no valid humidity measurement was returned."

    if humidity >= 85:
        return f"{humidity}% humidity is high and may make the air feel heavier."

    if humidity >= 70:
        return f"{humidity}% humidity is moderate to high, so comfort may be slightly affected."

    return f"{humidity}% humidity is comfortable for most daily activities."


# Create a short assistant-style recommendation summary.
def build_assistant_summary(clothing, rain, outdoor, assistant_tone):
    friendly = has_preference(assistant_tone, "Friendly Tone")

    # Use the existing card details directly; adding "is recommended" to titles
    # can repeat their wording and make the summary sound mechanical.
    clothing_text = clothing.get("detail") or clothing.get("title", "Clothing guidance is unavailable.")
    rain_text = rain.get("detail") or rain.get("title", "Rain guidance is unavailable.")
    outdoor_text = outdoor.get("detail") or outdoor.get("title", "Outdoor guidance is unavailable.")

    # Avoid repeating waterproof advice when the selected clothing rule already covers it.
    if "waterproof" in clothing_text.lower() and "waterproof" in rain_text.lower():
        rain_text = ""

    summary = " ".join(
        part.strip()
        for part in (clothing_text, rain_text, outdoor_text)
        if part and part.strip()
    )
    if friendly and summary:
        return f"For today, {summary[0].lower()}{summary[1:]}"
    return summary


# Create the final explanation paragraph.
def build_explanation(
    temperature,
    feels_like,
    condition,
    humidity,
    wind_speed,
    clothing,
    rain,
    outdoor,
    focus,
    assistant_tone,
    measurement_issues=None,
):
    detailed = has_preference(assistant_tone, "Detailed Responses")

    if temperature is not None and feels_like is not None and condition:
        weather_summary = (
            f"The temperature is {temperature}°C, feels like {feels_like}°C, "
            f"with {format_condition(condition)}."
        )
    else:
        facts = []
        if temperature is not None:
            facts.append(f"The temperature is {temperature}°C.")
        if feels_like is not None:
            facts.append(f"It feels like {feels_like}°C.")
        if condition:
            facts.append(f"The current condition is {format_condition(condition)}.")
        weather_summary = " ".join(facts) or "No valid current weather measurements were returned."

    base = (
        f"Clima checked your saved profile and the current weather. {weather_summary} "
        f"The clothing advice is '{clothing['title']}', rain preparation is "
        f"'{rain['title']}', and outdoor guidance is '{outdoor['title']}'."
    )

    issues = measurement_issues or {}
    if any(issues.get(name) for name in ("temperature", "feelsLike", "humidity", "windSpeed", "condition")):
        base += " Some guidance is limited because one or more measurements were unavailable."

    if not detailed:
        return base

    if humidity is not None and wind_speed is not None:
        detail = (
            "The decision also considers humidity, wind speed, saved clothing "
            "preferences, activity profile, and weather sensitivities."
        )
    else:
        detail = (
            "The decision uses available measurements together with saved clothing "
            "preferences, activity profile, and weather sensitivities."
        )
    return f"{base} {detail}"


# Main recommendation engine function.
def generate_recommendations(payload):
    payload = payload if isinstance(payload, dict) else {}
    raw_weather = payload.get("weather", {})
    weather_structure_invalid = not isinstance(raw_weather, dict)
    weather = raw_weather if isinstance(raw_weather, dict) else {}
    raw_user = payload.get("user", {})
    user = raw_user if isinstance(raw_user, dict) else {}

    raw_preferences = user.get("preferences", {})
    preferences = raw_preferences if isinstance(raw_preferences, dict) else {}

    activities = preferences.get("activities", [])
    weather_focus = preferences.get("weatherFocus", [])
    weather_sensitivities = preferences.get("weatherSensitivities", []) or []
    clothing_style = preferences.get("clothingStyle", [])
    assistant_tone = preferences.get("assistantTone", [])

    raw_temperature, temperature_issue = _read_measurement(weather, "temperature")
    raw_feels_like, feels_like_issue = _read_measurement(weather, "feelsLike")
    raw_humidity, humidity_issue = _read_measurement(weather, "humidity", 0, 100)
    wind_speed, wind_issue = _read_measurement(weather, "windSpeed", 0)
    raw_condition, condition_issue = _read_condition(weather, "condition")
    description, description_issue = _read_condition(weather, "description")

    if weather_structure_invalid:
        temperature_issue = feels_like_issue = humidity_issue = wind_issue = "invalid"
        condition_issue = description_issue = "invalid"

    # Keep the API's integer-temperature behavior while leaving missing data as None.
    temperature = to_int(raw_temperature)
    feels_like = to_int(raw_feels_like)
    humidity = to_int(raw_humidity)
    if raw_condition is not None:
        condition = raw_condition
        condition_issue = None
    else:
        condition = description
        if condition is not None:
            condition_issue = None
        else:
            condition_issue = description_issue or condition_issue

    measurement_issues = {
        "temperature": temperature_issue,
        "feelsLike": feels_like_issue,
        "humidity": humidity_issue,
        "windSpeed": wind_issue,
        "condition": condition_issue,
    }
    main_activity = user.get("activity", "Walking")

    clothing = get_clothing_advice(
        temperature,
        condition,
        clothing_style,
        weather_sensitivities,
        temperature_issue,
    )

    daily_forecast = weather.get("dailyForecast")
    local_date = weather.get("localDate")
    today_forecast = None
    if _is_iso_local_date(local_date) and isinstance(daily_forecast, list):
        # Forecasts can begin tomorrow late in the day; only an exact local-date match is used.
        today_forecast = next(
            (
                record for record in daily_forecast
                if isinstance(record, dict) and record.get("date") == local_date
            ),
            None,
        )

    forecast_rain_state = "unavailable"
    forecast_probability = None
    if isinstance(today_forecast, dict):
        forecast_condition, _ = _read_condition(today_forecast, "condition")
        if forecast_condition is None:
            forecast_condition, _ = _read_condition(today_forecast, "description")
        forecast_probability, _ = _read_measurement(
            today_forecast, "precipitationProbability", 0, 100
        )
        forecast_rain_amount, _ = _read_measurement(today_forecast, "rainAmount", 0)
        forecast_rain_state = classify_forecast_rain(
            forecast_condition,
            forecast_probability,
            forecast_rain_amount,
        )
        rain = get_rain_advice(
            forecast_condition,
            clothing_style,
            weather_focus,
            weather_sensitivities,
            precipitation_probability=forecast_probability,
            is_forecast=True,
            rain_amount=forecast_rain_amount,
        )
    elif condition is not None and is_rainy_condition(condition):
        # Current rain supports immediate advice, but it does not replace a missing forecast.
        rain = get_rain_advice(
            condition,
            clothing_style,
            weather_focus,
            weather_sensitivities,
        )
        rain["detail"] = f"{rain['detail']} Same-day forecast information is unavailable."
        rain["reason"] = "Current rain is observed, but no forecast record matches the location's local date."
    else:
        rain_measurement_issues = {
            "precipitationProbability": "missing",
            "rainAmount": "missing",
            "sameDayForecast": "sameDayForecast",
        }
        if condition is None:
            rain_measurement_issues["condition"] = condition_issue or "missing"
        rain = _unavailable_advice(
            "Rain",
            rain_measurement_issues,
        )

    outdoor = get_outdoor_advice(
        temperature,
        condition,
        wind_speed,
        humidity,
        activities,
        main_activity,
        measurement_issues,
        forecast_rain_state=forecast_rain_state,
        forecast_rain_probability=forecast_probability,
    )

    focus = get_weather_focus_advice(
        temperature,
        condition,
        wind_speed,
        humidity,
        weather_focus,
        weather_sensitivities,
        measurement_issues,
    )

    return {
        "assistant": build_assistant_summary(
            clothing,
            rain,
            outdoor,
            assistant_tone
        ),
        "cards": {
            "clothing": clothing,
            "rain": rain,
            "outdoor": outdoor,
            "focus": focus
        },
        "reasons": {
            "temperature": clothing["reason"],
            "rain": rain["reason"],
            "profile": outdoor["profileReason"],
            "humidity": get_humidity_reason(humidity)
        },
        "explanation": build_explanation(
            temperature,
            feels_like,
            condition,
            humidity,
            wind_speed,
            clothing,
            rain,
            outdoor,
            focus,
            assistant_tone,
            measurement_issues,
        )
    }


# Program starts here.
# PHP sends JSON to this Python file through stdin.
# Python returns JSON back to PHP through stdout.
if __name__ == "__main__":
    input_payload = read_input()
    result = generate_recommendations(input_payload)

    print(json.dumps(result, ensure_ascii=False))
