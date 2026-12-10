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


def classify_forecast_precipitation(condition, precipitation_probability=None, rain_amount=None):
    """Classify general forecast precipitation for outdoor guidance."""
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


def classify_forecast_rain(condition, precipitation_probability=None, rain_amount=None):
    """Classify rain only when the forecast contains rain-specific evidence."""
    probability_valid = is_valid_precipitation_probability(precipitation_probability)
    amount_valid = is_valid_rain_amount(rain_amount)
    amount_indicates_rain = amount_valid and rain_amount > 0
    rain_condition = is_forecast_rain_condition(condition)
    snow_condition = any(
        word in str(condition or "").casefold() for word in ("snow", "sleet", "hail")
    )

    if probability_valid and precipitation_probability == 0 and (rain_condition or amount_indicates_rain or snow_condition):
        return "conflicting"
    if rain_condition or amount_indicates_rain:
        return "indicated"
    if probability_valid and precipitation_probability == 0 and not snow_condition:
        return "unlikely"
    # OpenWeather's pop field describes precipitation generally. It cannot by
    # itself establish rainfall, and a snow condition must not become an umbrella cue.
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


def _recommendation_item(visual_id, category, label):
    """Attach a stable visual key to the rule-selected item, not to its wording."""
    return {"category": category, "label": label, "visual_id": visual_id}


def _with_recommendation_items(result, items):
    """Add visual items only when the selected rule already names that protection."""
    annotated = dict(result)
    annotated["items"] = items
    return annotated


def _with_profile_metadata(result, profile_influenced, include_metadata):
    """Attach an internal signal only for callers that need to display profile-led advice."""
    if not include_metadata or not isinstance(result, dict):
        return result
    annotated = dict(result)
    annotated["profile_influenced"] = bool(profile_influenced)
    return annotated


# Create clothing recommendation.
def get_clothing_advice(
    temperature,
    condition,
    clothing_preferences,
    weather_sensitivities=None,
    temperature_issue=None,
    include_profile_metadata=False,
):
    def finish(result, profile_influenced=False):
        return _with_profile_metadata(
            result, profile_influenced, include_profile_metadata
        )

    condition_text = str(condition or "").casefold()
    rainy = is_forecast_rain_condition(condition_text)
    snowy = any(word in condition_text for word in ("snow", "sleet", "hail"))

    prefers_waterproof = has_preference(clothing_preferences, "Waterproof")
    prefers_warm = has_preference(clothing_preferences, "Warm Clothing")
    prefers_light = has_preference(clothing_preferences, "Light Clothing")
    cold_sensitive = has_preference(weather_sensitivities, "Sensitive to Cold")
    heat_sensitive = has_preference(weather_sensitivities, "Sensitive to Heat")

    # Waterproof clothing can apply to rain or snow, but the explanation names the observed condition.
    if (rainy or snowy) and prefers_waterproof:
        wet_description = "Rainy conditions are possible" if rainy else "Snowy conditions are reported"
        wet_reason = "Rain is detected" if rainy else "Snow is reported"
        return finish(_clothing_result(
            "Waterproof outfit",
            f"{wet_description}, so waterproof clothing may be a practical choice.",
            f"{wet_reason} and your profile includes waterproof clothing.",
            [_recommendation_item("waterproof_outerwear", "outerwear", "a waterproof jacket or coat")],
        ), True)

    if temperature is None:
        return finish(_unavailable_advice(
            "Clothing",
            {"temperature": temperature_issue or "missing"},
            include_items=True,
        ))

    if temperature <= 12 and cold_sensitive:
        return finish(_clothing_result(
            "Extra warmth recommended",
            "Based on your cold sensitivity, an extra layer may feel more comfortable.",
            f"The temperature is {temperature}°C and your profile notes cold sensitivity.",
            [
                _recommendation_item("warm_jacket", "outerwear", "a warm jacket"),
                _recommendation_item("thermal_layers", "layers", "an extra warm layer"),
                _recommendation_item("comfortable_trousers", "lower_body", "comfortable trousers or another preferred lower-body option"),
                _recommendation_item("closed_shoes", "footwear", "closed shoes"),
            ],
        ), True)

    if temperature >= 24 and heat_sensitive:
        return finish(_clothing_result(
            "Light clothing recommended",
            "Based on your heat sensitivity, lighter clothing may feel more comfortable.",
            f"The temperature is {temperature}°C and your profile notes heat sensitivity.",
            [
                _recommendation_item("breathable_top", "main_clothing", "a light, breathable top"),
                _recommendation_item("lightweight_trousers", "lower_body", "lightweight trousers or another comfortable lower-body option"),
            ],
        ), True)

    # Cold weather and warm clothing preference.
    if temperature <= 10 and prefers_warm:
        return finish(_clothing_result(
            "Warm clothing recommended",
            "The temperature is low, so warm clothing will help you stay comfortable.",
            f"{temperature}°C is cold, and your profile includes warm clothing.",
            [
                _recommendation_item("warm_jacket", "outerwear", "a warm jacket"),
                _recommendation_item("warm_sweater", "layers", "a warm mid-layer"),
                _recommendation_item("comfortable_trousers", "lower_body", "comfortable trousers or another preferred lower-body option"),
                _recommendation_item("closed_shoes", "footwear", "closed shoes"),
            ],
        ), True)

    # Warm weather and light clothing preference.
    if temperature >= 24 and prefers_light:
        return finish(_clothing_result(
            "Light clothing recommended",
            "The weather is warm, so light clothing is more comfortable.",
            f"{temperature}°C is warm, and your profile includes light clothing.",
            [
                _recommendation_item("lightweight_top", "main_clothing", "a lightweight top"),
                _recommendation_item("lightweight_trousers", "lower_body", "lightweight trousers or another comfortable lower-body option"),
            ],
        ), True)

    # General temperature-based recommendation.
    if temperature <= 0:
        return finish(_clothing_result(
            "Heavy coat and layers",
            "Very cold weather requires strong protection from the cold.",
            f"{temperature}°C is very cold, so heavy layers are recommended.",
            [
                _recommendation_item("heavy_coat", "outerwear", "a heavy coat"),
                _recommendation_item("thermal_layers", "layers", "warm layers"),
                _recommendation_item("comfortable_trousers", "lower_body", "comfortable trousers or another preferred lower-body option"),
                _recommendation_item("closed_shoes", "footwear", "closed shoes"),
            ],
        ))

    if temperature <= 10:
        return finish(_clothing_result(
            "Warm jacket",
            "A warm jacket is recommended for low temperatures.",
            f"{temperature}°C is cold enough to need a warm jacket.",
            [
                _recommendation_item("warm_jacket", "outerwear", "a warm jacket"),
                _recommendation_item("comfortable_trousers", "lower_body", "comfortable trousers or another preferred lower-body option"),
                _recommendation_item("closed_shoes", "footwear", "closed shoes"),
            ],
        ))

    if temperature <= 20:
        return finish(_clothing_result(
            "Light layers",
            "A light layer should feel comfortable in these mild conditions.",
            f"{temperature}°C feels mild and comfortable.",
            [
                _recommendation_item("light_jacket", "outerwear", "a light jacket or cardigan"),
                _recommendation_item("comfortable_trousers", "lower_body", "comfortable trousers or another preferred lower-body option"),
                _recommendation_item("everyday_footwear", "footwear", "comfortable everyday footwear"),
            ],
        ))

    if temperature <= 28:
        return finish(_clothing_result(
            "T-shirt or light outfit",
            "The temperature is warm, so lighter clothing should be comfortable.",
            f"{temperature}°C is warm, so light clothing is suitable.",
            [
                _recommendation_item("t_shirt", "main_clothing", "a T-shirt or other light top"),
                _recommendation_item("comfortable_trousers", "lower_body", "comfortable trousers or another preferred lower-body option"),
                _recommendation_item("everyday_footwear", "footwear", "comfortable everyday footwear"),
            ],
        ))

    return finish(_clothing_result(
        "Light breathable clothing",
        "Hot weather can feel uncomfortable, so breathable clothing is recommended.",
        f"{temperature}°C is hot, so breathable clothing helps reduce heat discomfort.",
        [
            _recommendation_item("breathable_top", "main_clothing", "a breathable, lightweight top"),
            _recommendation_item("lightweight_trousers", "lower_body", "lightweight trousers or another comfortable lower-body option"),
            _recommendation_item("everyday_footwear", "footwear", "comfortable everyday footwear"),
        ],
    ))


# Create rain preparation recommendation.
def get_rain_advice(
    condition,
    clothing_preferences,
    weather_focus,
    weather_sensitivities=None,
    precipitation_probability=None,
    is_forecast=False,
    rain_amount=None,
    include_profile_metadata=False,
):
    def finish(result, profile_influenced=False):
        return _with_profile_metadata(
            result, profile_influenced, include_profile_metadata
        )

    rainy = is_rainy_condition(condition)

    prefers_waterproof = has_preference(clothing_preferences, "Waterproof")
    rain_focus_enabled = has_preference(weather_focus, "Rain Alerts")
    rain_sensitive = has_preference(weather_sensitivities, "Sensitive to Rain")
    snow_sensitive = has_preference(weather_sensitivities, "Sensitive to Snow")

    # Forecast probability is optional so existing current-weather callers keep their original decisions.
    if is_forecast or precipitation_probability is not None or rain_amount is not None:
        condition_text = str(condition or "").casefold()
        rain_specific_condition = is_forecast_rain_condition(condition_text)
        probability_scope = "the available three-hour forecast intervals"
        positive_rain_amount = is_valid_rain_amount(rain_amount) and rain_amount > 0
        snow_condition = any(word in condition_text for word in ("snow", "sleet", "hail"))

        if not rain_specific_condition and not positive_rain_amount and (
            snow_condition or (is_valid_precipitation_probability(precipitation_probability) and precipitation_probability > 0)
        ):
            if is_valid_precipitation_probability(precipitation_probability):
                probability_detail = (
                    f" The highest reported precipitation chance across {probability_scope} is "
                    f"{precipitation_probability:g}%, but this does not specifically identify rain."
                )
            else:
                probability_detail = " Rain-specific probability is unavailable."
            protection = ""
            profile_influenced = False
            if snow_condition and snow_sensitive:
                protection = " Your saved snow sensitivity suggests a covered route or suitable weather protection may feel more comfortable."
                profile_influenced = True
            elif snow_condition and prefers_waterproof:
                protection = " Your waterproof-clothing preference may make a protective layer practical for snow."
                profile_influenced = True
            if snow_condition:
                base_detail = f"The forecast lists {condition_text}, which does not confirm rainfall."
            else:
                base_detail = "The forecast"
            if not snow_condition and is_valid_precipitation_probability(precipitation_probability):
                base_detail = (
                    f"The highest reported precipitation chance across {probability_scope} is "
                    f"{precipitation_probability:g}%, but the forecast does not specifically identify rain."
                )
                probability_detail = ""
            return finish({
                "title": "Rain-specific information unavailable",
                "detail": base_detail + probability_detail + protection,
                "reason": "General precipitation probability or snow conditions do not establish rainfall.",
            }, profile_influenced)

        forecast_state = classify_forecast_rain(
            condition,
            precipitation_probability,
            rain_amount,
        )

        # Conflicting provider fields should be reported without turning them into confident advice.
        if forecast_state == "conflicting":
            return finish({
                "title": "Rain forecast information conflicts",
                "detail": (
                    "The forecast condition describes wet weather but the probability field is 0%. "
                    "Those details do not agree, so check the forecast again closer to the time."
                ),
                "reason": "The selected forecast condition or rain amount disagrees with its zero precipitation probability."
            })

        if (
            forecast_state == "unlikely"
            and is_valid_precipitation_probability(precipitation_probability)
            and precipitation_probability == 0
        ):
            return finish({
                "title": "No rain indicated",
                "detail": (
                    "The highest reported precipitation chance across the available three-hour forecast "
                    "intervals is 0%, so rain is not indicated there; forecasts can change."
                ),
                "reason": "The selected forecast record reports zero precipitation probability."
            })

        if forecast_state == "unlikely":
            return finish({
                "title": "Low rain likelihood",
                "detail": (
                    f"The highest reported precipitation chance across the available three-hour forecast "
                    f"intervals is {precipitation_probability:g}%; rain looks unlikely, though forecasts can change."
                ),
                "reason": "The selected forecast reports a probability below the existing 40% concern threshold."
            })

        if forecast_state == "unavailable":
            return finish({
                "title": "Rain information unavailable",
                "detail": "This forecast does not include rain-specific evidence, such as a rain condition or a measured rain amount.",
                "reason": "No rain-specific condition or positive rain amount is available; precipitation probability does not identify the type."
            })

        if prefers_waterproof:
            return finish(_with_recommendation_items({
                "title": "Waterproof protection may help",
                "detail": (
                    "Given your waterproof-clothing preference, a waterproof layer may be a practical option."
                ),
                "reason": "Forecast rain risk is combined with the saved waterproof clothing preference."
            }, [_recommendation_item("waterproof_outerwear", "outerwear", "a waterproof jacket or coat")]), True)

        if rain_sensitive or ("snow" in str(condition or "").lower() and snow_sensitive):
            return finish(_with_recommendation_items({
                "title": "Wet-weather sensitivity noted",
                "detail": (
                    "Given your saved weather sensitivity, a covered route or waterproof layer "
                    "may feel more comfortable if wet weather develops."
                ),
                "reason": "The selected forecast indicates wet weather and the profile records a matching sensitivity."
            }, [_recommendation_item("waterproof_outerwear", "outerwear", "a waterproof jacket or coat")]), True)

        if rain_focus_enabled:
            return finish(_with_recommendation_items({
                "title": "Rain focus active",
                "detail": "With Rain Alerts in your saved preferences, carrying an umbrella may be useful.",
                "reason": "Forecast rain risk is combined with the saved Rain Alerts preference."
            }, [_recommendation_item("umbrella", "accessory", "an umbrella")]), True)

        return finish(_with_recommendation_items({
            "title": "Rain precaution",
            "detail": "Bringing an umbrella may be useful.",
            "reason": "The selected forecast indicates wet weather."
        }, [_recommendation_item("umbrella", "accessory", "an umbrella")]))

    condition_text = str(condition or "").casefold()
    rain_condition = is_forecast_rain_condition(condition_text)
    snow_condition = any(word in condition_text for word in ("snow", "sleet", "hail"))
    if snow_condition and not rain_condition:
        protection = ""
        profile_influenced = False
        if snow_sensitive:
            protection = " Your saved snow sensitivity suggests a covered route or suitable weather protection may feel more comfortable."
            profile_influenced = True
        elif prefers_waterproof:
            protection = " Your waterproof-clothing preference may make a protective layer practical."
            profile_influenced = True
        return finish({
            "title": "Rain-specific information unavailable",
            "detail": f"Current conditions show {condition_text}, not confirmed rainfall. An umbrella recommendation is not supported by this observation.{protection}",
            "reason": "A snow condition does not confirm rainfall.",
        }, profile_influenced)

    if rain_condition and prefers_waterproof:
        return finish(_with_recommendation_items({
            "title": "Use waterproof protection",
            "detail": "Rainy or wet weather is detected, and your profile includes waterproof clothing.",
            "reason": "Rain is detected and your saved clothing preference includes waterproof protection."
        }, [_recommendation_item("waterproof_outerwear", "outerwear", "a waterproof jacket or coat")]), True)

    condition_text = str(condition or "").lower()

    if (rain_condition and rain_sensitive) or (snow_condition and snow_sensitive):
        return finish(_with_recommendation_items({
            "title": "Plan for wet weather",
            "detail": "Your weather sensitivity is saved, so Clima highlights waterproof clothing or a covered route.",
            "reason": "The current forecast includes wet weather and your profile includes a matching sensitivity."
        }, [_recommendation_item("waterproof_outerwear", "outerwear", "a waterproof jacket or coat")]), True)

    if rainy and rain_focus_enabled:
        return finish(_with_recommendation_items({
            "title": "Umbrella recommended",
            "detail": "Rain is detected, and Rain Alerts are enabled in your saved weather preferences.",
            "reason": "Rain is part of your saved weather focus, so Clima highlights rain preparation."
        }, [_recommendation_item("umbrella", "accessory", "an umbrella")]), True)

    if rainy:
        return finish(_with_recommendation_items({
            "title": "Umbrella recommended",
            "detail": "Rain is being observed now, so carrying an umbrella may help for immediate plans.",
            "reason": "The current weather observation reports rain or wet weather."
        }, [_recommendation_item("umbrella", "accessory", "an umbrella")]))

    return finish({
        "title": "Umbrella not needed now",
        "detail": "Current conditions do not strongly indicate rain.",
        "reason": "No strong indication of rain is detected at the moment."
    })


def combine_current_rain_with_forecast(
    forecast_advice,
    current_condition,
    clothing_preferences,
    weather_focus,
    weather_sensitivities,
    forecast_state,
    forecast_probability=None,
):
    """Keep immediate rain guidance and same-day forecast evidence distinct in one result."""
    if (
        not isinstance(forecast_advice, dict)
        or not is_rainy_condition(current_condition)
        or forecast_state not in {"unlikely", "unavailable"}
    ):
        return forecast_advice

    current_advice = get_rain_advice(
        current_condition,
        clothing_preferences,
        weather_focus,
        weather_sensitivities,
        include_profile_metadata="profileReason" in forecast_advice,
    )
    if forecast_state == "unavailable":
        title = "Rain observed now; forecast unavailable"
        forecast_detail = "Same-day forecast information is unavailable."
    elif is_valid_precipitation_probability(forecast_probability) and forecast_probability == 0:
        title = "Rain observed now; no rain indicated in the forecast"
        forecast_detail = forecast_advice.get("detail", "No rain is indicated in the available forecast intervals.")
    else:
        title = "Rain observed now; lower rain chance in the forecast"
        forecast_detail = forecast_advice.get("detail", "The same-day forecast indicates a lower rain likelihood.")

    result = dict(current_advice)
    current_detail = current_advice.get("detail", "Rain is being observed now.")
    result.update({
        "title": title,
        "detail": f"{current_detail} {forecast_detail}".strip(),
        "reason": "Current observations report rain, while the selected local-day forecast provides different or incomplete evidence.",
    })
    return result


# Check whether the user's profile suggests outdoor movement.
def _outdoor_profile_context(activities, main_activity):
    context = []
    for category, label in (
        ("Outdoor Worker", "your Outdoor Worker lifestyle"),
        ("Construction Worker", "your Construction Worker lifestyle"),
        ("Athlete", "your Athlete lifestyle"),
        ("Traveler", "your Traveler lifestyle"),
        ("Student", "your Student lifestyle"),
    ):
        if has_preference(activities, category):
            context.append(label)

    main_activity = str(main_activity or "").lower()
    for value, label in (
        ("walking", "walking as your main daily activity"),
        ("sport", "sport as your main daily activity"),
        ("travel", "travel as your main daily activity"),
    ):
        if value in main_activity:
            context.append(label)
    return context


def _outdoor_profile_reason(context):
    if not context:
        return "No selected lifestyle category or main daily activity contributes to this outdoor context; guidance is based on the weather."
    if len(context) == 1:
        selected_context = context[0]
    else:
        selected_context = f"{', '.join(context[:-1])}, and {context[-1]}"
    return f"Clima considers {selected_context} when framing outdoor guidance."


def has_outdoor_profile(activities, main_activity):
    return bool(_outdoor_profile_context(activities, main_activity))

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
    profile_context = _outdoor_profile_context(activities, main_activity)
    outdoor_profile = bool(profile_context)
    profile_reason = _outdoor_profile_reason(profile_context)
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
        unavailable["profileReason"] = f"{profile_reason} Available measurements were not sufficient to assess outdoor conditions."
        return unavailable

    if forecast_rain_state == "conflicting":
        return {
            "title": "Check the forecast before outdoor plans",
            "detail": "The forecast gives conflicting precipitation details, so check updated conditions before planning outdoor time.",
            "reason": "The selected local-day forecast contains precipitation fields that do not agree.",
            "profileReason": f"{profile_reason} Conflicting forecast evidence limits the advice."
        }

    if forecast_rain_state == "indicated":
        return {
            "title": "Plan outdoor time carefully",
            "detail": "The selected local-day forecast indicates precipitation, so a covered route or flexible outdoor plans may help.",
            "reason": "The same local-day forecast evidence used for rain preparation also indicates precipitation.",
            "profileReason": profile_reason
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
            "profileReason": profile_reason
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
            "profileReason": profile_reason
        }

    if wind_speed is not None and wind_speed >= 10:
        return {
            "title": "Be careful outdoors",
            "detail": "Wind speed is high, so outdoor activities may feel uncomfortable.",
            "reason": f"{wind_speed} m/s wind may affect outdoor comfort.",
            "profileReason": profile_reason
        }

    if temperature is not None and humidity is not None and temperature >= 28 and humidity >= 75:
        return {
            "title": "Keep activities light",
            "detail": "Warm and humid weather can make outdoor activity tiring.",
            "reason": "High temperature and humidity can increase discomfort.",
            "profileReason": profile_reason
        }

    if missing:
        unavailable = _unavailable_advice("Outdoor", missing)
        unavailable["profileReason"] = f"{profile_reason} Available measurements were not sufficient to assess outdoor conditions."
        return unavailable

    if forecast_rain_state == "unavailable":
        return {
            "title": "Outdoor forecast information unavailable",
            "detail": (
                "Current conditions are available, but same-day precipitation forecast information is incomplete. "
                "Current observations alone do not describe the rest of the day."
            ),
            "reason": "No complete same-day precipitation evidence was available for outdoor planning.",
            "profileReason": f"{profile_reason} The forecast could not support a full-day assessment."
        }

    if outdoor_profile:
        return {
            "title": "Good for outdoor plans",
            "detail": "The weather looks suitable for outdoor plans.",
            "reason": "No strong rain, wind, or heat issue is detected.",
            "profileReason": profile_reason
        }

    return {
        "title": "Normal daily conditions",
        "detail": "No major weather issue is detected for general daily movement.",
        "reason": "The current conditions look acceptable for normal movement.",
        "profileReason": profile_reason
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
        f"Clima checked the current weather and available saved preferences. {weather_summary} "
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
            "preferences, and weather sensitivities."
        )
    else:
        detail = (
            "The decision uses available measurements together with saved clothing "
            "preferences and weather sensitivities."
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
    main_activity = user.get("activity", "")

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
        forecast_rain_state = classify_forecast_precipitation(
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
        rain = combine_current_rain_with_forecast(
            rain,
            condition,
            clothing_style,
            weather_focus,
            weather_sensitivities,
            forecast_rain_state,
            forecast_probability,
        )
        if today_forecast.get("coverage") == "partial" and forecast_rain_state != "unavailable":
            rain["detail"] = (
                f"{rain['detail']} This reflects the available three-hour forecast intervals and may not cover the full local day."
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
    if (
        isinstance(today_forecast, dict)
        and today_forecast.get("coverage") == "partial"
        and forecast_rain_state != "unavailable"
    ):
        outdoor["detail"] = (
            f"{outdoor['detail']} The available three-hour forecast intervals may not cover the full local day."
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
