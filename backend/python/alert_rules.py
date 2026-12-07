"""Deterministic, structured Clima advisories based on current observations.

These rules reuse the Assistant's established wind and temperature boundaries.
They are local Clima advisories, not official meteorological warnings.
"""

import math
import json
import sys


SUPPORTED_ALERT_TYPES = ("strong_wind", "cold_warning", "extreme_heat")
ADVISORY_SOURCE = "clima_generated_advisory"
CURRENT_TIME_CONTEXT = "current_observation"


def _finite_measurement(weather, name, minimum=None):
    """Return a finite JSON number, preserving zero and rejecting booleans."""
    value = weather.get(name)
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return None

    try:
        if not math.isfinite(value):
            return None
    except (OverflowError, TypeError, ValueError):
        return None

    if minimum is not None and value < minimum:
        return None
    return value


def _new_result(status="incomplete"):
    return {
        "evaluationStatus": status,
        "advisories": [],
        "unavailableMeasurements": [],
        "unavailablePreferences": [],
        "unsupportedAlertTypes": [],
        "unsupportedConditions": [],
    }


def evaluate_weather_advisories(weather, notifications):
    """Evaluate enabled alert types using validated current-weather fields.

    ``notifications`` follows ``fetchUserPayload``: the master toggle and
    ``weatherAlertTypes`` are stored under its ``types`` member. An unset or
    malformed preference never enables an alert implicitly.
    """
    result = _new_result()

    if not isinstance(notifications, dict) or not isinstance(notifications.get("types"), dict):
        result["unavailablePreferences"].append("types")
        return result

    notification_types = notifications["types"]
    master_enabled = notification_types.get("weatherAlerts")
    if not isinstance(master_enabled, bool):
        result["unavailablePreferences"].append("types.weatherAlerts")
        return result
    if not master_enabled:
        result["evaluationStatus"] = "disabled"
        return result

    selected_types = notification_types.get("weatherAlertTypes")
    if not isinstance(selected_types, list) or any(not isinstance(item, str) for item in selected_types):
        result["unavailablePreferences"].append("types.weatherAlertTypes")
        return result

    selected = set(selected_types)
    enabled_types = [alert_type for alert_type in SUPPORTED_ALERT_TYPES if alert_type in selected]
    result["unsupportedAlertTypes"] = sorted(selected - set(SUPPORTED_ALERT_TYPES))

    if not enabled_types:
        result["evaluationStatus"] = "incomplete" if result["unsupportedAlertTypes"] else "disabled"
        return result

    current_weather = weather if isinstance(weather, dict) else {}
    weather_available = current_weather.get("available") is not False
    seen_types = set()

    def add_advisory(advisory):
        # A type is emitted once even if its preference appears more than once.
        if advisory["type"] not in seen_types:
            result["advisories"].append(advisory)
            seen_types.add(advisory["type"])

    if "strong_wind" in enabled_types:
        wind_speed = _finite_measurement(current_weather, "windSpeed", minimum=0) if weather_available else None
        if wind_speed is None:
            result["unavailableMeasurements"].append("windSpeed")
        elif wind_speed >= 15:
            add_advisory({
                "type": "strong_wind",
                "severity": "high",
                "title": "Strong wind advisory",
                "description": "Gale-force or strong winds are detected. Secure loose outdoor objects.",
                "measurement": {"name": "windSpeed", "value": wind_speed, "unit": "m/s"},
                "timeContext": CURRENT_TIME_CONTEXT,
                "sourceClassification": ADVISORY_SOURCE,
            })
        elif wind_speed >= 10:
            add_advisory({
                "type": "strong_wind",
                "severity": "moderate",
                "title": "Strong wind advisory",
                "description": "Moderate to strong winds may make cycling or walking difficult.",
                "measurement": {"name": "windSpeed", "value": wind_speed, "unit": "m/s"},
                "timeContext": CURRENT_TIME_CONTEXT,
                "sourceClassification": ADVISORY_SOURCE,
            })

    temperature_types = [alert_type for alert_type in ("cold_warning", "extreme_heat") if alert_type in enabled_types]
    temperature = None
    if temperature_types:
        temperature = _finite_measurement(current_weather, "temperature") if weather_available else None
        if temperature is None:
            result["unavailableMeasurements"].append("temperature")

    if temperature is not None and "cold_warning" in enabled_types and temperature <= -10:
        add_advisory({
            "type": "cold_warning",
            "severity": "high",
            "title": "Cold weather advisory",
            "description": "Severe cold can increase the risk of frostbite and hypothermia with prolonged exposure.",
            "measurement": {"name": "temperature", "value": temperature, "unit": "°C"},
            "timeContext": CURRENT_TIME_CONTEXT,
            "sourceClassification": ADVISORY_SOURCE,
        })

    if temperature is not None and "extreme_heat" in enabled_types and temperature >= 32:
        add_advisory({
            "type": "extreme_heat",
            "severity": "high",
            "title": "Extreme heat advisory",
            "description": "Excessive heat is detected. Stay hydrated and limit direct midday sun exposure.",
            "measurement": {"name": "temperature", "value": temperature, "unit": "°C"},
            "timeContext": CURRENT_TIME_CONTEXT,
            "sourceClassification": ADVISORY_SOURCE,
        })

    # Thunderstorm and snow checks exist in the conversational Assistant, but
    # current notification preferences have no matching categories for them.
    condition = current_weather.get("condition")
    if weather_available and isinstance(condition, str):
        normalized_condition = condition.casefold()
        if "thunderstorm" in normalized_condition:
            result["unsupportedConditions"].append("thunderstorm")
        if "snow" in normalized_condition or "blizzard" in normalized_condition:
            result["unsupportedConditions"].append("snow")

    if result["unavailableMeasurements"] or result["unsupportedAlertTypes"] or result["unsupportedConditions"]:
        result["evaluationStatus"] = "incomplete"
    else:
        result["evaluationStatus"] = "complete"

    return result


def main():
    """Read one validated PHP payload and return the structured evaluation."""
    try:
        request = json.load(sys.stdin)
        if not isinstance(request, dict) or set(request) != {"weather", "notifications"}:
            return 2
        if not isinstance(request["weather"], dict):
            return 2

        result = evaluate_weather_advisories(request["weather"], request["notifications"])
        json.dump(result, sys.stdout, ensure_ascii=False, allow_nan=False, separators=(",", ":"))
        sys.stdout.write("\n")
        return 0
    except (json.JSONDecodeError, TypeError, ValueError, OverflowError):
        return 2
    except Exception:
        # Keep process diagnostics out of the JSON response consumed by PHP.
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
