"""
Clima Weather Assistant — Deterministic Rule-Based Conversational Engine
========================================================================
Processes user weather queries and generates contextual, rule-based
natural language responses using verified OpenWeather data and user
profile preferences.

Architectural Principles:
--------------------------
1. Deterministic & Verifiable: Rule-based intent matching and structured
   synthesis eliminate hallucinations, toxicity, and non-deterministic drift.
2. Zero Paid AI Service Dependencies: Operates completely offline without
   external LLM APIs (OpenAI, Anthropic), fulfilling the core project constraint.
3. Strict Data Integrity: Uses trusted cached weather data only. Never fabricates
   temperatures, humidity, wind, or precipitation figures when data is missing.
4. Clear Operational Boundaries: Enforces strict medical/emergency disclaimers
   and explicitly distinguishes Clima's local threshold checks from official
   meteorological and civil-defense emergency warnings.
5. Contextual Continuity: Resolves conversational follow-ups using recent
   prompt and response text while prioritizing explicit topic changes.
"""

import json
import re
import sys
import os
import math
import unicodedata
from datetime import date, timedelta

# Import tested recommendation logic from the existing recommendation engine
try:
    from recommendation_engine import (
        get_clothing_advice,
        get_rain_advice,
        get_outdoor_advice,
        combine_current_rain_with_forecast,
        classify_forecast_precipitation,
        is_rainy_condition,
        is_forecast_precipitation_condition,
        is_forecast_rain_condition,
        is_rain_probability_significant,
        is_valid_precipitation_probability,
        is_valid_rain_amount,
        has_preference,
        to_int,
        to_float,
        format_condition,
    )
except ImportError:
    script_dir = os.path.dirname(os.path.abspath(__file__))
    if script_dir not in sys.path:
        sys.path.insert(0, script_dir)
    from recommendation_engine import (
        get_clothing_advice,
        get_rain_advice,
        get_outdoor_advice,
        combine_current_rain_with_forecast,
        classify_forecast_precipitation,
        is_rainy_condition,
        is_forecast_precipitation_condition,
        is_forecast_rain_condition,
        is_rain_probability_significant,
        is_valid_precipitation_probability,
        is_valid_rain_amount,
        has_preference,
        to_int,
        to_float,
        format_condition,
    )


def read_input():
    """Read and decode JSON payload streamed over standard input from PHP."""
    try:
        raw = sys.stdin.read()
        if not raw.strip():
            return {}
        return json.loads(raw)
    except Exception:
        return {}


# ----------------------------------------------------------------------
# INTENT KEYWORDS & CLASSIFICATION
# ----------------------------------------------------------------------

INTENT_KEYWORDS = {
    "medical_disclaimer": [
        "asthma", "allergy", "allergies", "allergic", "medication", "medicine", "doctor",
        "pneumonia", "fever", "heart condition", "sick", "bronchitis", "prescription"
    ],
    "emergency_disclaimer": [
        "evacuate", "evacuation", "bomb shelter", "civil defense", "natural disaster",
        "tornado warning", "hurricane warning", "emergency alert"
    ],
    "rain": [
        "rain", "raining", "rainy", "rains", "umbrella", "wet", "drizzle", "drizzling",
        "shower", "showers", "pour", "pouring", "precipitation", "snow", "snowing",
        "snowy", "sleet", "hail"
    ],
    "clothing": [
        "wear", "wearing", "dress", "dressing", "clothes", "clothing", "jacket", "coat",
        "hoodie", "sweater", "shorts", "pants", "shoes", "boots", "outfit", "layers"
    ],
    "outdoor": [
        "run", "running", "runner", "walk", "walking", "walker", "jog", "jogging",
        "bike", "biking", "cycling", "cyclist", "cycle", "hike", "hiking", "outside",
        "outdoor", "outdoors", "picnic", "football", "tennis", "park", "stroll"
    ],
    "forecast": [
        "forecast", "forecasts", "tomorrow", "weekend", "later", "tonight", "next days",
        "upcoming", "saturday", "sunday", "monday", "tuesday", "wednesday",
        "thursday", "friday", "future", "week"
    ],
    "alerts": [
        "alert", "alerts", "warning", "warnings", "dangerous", "hazard", "hazards",
        "severe", "storm", "storms", "stormy", "gale", "extreme", "lightning", "thunder"
    ],
    "explanation": [
        "why does it feel", "why is it", "explain", "humidity mean", "wind chill",
        "how does wind", "how does humidity", "what makes"
    ],
    "current_weather": [
        "weather", "temperature", "temp", "hot", "cold", "warm", "chill", "chilly",
        "sunny", "sun", "cloud", "clouds", "cloudy", "wind", "windy", "breeze", "breezy",
        "humid", "humidity", "conditions", "how is it", "what is it like"
    ],
}


ACKNOWLEDGMENT_PHRASES = frozenset({
    "ok", "okay", "alright", "all right", "thanks", "thank you",
    "ok thanks", "okay thanks", "ok thank you", "okay thank you", "got it", "understood",
    "great", "perfect",
})

# These markers limit location extraction to weather-related wording. The engine
# does not geocode names; it only prevents a clear named-place request from being
# answered with measurements belonging to the already selected location.
EXPLICIT_WEATHER_LOCATION_MARKERS = (
    "weather", "forecast", "rain", "raining", "rainy", "drizzle", "umbrella",
    "precipitation", "snow", "temperature", "temp", "conditions", "wind",
    "windy", "breeze", "breezy", "humidity", "humid", "cold", "chilly", "chill",
    "warm", "hot", "sunny", "cloudy", "clouds", "wear", "clothing", "jacket",
    "coat", "walk", "walking", "run", "running", "hike", "hiking", "outdoor",
)
WEATHER_LOCATION_MARKER_PATTERN = re.compile(
    r"\b(?:" + "|".join(
        re.escape(marker)
        for marker in sorted(EXPLICIT_WEATHER_LOCATION_MARKERS, key=len, reverse=True)
    ) + r")\b",
    re.IGNORECASE,
)
LOCATION_PREPOSITION_PATTERN = re.compile(r"\b(?:in|for)\s+(.+?)\s*[?!.,]*$", re.IGNORECASE)
TRAILING_DATE_REFERENCE_PATTERN = re.compile(
    r"\s+(?:(?:on|this|next|for)\s+)?(?:right\s+now|at\s+the\s+moment|currently|now|today|tomorrow|tonight|"
    r"day\s+after\s+tomorrow|monday|tuesday|wednesday|thursday|friday|"
    r"saturday|sunday|weekend|week|morning|afternoon|evening|night)\s*$",
    re.IGNORECASE,
)
NON_LOCATION_PHRASES = frozenset({
    "area", "my area", "the area", "my location", "the location", "here", "there",
    "home", "work", "school", "university", "college", "campus", "office",
    "park", "the park", "beach", "the beach", "outside", "outdoors", "indoors",
    "the outdoors", "activities", "outdoor activities", "the city", "my city",
    "city", "town", "region", "current location", "selected location",
    "morning", "the morning", "afternoon", "the afternoon", "evening", "the evening",
    "night", "the night", "today", "tomorrow", "tonight", "day after tomorrow",
    "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday",
    "week", "weekend", "the weekend", "the rain", "the snow", "the wind",
})

WEATHER_CONTEXT_INTENTS = frozenset({
    "current_weather", "forecast", "rain", "clothing", "outdoor", "alerts", "explanation",
})
DATE_INHERITABLE_INTENTS = frozenset({
    "current_weather", "forecast", "rain", "clothing", "outdoor",
})
CONTEXT_PRESERVING_INTENTS = frozenset({
    "current_weather", "forecast", "rain", "clothing", "outdoor", "alerts",
})


def _turn_weather_context(turn):
    """Return only a decoded weather-context object supplied with a history turn."""
    if not isinstance(turn, dict):
        return {}
    context = turn.get("weather_context")
    return context if isinstance(context, dict) else {}


def _turn_assistant_context(turn):
    """Read the bounded conversation snapshot saved alongside a historical answer."""
    assistant_context = _turn_weather_context(turn).get("assistant_context")
    return assistant_context if isinstance(assistant_context, dict) else {}


def _contextual_snapshot(turn, resolved_intent=None):
    """Adapt new structured history and older card-only history to one small shape."""
    stored = _turn_assistant_context(turn)
    if stored:
        snapshot = dict(stored)
        context_intent = snapshot.get("context_intent")
        if context_intent in CONTEXT_PRESERVING_INTENTS:
            snapshot["context_intent"] = context_intent
            return snapshot

    weather_context = _turn_weather_context(turn)
    cards = weather_context.get("recommendation_cards")
    cards = cards if isinstance(cards, list) else []
    location = None
    date_context = None
    for card in cards:
        if not isinstance(card, dict):
            continue
        if location is None and isinstance(card.get("location"), dict):
            location = dict(card["location"])
        if date_context is None and isinstance(card.get("date_context"), dict):
            date_context = dict(card["date_context"])

    display = weather_context.get("location")
    if location is None and isinstance(display, str) and display.strip():
        city = display.split(",", 1)[0].strip()
        if city:
            location = {"city": city, "display": display[:180]}

    context_intent = resolved_intent
    if context_intent not in CONTEXT_PRESERVING_INTENTS:
        context_intent = None

    snapshot = {"context_intent": context_intent}
    if location:
        snapshot["location"] = location
    if date_context:
        snapshot["date_context"] = date_context
    summary = weather_context.get("weather_summary")
    if isinstance(summary, dict):
        snapshot["weather_summary"] = summary
    if cards:
        snapshot["recommendation_cards"] = cards
    reasons = weather_context.get("recommendation_reasons")
    if isinstance(reasons, dict):
        snapshot["recommendation_reasons"] = reasons
    return snapshot


def normalize_acknowledgment_text(text):
    """Normalize punctuation and spacing for exact acknowledgment matching."""
    if not isinstance(text, str):
        return ""

    without_punctuation = re.sub(r"[^\w\s]", " ", text.lower(), flags=re.UNICODE)
    return re.sub(r"\s+", " ", without_punctuation).strip()


def is_acknowledgment(text):
    """Recognize only complete acknowledgment messages, not embedded words."""
    return normalize_acknowledgment_text(text) in ACKNOWLEDGMENT_PHRASES


def extract_explicit_weather_location(prompt):
    """Extract only a well-formed place phrase attached to a weather marker."""
    if not isinstance(prompt, str) or not prompt.strip():
        return None

    marker = WEATHER_LOCATION_MARKER_PATTERN.search(prompt)
    if marker is None:
        return None

    # Requiring a location preposition avoids interpreting dates and ordinary
    # follow-ups such as “And tomorrow?” as requests to change the location.
    location_match = LOCATION_PREPOSITION_PATTERN.search(prompt[marker.end():])
    if location_match is None:
        return None

    candidate = TRAILING_DATE_REFERENCE_PATTERN.sub("", location_match.group(1)).strip(
        " \t.,;:!?"
    )
    if not candidate or len(candidate) > 120:
        return None

    # Keep the accepted characters aligned with Clima's city validation while
    # allowing Unicode names, country labels, spaces, and common name punctuation.
    for character in candidate:
        category = unicodedata.category(character)
        if not (character.isspace() or category[0] in {"L", "M"} or character in ".,'’‘-–—"):
            return None

    if not any(unicodedata.category(character).startswith("L") for character in candidate):
        return None

    normalized = _normalize_location_phrase(candidate)
    without_article = re.sub(r"^(?:the|my|our|your|this|that)\s+", "", normalized)
    if normalized in {"the", "my", "our", "your", "this", "that"}:
        return None
    if not without_article or without_article in {"my", "our", "your", "this", "that"}:
        return None
    candidate_words = set(normalized.split())
    if candidate_words.intersection({
        "and", "or", "but", "today", "tomorrow", "tonight", "week", "weekend",
        "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday",
        "morning", "afternoon", "evening", "night",
    }):
        return None
    known_weather_terms = {
        term.casefold()
        for intent, terms in INTENT_KEYWORDS.items()
        if intent not in {"medical_disclaimer", "emergency_disclaimer"}
        for term in terms
    }
    if normalized in NON_LOCATION_PHRASES or without_article in NON_LOCATION_PHRASES:
        return None
    if normalized in known_weather_terms or without_article in known_weather_terms:
        return None

    return candidate


def _normalize_location_phrase(value):
    """Normalize case, spacing, and common diacritic variants for comparison."""
    if not isinstance(value, str):
        return ""
    normalized = unicodedata.normalize("NFKD", value).casefold()
    normalized = "".join(
        character for character in normalized
        if unicodedata.category(character) != "Mn"
    )
    normalized = normalized.translate(str.maketrans({"’": "'", "‘": "'", "–": "-", "—": "-"}))
    normalized = re.sub(r"\s+", " ", normalized).strip(" \t.,;:!?")
    return normalized


def requested_location_matches_selected(requested_location, location):
    """Return true only when the request matches the selected city or full label."""
    if not isinstance(location, dict):
        return False

    selected_city = location.get("city")
    selected_display = location.get("display")
    if not isinstance(selected_city, str) or not selected_city.strip():
        return False

    requested = _normalize_location_phrase(requested_location)
    city = _normalize_location_phrase(selected_city)
    display = _normalize_location_phrase(selected_display)
    display_city = display.split(",", 1)[0].strip() if display else ""

    # When the user names a country, require the complete selected display to
    # match. A matching city name alone cannot resolve same-name cities safely.
    if "," in requested:
        return bool(display and requested == display)

    return requested in {city, display_city}


WEEKDAY_NUMBERS = {
    "monday": 0, "tuesday": 1, "wednesday": 2, "thursday": 3,
    "friday": 4, "saturday": 5, "sunday": 6,
}
FORECAST_DATE_PATTERN = re.compile(
    r"\b(day\s+after\s+tomorrow|tomorrow|today|monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b"
)


def parse_iso_calendar_date(value):
    """Accept only a real calendar date in the payload's YYYY-MM-DD format."""
    if not isinstance(value, str) or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", value):
        return None
    try:
        return date.fromisoformat(value)
    except ValueError:
        return None


def format_readable_weather_date(value):
    """Keep ISO dates for identity while showing compact dates in user-facing text."""
    parsed = parse_iso_calendar_date(value)
    month_names = ("Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec")
    return f"{parsed.day} {month_names[parsed.month - 1]} {parsed.year}" if parsed is not None else None


def forecast_date_expression(prompt):
    """Return a single date phrase for wording only; date selection remains in the resolver."""
    if not isinstance(prompt, str):
        return None
    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    expressions = list(FORECAST_DATE_PATTERN.finditer(normalized))
    return expressions[0].group(1) if len(expressions) == 1 else None


def resolve_forecast_date(prompt, location_local_date, forecast):
    """Resolve one explicit day to an exact daily forecast record without positional guesses."""
    result = {
        "requested": False,
        "available": False,
        "date": None,
        "record": None,
        "reason": None,
    }
    if not isinstance(prompt, str):
        return result

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    expressions = list(FORECAST_DATE_PATTERN.finditer(normalized))
    if not expressions:
        return result

    # A broad range such as "tomorrow and this week" remains a multi-day request.
    has_weekday = any(match.group(1) in WEEKDAY_NUMBERS for match in expressions)
    broad_range_terms = ("this week", "next week", "weekend", "upcoming days", "next days")
    if not has_weekday and any(term in normalized for term in broad_range_terms):
        return result

    result["requested"] = True
    if len(expressions) != 1:
        result["reason"] = "ambiguous_date"
        return result

    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is None:
        result["reason"] = "location_local_date_unavailable"
        return result

    match = expressions[0]
    expression = match.group(1)
    if expression == "today":
        target_date = local_date
    elif expression == "tomorrow":
        target_date = local_date + timedelta(days=1)
    elif expression == "day after tomorrow":
        target_date = local_date + timedelta(days=2)
    else:
        # A bare weekday means its next occurrence, including today when it matches.
        # The explicit phrase "next Monday" always means a later week if today is Monday.
        days_ahead = (WEEKDAY_NUMBERS[expression] - local_date.weekday()) % 7
        preceding_words = normalized[:match.start()].split()
        if preceding_words and preceding_words[-1] == "next" and days_ahead == 0:
            days_ahead = 7
        target_date = local_date + timedelta(days=days_ahead)

    target_date_text = target_date.isoformat()
    result["date"] = target_date_text

    if not isinstance(forecast, list):
        result["reason"] = "forecast_unavailable"
        return result

    for record in forecast:
        if not isinstance(record, dict):
            continue
        if parse_iso_calendar_date(record.get("date")) == target_date:
            result["available"] = True
            result["record"] = record
            return result

    result["reason"] = "date_not_in_forecast"
    return result


def has_explicit_date_reference(prompt):
    """Identify dated or broad-period wording that must not inherit an older date."""
    if not isinstance(prompt, str):
        return False

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    if FORECAST_DATE_PATTERN.search(normalized):
        return True

    broad_period_patterns = (
        r"\bthis week\b", r"\bnext week\b", r"\bweekend\b",
        r"\bupcoming days\b", r"\bnext days\b", r"\blater\b", r"\bfuture\b",
    )
    return any(re.search(pattern, normalized) for pattern in broad_period_patterns)


def is_clear_weather_follow_up(prompt):
    """Limit date inheritance to short messages with an explicit conversational cue."""
    if not isinstance(prompt, str):
        return False

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    words = normalized.split()
    if not words or len(words) > 8:
        return False

    return bool(re.match(r"^(and|what about|how about|what of)\b", normalized))


def is_date_only_follow_up(prompt):
    """Recognize a short date change without a new weather topic."""
    if not isinstance(prompt, str):
        return False

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    if not normalized or len(normalized.split()) > 8:
        return False

    expressions = list(FORECAST_DATE_PATTERN.finditer(normalized))
    if len(expressions) != 1:
        return False

    # Remove the date and conversational filler. Any remaining word is a topic or
    # other detail, which must be allowed to use the normal explicit-intent rules.
    expression = expressions[0]
    remainder = f"{normalized[:expression.start()]} {normalized[expression.end():]}"
    remainder = re.sub(
        r"\b(and|what|about|how|of|on|for|the|next|this|then)\b",
        " ",
        remainder,
    )
    return not re.sub(r"\s+", "", remainder)


def is_contextual_explanation_follow_up(prompt):
    """Separate brief questions about a previous answer from weather-science questions."""
    if not isinstance(prompt, str):
        return False

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    words = normalized.split()
    if not words or words[0] != "why" or len(words) > 10:
        return False

    reference_words = {
        "that", "this", "recommend", "recommended", "recommendation", "advice",
        "suggest", "suggested", "suggestion", "suitable", "appropriate",
        "assessment", "guidance", "warning", "good", "okay",
    }
    if normalized == "why":
        return True
    if not reference_words.intersection(words):
        return False

    # Questions about measured atmospheric effects still use the existing live-data explanation.
    measurement_words = {
        "feel", "feels", "feeling", "temperature", "temp", "humidity", "humid",
        "wind", "breeze", "colder", "warmer", "rain", "raining", "snow",
        "cloud", "cloudy", "sunny", "forecast", "pressure",
    }
    recommendation_words = {
        "recommend", "recommended", "recommendation", "advice", "suggest",
        "suggested", "suggestion", "suitable", "appropriate", "assessment", "guidance",
    }
    return not (
        measurement_words.intersection(words)
        and not recommendation_words.intersection(words)
    )


def find_previous_dated_weather_context(history, location_local_date, forecast):
    """Find a dated weather topic while preserving it across acknowledgments and explanations."""
    if not isinstance(history, list):
        return None

    forecast_rows = forecast if isinstance(forecast, list) else []

    pending_date_resolution = None
    pending_date_expression = None
    pending_topic_intent = None
    inheritable_intents = {"rain", "forecast", "current_weather", "clothing", "outdoor"}

    for index in range(len(history) - 1, -1, -1):
        turn = history[index]
        if not isinstance(turn, dict):
            return None

        previous_prompt = turn.get("prompt", "")
        if not isinstance(previous_prompt, str):
            return None
        bridge_turn = is_acknowledgment(previous_prompt) or is_contextual_explanation_follow_up(previous_prompt)
        stored_context = _contextual_snapshot(turn)
        stored_intent = stored_context.get("context_intent")
        stored_date_context = stored_context.get("date_context")

        # A compact absolute date in the saved snapshot survives an acknowledgment or
        # explanation without depending on the browser's current day or timezone.
        if (
            bridge_turn
            and stored_intent in inheritable_intents
            and isinstance(stored_date_context, dict)
            and stored_date_context.get("type") == "forecast"
            and parse_iso_calendar_date(stored_date_context.get("date")) is not None
        ):
            stored_date = parse_iso_calendar_date(stored_date_context["date"]).isoformat()
            exact_record = next(
                (
                    record for record in forecast_rows
                    if isinstance(record, dict)
                    and parse_iso_calendar_date(record.get("date")) is not None
                    and parse_iso_calendar_date(record.get("date")).isoformat() == stored_date
                ),
                None,
            )
            return {
                "intent": stored_intent,
                "date_resolution": {
                    "requested": True,
                    "date": stored_date,
                    "available": exact_record is not None,
                    **({"record": exact_record} if exact_record is not None else {"reason": "date_not_in_forecast"}),
                },
                "date_expression": stored_date,
            }

        if bridge_turn:
            continue

        previous_intent = stored_intent or classify_intent(previous_prompt, history[:index])
        has_date = has_explicit_date_reference(previous_prompt)

        # A date-only follow-up may not have a topic keyword; retain its date while
        # looking for the weather topic that gives the question meaning.
        if previous_intent == "unsupported" and has_date and is_clear_weather_follow_up(previous_prompt):
            candidate = resolve_forecast_date(previous_prompt, location_local_date, forecast)
            if candidate.get("requested"):
                pending_date_resolution = candidate
                pending_date_expression = forecast_date_expression(previous_prompt)
                continue
            return None

        if previous_intent not in inheritable_intents:
            # An unrelated exchange ends the chain, so older weather context cannot reappear.
            return None

        if pending_topic_intent is None:
            pending_topic_intent = previous_intent

        if has_date:
            candidate = resolve_forecast_date(previous_prompt, location_local_date, forecast)
            if candidate.get("requested"):
                return {
                    "intent": pending_topic_intent,
                    "date_resolution": pending_date_resolution or candidate,
                    "date_expression": pending_date_expression or forecast_date_expression(previous_prompt),
                }
            return None

        if is_clear_weather_follow_up(previous_prompt):
            continue

        # An independent undated weather request starts a new context boundary.
        return None

    return None


def location_clarification_request(turn):
    """Return a city only when the earlier Assistant reply explicitly asked for it to be selected."""
    if not isinstance(turn, dict):
        return None

    response = turn.get("response")
    if not isinstance(response, str):
        return None
    normalized_response = response.strip().casefold()
    clarification_prefixes = (
        "i currently have weather information for ",
        "the selected location is ",
        "i can't confirm weather for ",
    )
    if any(normalized_response.startswith(prefix) for prefix in clarification_prefixes):
        return extract_explicit_weather_location(turn.get("prompt", ""))

    repeated_selection = re.match(
        r"^i still need you to select (.+?) as your active location\b",
        response.strip(),
        re.IGNORECASE,
    )
    return repeated_selection.group(1).strip() if repeated_selection else None


def find_previous_location_clarification(history):
    """Find only a still-adjacent unresolved city clarification, respecting context boundaries."""
    if not isinstance(history, list):
        return None

    for turn in reversed(history):
        if not isinstance(turn, dict):
            return None
        previous_prompt = turn.get("prompt", "")
        if is_acknowledgment(previous_prompt):
            continue
        return location_clarification_request(turn)
    return None


def find_previous_weather_turn(history):
    """Retain weather topics through acknowledgments and explanation-only turns."""
    if not isinstance(history, list):
        return None

    for index in range(len(history) - 1, -1, -1):
        turn = history[index]
        if not isinstance(turn, dict):
            return None

        previous_prompt = turn.get("prompt", "")
        is_bridge_turn = (
            is_acknowledgment(previous_prompt)
            or is_contextual_explanation_follow_up(previous_prompt)
        )
        saved_context = _contextual_snapshot(turn)
        saved_intent = saved_context.get("context_intent")

        if is_bridge_turn:
            if saved_intent in WEATHER_CONTEXT_INTENTS:
                contextual_turn = dict(turn)
                contextual_turn["_resolved_intent"] = saved_intent
                contextual_turn["_assistant_context"] = saved_context
                return contextual_turn
            continue

        # Only a recognized weather exchange may guide a brief follow-up. Stopping
        # at the first non-acknowledgment prevents unrelated messages from reviving old context.
        previous_intent = saved_intent or classify_intent(previous_prompt, history[:index])
        if previous_intent in WEATHER_CONTEXT_INTENTS:
            # Keep the resolved intent with the turn so later date-only messages
            # can continue a topic inherited earlier in the same conversation.
            contextual_turn = dict(turn)
            contextual_turn["_resolved_intent"] = previous_intent
            contextual_turn["_assistant_context"] = saved_context
            requested_city = location_clarification_request(turn)
            if requested_city:
                contextual_turn["_location_clarification_request"] = requested_city
            return contextual_turn
        return None

    return None


def classify_intent(prompt, history=None):
    """
    Classify user message into a discrete weather intent.
    Strict priority:
    1. Safety checks (medical & emergency disclaimers).
    2. Date-only and explanation follow-ups with a clear recent weather context.
    3. Explicit topic matches, which override inherited topics.
    4. General weather intent matching.
    5. Exact standalone acknowledgments.
    6. Fallback to unsupported.
    """
    cleaned = prompt.lower().strip()

    # 1. Safety disclaimers take absolute precedence
    for word in INTENT_KEYWORDS["medical_disclaimer"]:
        if re.search(r"\b" + re.escape(word) + r"\b", cleaned):
            return "medical_disclaimer"

    for word in INTENT_KEYWORDS["emergency_disclaimer"]:
        if re.search(r"\b" + re.escape(word) + r"\b", cleaned):
            return "emergency_disclaimer"

    # A short date-only message changes the date while retaining the last relevant topic.
    # Topic words in longer questions continue through the explicit-intent rules below.
    if is_date_only_follow_up(prompt):
        previous_turn = find_previous_weather_turn(history)
        inherited_intent = (
            previous_turn.get("_resolved_intent")
            if isinstance(previous_turn, dict) else None
        )
        if inherited_intent in DATE_INHERITABLE_INTENTS:
            return inherited_intent

    # Bare explanation follow-ups refer to the prior answer, not the live feels-like reading.
    if is_contextual_explanation_follow_up(prompt):
        return "explanation"

    # 2. Check for explicit topic matches first to honor topic switches
    explicit_intents = ["clothing", "rain", "outdoor", "forecast", "alerts", "explanation"]
    for intent in explicit_intents:
        for kw in INTENT_KEYWORDS[intent]:
            if re.search(r"\b" + re.escape(kw) + r"\b", cleaned):
                # If prompt mentions both tomorrow/weekend and rain/clothing/outdoor,
                # specific weather topics take precedence (e.g. "Will it rain tomorrow?" -> rain)
                return intent

    # 3. Contextual Follow-up Detection
    # If the user asks a brief query without an explicit topic name ("what about tomorrow?", "and the rain?", "why?"),
    # we inspect the prior prompt and response text.
    is_follow_up = False
    words = cleaned.split()
    if len(words) <= 5:
        follow_up_cues = ["what about", "and ", "how about", "why", "what of", "then", "is it?", "will it?"]
        is_follow_up = any(cleaned.startswith(cue) or cue in cleaned for cue in follow_up_cues)

    if is_follow_up and history and len(history) > 0:
        last_turn = find_previous_weather_turn(history)
    else:
        last_turn = None

    if is_follow_up and last_turn is not None:
        last_prompt = str(last_turn.get("prompt", "")).lower()
        last_response = str(last_turn.get("response", "")).lower()

        # Follow-up for explanation
        if "why" in cleaned:
            return "explanation"

        # Follow-up for tomorrow / upcoming days
        if any(w in cleaned for w in ["tomorrow", "later", "weekend", "next"]):
            return "forecast"

        # Follow-up for rain / umbrella
        if any(w in cleaned for w in ["rain", "umbrella", "wet"]):
            return "rain"

        # Follow-up for clothing
        if any(w in cleaned for w in ["wear", "dress", "jacket"]):
            return "clothing"

        # Inherit context from previous topic if user asks e.g. "what about tomorrow?" after clothing
        if "wear" in last_prompt or "clothing" in last_response or "jacket" in last_prompt:
            if any(w in cleaned for w in ["tomorrow", "later", "then"]):
                return "clothing"

        if "rain" in last_prompt or "umbrella" in last_response:
            if any(w in cleaned for w in ["tomorrow", "later", "then"]):
                return "rain"

    # 4. General weather inquiries
    for kw in INTENT_KEYWORDS["current_weather"]:
        if re.search(r"\b" + re.escape(kw) + r"\b", cleaned):
            return "current_weather"

    # Match acknowledgments only after safety and weather intents have had priority.
    if is_acknowledgment(prompt):
        return "acknowledgment"

    return "unsupported"


# ----------------------------------------------------------------------
# RESPONSE FORMATTING & TONE SYNTHESIS
# ----------------------------------------------------------------------

def _formalize_assistant_text(text):
    """Expand common contractions so formal replies stay professional without a repeated salutation."""
    contractions = {
        "can't": "cannot",
        "couldn't": "could not",
        "doesn't": "does not",
        "don't": "do not",
        "I'd": "I would",
        "isn't": "is not",
        "it's": "it is",
        "shouldn't": "should not",
        "there's": "there is",
        "wasn't": "was not",
        "we're": "we are",
        "won't": "will not",
        "wouldn't": "would not",
        "you're": "you are",
    }

    for contracted, expanded in contractions.items():
        pattern = re.compile(r"\b" + re.escape(contracted) + r"\b", re.IGNORECASE)

        def expand(match):
            replacement = expanded
            if match.group(0)[:1].isupper():
                replacement = replacement[:1].upper() + replacement[1:]
            return replacement

        text = pattern.sub(expand, text)
    return text


def format_assistant_reply(greeting_text, core_body, details_text, tone_prefs):
    """
    Join response parts while allowing concise answers to omit optional details.
    Formal wording expands contractions, while intent handlers provide friendly
    phrasing. The formatter does not add repeated greetings or closings.
    """
    is_short = has_preference(tone_prefs, "Short Answers")

    if is_short:
        return f"{core_body}".strip()

    parts = []

    # Only add a greeting when the caller has a reason to provide one; repeating
    # a generic salutation and closing on every weather answer feels impersonal.
    if greeting_text:
        parts.append(greeting_text)

    parts.append(core_body)

    if details_text:
        parts.append(details_text)

    reply = " ".join(parts).strip()
    if has_preference(tone_prefs, "Formal Tone"):
        reply = _formalize_assistant_text(reply)
    return reply


# ----------------------------------------------------------------------
# INTENT HANDLERS (STRICT DATA INTEGRITY — NO FABRICATED VALUES)
# ----------------------------------------------------------------------

def is_valid_weather_number(value):
    """Accept finite weather measurements while excluding booleans and malformed values."""
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return False
    try:
        return math.isfinite(value)
    except (OverflowError, TypeError, ValueError):
        return False


def format_weather_number(value):
    """Format a validated measurement without adding precision that was not supplied."""
    if not is_valid_weather_number(value):
        return None
    return f"{value:g}"


def format_forecast_day(date_text, location_local_date=None):
    """Use relative wording only when the location-local date is valid."""
    target_date = parse_iso_calendar_date(date_text)
    if target_date is None:
        return None

    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is not None:
        difference = (target_date - local_date).days
        if difference == 0:
            return "today"
        if difference == 1:
            return "tomorrow"
        if difference == 2:
            return "the day after tomorrow"

    weekdays = ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")
    return weekdays[target_date.weekday()]


def format_resolved_forecast_day(date_text, location_local_date=None, date_expression=None):
    """Prefer an explicitly named weekday while leaving the resolved date unchanged."""
    if date_expression in WEEKDAY_NUMBERS:
        return date_expression.capitalize()
    return format_forecast_day(date_text, location_local_date)


def _card_text(value, maximum_length):
    """Accept only bounded, non-empty text already produced by a shared rule."""
    if not isinstance(value, str):
        return None
    value = value.strip()
    if not value or len(value) > maximum_length:
        return None
    return value


def _recommendation_contexts(location_local_date, date_resolution, date_expression):
    """Describe the observation or exact forecast row that the handler actually used."""
    current = {"type": "current_observation"}
    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is not None:
        current["date"] = local_date.isoformat()
        current["label"] = "today"

    forecast = None
    if isinstance(date_resolution, dict) and date_resolution.get("available"):
        target_date = parse_iso_calendar_date(date_resolution.get("date"))
        record = date_resolution.get("record")
        record_date = parse_iso_calendar_date(record.get("date")) if isinstance(record, dict) else None
        # A card must point to the exact date-matched row, never an array-position substitute.
        if target_date is not None and record_date == target_date:
            forecast = {"type": "forecast", "date": target_date.isoformat()}
            label = format_resolved_forecast_day(
                target_date.isoformat(), location_local_date, date_expression
            )
            if isinstance(label, str) and label.strip():
                forecast["label"] = label

    return {"current": current, "forecast": forecast}


def _store_recommendation_result(collector, category, result, context_key):
    """Retain the same shared rule result that the conversational handler used."""
    if not isinstance(collector, dict) or not isinstance(result, dict):
        return
    contexts = collector.get("contexts")
    context = contexts.get(context_key) if isinstance(contexts, dict) else None
    if not isinstance(context, dict):
        return
    results = collector.setdefault("results", {})
    if isinstance(results, dict):
        results[category] = {
            "result": result,
            "date_context": context,
            # The rule sets this signal directly when a saved preference affects its branch.
            "profile_influenced": result.get("profile_influenced") is True,
        }


def _build_recommendation_cards(intent, collector, location):
    """Expose only relevant, available shared results as a small additive response field."""
    intent_categories = {
        "clothing": ("clothing", "rain"),
        "rain": ("rain",),
        "outdoor": ("outdoor",),
        # General answers use the explicit rule signal rather than words in a reason string.
        "current_weather": ("clothing", "rain"),
        "forecast": ("clothing", "rain"),
    }
    category_icons = {
        "clothing": "shirt",
        "rain": "umbrella",
        "outdoor": "trees",
    }
    clothing_item_categories = {
        "outerwear", "layers", "lower_body", "footwear", "main_clothing",
    }
    rain_item_categories = {"outerwear", "accessory"}
    visual_item_categories = {
        "waterproof_outerwear": "outerwear",
        "heavy_coat": "outerwear",
        "warm_jacket": "outerwear",
        "light_jacket": "outerwear",
        "warm_sweater": "layers",
        "thermal_layers": "layers",
        "comfortable_trousers": "lower_body",
        "lightweight_trousers": "lower_body",
        "breathable_top": "main_clothing",
        "lightweight_top": "main_clothing",
        "t_shirt": "main_clothing",
        "closed_shoes": "footwear",
        "everyday_footwear": "footwear",
        "umbrella": "accessory",
    }
    if intent not in intent_categories or not isinstance(collector, dict):
        return []

    location_context = {}
    if isinstance(location, dict):
        for field in ("city", "country", "display"):
            value = _card_text(location.get(field), 120)
            if value:
                location_context[field] = value
    if not location_context:
        return []

    results = collector.get("results")
    if not isinstance(results, dict):
        return []

    cards = []
    for category in intent_categories[intent]:
        entry = results.get(category)
        if not isinstance(entry, dict):
            continue
        result = entry.get("result")
        if not isinstance(result, dict):
            continue
        title = _card_text(result.get("title"), 120)
        description = _card_text(result.get("detail"), 500)
        if not title or not description or "unavailable" in title.lower():
            continue
        if intent in {"current_weather", "forecast"} and entry.get("profile_influenced") is not True:
            continue

        card = {
            "category": category,
            "title": title,
            "description": description,
            "icon": category_icons[category],
            "location": dict(location_context),
            "date_context": dict(entry["date_context"]),
        }
        reason = _card_text(result.get("reason"), 500)
        if reason:
            card["reason"] = reason

        items = result.get("items")
        item_categories = clothing_item_categories if category == "clothing" else rain_item_categories
        if category in {"clothing", "rain"} and isinstance(items, list):
            valid_items = []
            for item in items:
                if not isinstance(item, dict):
                    continue
                item_category = _card_text(item.get("category"), 40)
                label = _card_text(item.get("label"), 180)
                if item_category in item_categories and label:
                    safe_item = {"category": item_category, "label": label}
                    visual_id = item.get("visual_id")
                    if (
                        isinstance(visual_id, str)
                        and visual_item_categories.get(visual_id) == item_category
                    ):
                        safe_item["visual_id"] = visual_id
                    valid_items.append(safe_item)
            if valid_items:
                card["items"] = valid_items
        cards.append(card)

    return cards


def _summary_number(value, minimum=None, maximum=None):
    """Keep valid zero and negative measurements while omitting malformed values."""
    if not is_valid_weather_number(value):
        return False
    return (minimum is None or value >= minimum) and (maximum is None or value <= maximum)


def _summary_location(location):
    if not isinstance(location, dict):
        return None
    city = _card_text(location.get("city"), 120)
    display = _card_text(location.get("display"), 180)
    if not city or not display:
        return None
    summary = {"city": city, "display": display}
    country = _card_text(location.get("country"), 100)
    if country:
        summary["country"] = country
    return summary


def _display_location_name(location):
    """Use the trusted resolved label in replies without changing the query identity."""
    if isinstance(location, dict):
        display = _card_text(location.get("display"), 180)
        if display:
            return display
        city = _card_text(location.get("city"), 120)
        if city:
            return city
    return "your location"


def _forecast_summary_record(record):
    """Copy only verified fields from one already-selected daily forecast row."""
    if not isinstance(record, dict):
        return None
    record_date = parse_iso_calendar_date(record.get("date"))
    if record_date is None:
        return None

    measurements = []
    temperature = record.get("temp")
    if _summary_number(temperature):
        measurements.append({"type": "temperature", "value": temperature})
    for field, summary_type in (("lowTemp", "temperature_low"), ("highTemp", "temperature_high")):
        value = record.get(field)
        if _summary_number(value):
            measurements.append({"type": summary_type, "value": value})

    condition = record.get("description") or record.get("condition")
    if isinstance(condition, str) and condition.strip() and condition.casefold() not in {
        "unknown", "unavailable", "none", "null",
    } and len(condition) <= 100:
        measurements.append({"type": "condition", "value": condition.strip()})

    probability = record.get("pop")
    if _summary_number(probability, 0, 100):
        measurements.append({"type": "precipitation_probability", "value": probability})
    rain_amount = record.get("rainAmount")
    if _summary_number(rain_amount, 0):
        measurements.append({"type": "rain_amount", "value": rain_amount})

    result = {"date": record_date.isoformat(), "measurements": measurements}
    coverage = record.get("coverage")
    if coverage in {"complete", "partial"}:
        result["coverage"] = coverage
    return result if measurements else None


def build_weather_summary(intent, weather, forecast, location, location_local_date,
                          date_resolution, explicitly_current=False, prompt="",
                          recommendation_results=None):
    """Build display metadata from the same observation or forecast records used in the reply."""
    location_context = _summary_location(location)
    if location_context is None:
        return None

    # Recommendation-specific handlers record whether their rule used current
    # observations or the exact matched forecast row. That source takes priority
    # over a date phrase alone, especially for clothing advice for today.
    collected = recommendation_results.get("results") if isinstance(recommendation_results, dict) else None
    primary = collected.get(intent) if isinstance(collected, dict) else None
    evaluated_context = primary.get("date_context") if isinstance(primary, dict) else None
    if intent in {"clothing", "outdoor", "rain"}:
        if isinstance(evaluated_context, dict) and evaluated_context.get("type") == "current_observation":
            return _build_current_observation_summary(
                intent, weather, location_context, location_local_date, prompt
            )
        if isinstance(evaluated_context, dict) and evaluated_context.get("type") == "forecast":
            selected_date = parse_iso_calendar_date(evaluated_context.get("date"))
            if selected_date is None or not isinstance(forecast, list):
                return None
            selected_record = next(
                (record for record in forecast
                 if isinstance(record, dict)
                 and parse_iso_calendar_date(record.get("date")) == selected_date),
                None,
            )
            summary_record = _forecast_summary_record(selected_record)
            if summary_record is None or summary_record["date"] != selected_date.isoformat():
                return None
            return _filter_weather_summary({
                "type": "forecast",
                "location": location_context,
                "records": [summary_record],
            }, intent, prompt)
        # If the handler returned an unavailable answer, do not attach unrelated data.
        return None

    if (
        isinstance(date_resolution, dict)
        and date_resolution.get("requested")
        and date_resolution.get("available")
        and not explicitly_current
    ):
        record = date_resolution.get("record")
        summary_record = _forecast_summary_record(record)
        requested_date = parse_iso_calendar_date(date_resolution.get("date"))
        if summary_record is None or requested_date is None or summary_record["date"] != requested_date.isoformat():
            return None
        summary = {
            "type": "forecast",
            "location": location_context,
            "records": [summary_record],
        }
        return _filter_weather_summary(summary, intent, prompt)

    if intent == "forecast" and not (date_resolution or {}).get("requested"):
        records = []
        if isinstance(forecast, list):
            for record in forecast[:4]:
                summary_record = _forecast_summary_record(record)
                if summary_record is not None:
                    records.append(summary_record)
        summary = {"type": "forecast", "location": location_context, "records": records}
        return _filter_weather_summary(summary, intent, prompt) if records else None

    if intent not in {"current_weather"}:
        return None
    if not isinstance(weather, dict) or weather.get("available") is not True:
        return None

    measurements = []
    for field, summary_type in (("temperature", "temperature"), ("feelsLike", "feels_like")):
        value = weather.get(field)
        if _summary_number(value):
            measurements.append({"type": summary_type, "value": value})

    # Recommendation rules use the provider's condition code first, so the saved
    # evidence must follow that same order instead of describing another label.
    condition = (
        weather.get("condition") or weather.get("description")
        if intent in {"clothing", "outdoor"}
        else weather.get("description") or weather.get("condition")
    )
    if isinstance(condition, str) and condition.strip() and condition.casefold() not in {
        "unknown", "unavailable", "none", "null",
    } and len(condition) <= 100:
        measurements.append({"type": "condition", "value": condition.strip()})

    wind_speed = weather.get("windSpeed")
    if _summary_number(wind_speed, 0):
        measurements.append({"type": "wind_speed", "value": wind_speed})
    humidity = weather.get("humidity")
    if _summary_number(humidity, 0, 100):
        measurements.append({"type": "humidity", "value": humidity})

    if not measurements:
        return None
    summary = {"type": "current_observation", "location": location_context, "measurements": measurements}
    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is not None:
        summary["date"] = local_date.isoformat()
    return _filter_weather_summary(summary, intent, prompt)


def _build_current_observation_summary(intent, weather, location_context, location_local_date, prompt):
    """Summarize the observation source actually evaluated by a current-weather rule."""
    if not isinstance(weather, dict) or weather.get("available") is not True:
        return None
    measurements = []
    for field, summary_type in (("temperature", "temperature"), ("feelsLike", "feels_like")):
        value = weather.get(field)
        if _summary_number(value):
            measurements.append({"type": summary_type, "value": value})
    condition = (
        weather.get("condition") or weather.get("description")
        if intent in {"clothing", "outdoor"}
        else weather.get("description") or weather.get("condition")
    )
    if isinstance(condition, str) and condition.strip() and condition.casefold() not in {
        "unknown", "unavailable", "none", "null",
    } and len(condition) <= 100:
        measurements.append({"type": "condition", "value": condition.strip()})
    wind = weather.get("windSpeed")
    if _summary_number(wind, 0):
        measurements.append({"type": "wind_speed", "value": wind})
    humidity = weather.get("humidity")
    if _summary_number(humidity, 0, 100):
        measurements.append({"type": "humidity", "value": humidity})
    if not measurements:
        return None
    summary = {"type": "current_observation", "location": location_context, "measurements": measurements}
    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is not None:
        summary["date"] = local_date.isoformat()
    return _filter_weather_summary(summary, intent, prompt)


def _filter_weather_summary(summary, intent, prompt):
    """Keep the summary focused on the same measurement the user asked about."""
    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    if intent == "clothing":
        # Forecast clothing also needs the available range to explain colder intervals.
        allowed = {"temperature", "temperature_high", "temperature_low", "condition"}
    elif intent == "outdoor":
        allowed = {"temperature", "temperature_high", "temperature_low", "condition", "wind_speed", "humidity"}
    elif intent == "rain":
        allowed = {"condition", "precipitation_probability", "rain_amount"}
    elif re.search(r"\b(temperature|temp)\b", normalized):
        allowed = {"temperature", "feels_like", "temperature_high", "temperature_low"}
    elif re.search(r"\b(humidity|humid)\b", normalized):
        allowed = {"humidity"}
    elif re.search(r"\b(wind|windy|breeze|breezy)\b", normalized):
        allowed = {"wind_speed"}
    else:
        allowed = {
            "temperature", "feels_like", "temperature_high", "temperature_low",
            "condition", "wind_speed", "humidity", "precipitation_probability", "rain_amount",
        }

    if summary.get("type") == "current_observation":
        measurements = [
            item for item in summary.get("measurements", [])
            if isinstance(item, dict) and item.get("type") in allowed
        ]
        return {**summary, "measurements": measurements} if measurements else None

    records = []
    for record in summary.get("records", []):
        if not isinstance(record, dict):
            continue
        measurements = [
            item for item in record.get("measurements", [])
            if isinstance(item, dict) and item.get("type") in allowed
        ]
        if measurements:
            records.append({**record, "measurements": measurements})
    return {**summary, "records": records} if records else None


def _build_recommendation_reasons(collector):
    reasons = {}
    results = collector.get("results") if isinstance(collector, dict) else None
    if not isinstance(results, dict):
        return reasons
    for category, entry in results.items():
        result = entry.get("result") if isinstance(entry, dict) else None
        if not isinstance(result, dict):
            continue
        reason = _card_text(result.get("reason"), 500)
        profile_reason = _card_text(result.get("profileReason"), 500)
        if reason or profile_reason:
            reasons[category] = {
                **({"reason": reason} if reason else {}),
                **({"profile_reason": profile_reason} if profile_reason else {}),
            }
    return reasons


def _build_assistant_context(intent, location, date_resolution, location_local_date,
                             weather_summary, recommendation_cards, collector,
                             date_expression=None):
    if intent not in CONTEXT_PRESERVING_INTENTS:
        return None
    location_context = _summary_location(location)
    if location_context is None:
        return None

    date_context = None
    if weather_summary and weather_summary.get("type") == "current_observation":
        summary_date = weather_summary.get("date")
        date_context = {"type": "current_observation"}
        if parse_iso_calendar_date(summary_date) is not None:
            date_context["date"] = summary_date
            date_context["label"] = "today"
    elif weather_summary and weather_summary.get("type") == "forecast":
        records = weather_summary.get("records", [])
        if len(records) == 1:
            forecast_date = records[0]["date"]
            date_context = {"type": "forecast", "date": forecast_date}
            label = format_resolved_forecast_day(
                forecast_date, location_local_date, date_expression
            )
            if isinstance(label, str) and label.strip():
                date_context["label"] = label
    elif isinstance(date_resolution, dict) and date_resolution.get("requested"):
        requested_date = parse_iso_calendar_date(date_resolution.get("date"))
        if requested_date is not None:
            date_context = {"type": "forecast", "date": requested_date.isoformat()}

    context = {
        "context_intent": intent,
        "location": location_context,
        "recommendation_cards": recommendation_cards,
        "recommendation_reasons": _build_recommendation_reasons(collector),
    }
    if date_context is not None:
        context["date_context"] = date_context
    if weather_summary is not None:
        context["weather_summary"] = weather_summary
    return context


def _inherited_assistant_context(history):
    previous_turn = find_previous_weather_turn(history)
    if not isinstance(previous_turn, dict):
        return None
    context = previous_turn.get("_assistant_context")
    if isinstance(context, dict) and context.get("context_intent") in CONTEXT_PRESERVING_INTENTS:
        return context
    return None


def _unavailable_assistant_context(intent, location, date_resolution):
    """Keep the topic and requested absolute date without carrying unrelated measurements."""
    location_context = _summary_location(location)
    if intent not in CONTEXT_PRESERVING_INTENTS or location_context is None:
        return None
    context = {
        "context_intent": intent,
        "location": location_context,
        "recommendation_cards": [],
        "recommendation_reasons": {},
    }
    if isinstance(date_resolution, dict) and date_resolution.get("requested"):
        requested_date = parse_iso_calendar_date(date_resolution.get("date"))
        if requested_date is not None:
            context["date_context"] = {"type": "forecast", "date": requested_date.isoformat()}
    return context


def format_forecast_period(day_label):
    """Add a weekday preposition without producing phrases such as 'on today'."""
    if day_label in {"today", "tomorrow", "the day after tomorrow"}:
        return day_label
    return f"on {day_label}"


def _join_clothing_item_labels(items):
    """Join validated structured clothing labels into a readable list."""
    labels = []
    if isinstance(items, list):
        for item in items:
            if not isinstance(item, dict):
                continue
            label = item.get("label")
            if isinstance(label, str) and label.strip() and label.strip() not in labels:
                labels.append(label.strip())

    if len(labels) < 2:
        return labels[0] if labels else ""
    if len(labels) == 2:
        return " and ".join(labels)
    return f"{', '.join(labels[:-1])}, and {labels[-1]}"


def clothing_advice_detail(advice, clothing_style=None, sensitivities=None, tone_prefs=None):
    """Use shared clothing items while mentioning only preferences that selected the rule."""
    items_text = _join_clothing_item_labels(advice.get("items"))
    if items_text:
        title = advice.get("title")
        personal_reason = None
        if title == "Extra warmth recommended" and has_preference(sensitivities, "Sensitive to Cold"):
            personal_reason = {
                "friendly": "you're sensitive to cold",
                "formal": "your saved cold sensitivity",
                "neutral": "your cold sensitivity",
            }
        elif title == "Light clothing recommended" and has_preference(sensitivities, "Sensitive to Heat"):
            personal_reason = {
                "friendly": "you're sensitive to heat",
                "formal": "your saved heat sensitivity",
                "neutral": "your heat sensitivity",
            }
        elif title == "Warm clothing recommended" and has_preference(clothing_style, "Warm Clothing"):
            personal_reason = {
                "friendly": "you prefer warm clothing",
                "formal": "your saved Warm Clothing preference",
                "neutral": "your preference for warm clothing",
            }
        elif title == "Light clothing recommended" and has_preference(clothing_style, "Light Clothing"):
            personal_reason = {
                "friendly": "you prefer light clothing",
                "formal": "your saved Light Clothing preference",
                "neutral": "your preference for light clothing",
            }
        elif title == "Waterproof outfit" and has_preference(clothing_style, "Waterproof"):
            personal_reason = {
                "friendly": "you prefer waterproof clothing",
                "formal": "your saved Waterproof preference",
                "neutral": "your preference for waterproof clothing",
            }

        if has_preference(tone_prefs, "Short Answers"):
            return f"Consider {items_text}."
        if has_preference(tone_prefs, "Formal Tone"):
            if personal_reason:
                return f"Given {personal_reason['formal']}, suitable options include {items_text}."
            return f"Suitable options include {items_text}."
        if has_preference(tone_prefs, "Friendly Tone"):
            if personal_reason:
                return f"Since {personal_reason['friendly']}, I'd suggest {items_text}."
            return f"I'd suggest {items_text}."
        if personal_reason:
            return f"Given {personal_reason['neutral']}, consider {items_text}."
        return f"Consider {items_text}."

    detail = advice.get("detail")
    if detail == "This suggestion is based mainly on the current temperature.":
        title = advice.get("title")
        return f"{title} may be comfortable." if isinstance(title, str) and title else None
    return detail if isinstance(detail, str) and detail.strip() else None


def forecast_rain_advice(
    record,
    clothing_style,
    weather_focus,
    sensitivities,
    include_profile_metadata=False,
):
    """Reuse the shared rain rules only when this exact forecast row supports rain guidance."""
    raw_condition = record.get("description") or record.get("condition")
    condition = raw_condition if isinstance(raw_condition, str) else ""
    probability = record.get("pop")
    if not is_valid_precipitation_probability(probability):
        probability = None
    rain_amount = record.get("rainAmount")
    if not is_valid_rain_amount(rain_amount):
        rain_amount = None

    advice = get_rain_advice(
        condition,
        clothing_style,
        weather_focus,
        sensitivities,
        precipitation_probability=probability,
        is_forecast=True,
        rain_amount=rain_amount,
        include_profile_metadata=include_profile_metadata,
    )
    rain_is_indicated = (
        is_forecast_precipitation_condition(condition)
        or is_rain_probability_significant(probability)
        or (rain_amount is not None and rain_amount > 0)
    )
    if rain_is_indicated or advice.get("title") == "Rain forecast information conflicts":
        if record.get("coverage") == "partial":
            advice["detail"] = (
                f"{advice['detail']} This reflects the available three-hour forecast intervals and may not cover the full local day."
            )
        return advice
    return None


def compose_dated_forecast_fact(record, day_label, city, is_follow_up):
    """Describe only measurements present in the one date-matched forecast record."""
    raw_condition = record.get("description") or record.get("condition")
    condition = (
        format_condition(raw_condition).lower()
        if isinstance(raw_condition, str) and raw_condition.strip()
        else None
    )
    high = record.get("highTemp") if is_valid_weather_number(record.get("highTemp")) else None
    low = record.get("lowTemp") if is_valid_weather_number(record.get("lowTemp")) else None
    temperature = record.get("temp") if is_valid_weather_number(record.get("temp")) else None
    partial_coverage = record.get("coverage") == "partial"
    location_phrase = "" if is_follow_up else f" in {city}"

    temperature_details = []
    if partial_coverage:
        if high is not None and low is not None:
            temperature_details.append(
                f"temperatures ranging from {format_weather_number(low)}°C to {format_weather_number(high)}°C"
            )
        elif high is not None:
            temperature_details.append(f"temperatures reaching {format_weather_number(high)}°C")
        elif low is not None:
            temperature_details.append(f"temperatures falling to {format_weather_number(low)}°C")
    elif high is not None and low is not None:
        temperature_details.append(
            f"a high of {format_weather_number(high)}°C and a low of {format_weather_number(low)}°C"
        )
    elif high is not None:
        temperature_details.append(f"a high of {format_weather_number(high)}°C")
    elif low is not None:
        temperature_details.append(f"a low of {format_weather_number(low)}°C")
    if temperature is not None:
        temperature_details.append(
            f"a representative forecast interval near {format_weather_number(temperature)}°C"
        )

    source_label = "the available forecast intervals" if partial_coverage else "the forecast"
    source_verb = "show" if partial_coverage else "shows"
    sentence = f"For {day_label}{location_phrase}, "
    if len(temperature_details) > 2:
        joined_temperature_details = f"{', '.join(temperature_details[:-1])}, and {temperature_details[-1]}"
    else:
        joined_temperature_details = " and ".join(temperature_details)
    if condition:
        sentence += f"{source_label} {source_verb} {condition}"
        if temperature_details:
            sentence += f", with {joined_temperature_details}"
        sentence += "."
    elif temperature_details:
        sentence += f"{source_label} {source_verb} {joined_temperature_details}."
    else:
        sentence += f"{source_label.capitalize()} are unavailable."

    probability = record.get("pop")
    rain_amount = record.get("rainAmount")
    valid_rain_amount = is_valid_rain_amount(rain_amount)
    wet_condition = is_forecast_precipitation_condition(condition)
    rain_signal = wet_condition or (valid_rain_amount and rain_amount > 0)
    interval_scope = "the available three-hour forecast intervals"
    if is_valid_precipitation_probability(probability):
        probability_is_about_rain = (
            is_forecast_rain_condition(condition)
            or (valid_rain_amount and rain_amount > 0)
        )
        probability_kind = "rain" if probability_is_about_rain else "precipitation"
        if probability > 0:
            sentence += (
                f" The highest reported chance of {probability_kind} across {interval_scope} "
                f"is {format_weather_number(probability)}%."
            )
        else:
            if rain_signal:
                sentence += (
                    f" The highest reported chance of {probability_kind} across {interval_scope} "
                    "is 0%, although the selected condition or rainfall measurement indicates precipitation."
                )
            else:
                sentence += (
                    f" No {probability_kind} is indicated in the available forecast intervals, "
                    "where the highest reported three-hour probability is 0%, though forecasts can change."
                )
    elif rain_signal:
        sentence += " The forecast doesn't include a precipitation probability."

    if valid_rain_amount and rain_amount > 0:
        amount_scope = (
            "the available three-hour forecast intervals"
            if partial_coverage
            else "the three-hour forecast intervals"
        )
        sentence += (
            f" The reported rainfall total across {amount_scope} is "
            f"{format_weather_number(rain_amount)} mm."
        )

    return sentence


def handle_current_weather(
    weather,
    location,
    tone_prefs,
    sensitivities,
    clothing_style=None,
    weather_focus=None,
    include_advice=True,
    prompt="",
    recommendation_results=None,
):
    """Handle queries regarding current temperatures and atmospheric conditions."""
    city = _display_location_name(location)
    temperature = weather.get("temperature")
    normalized_prompt = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    asks_temperature = bool(re.search(r"\b(temperature|temp)\b", normalized_prompt))
    asks_feels_like = bool(re.search(r"\b(feels like|feels-like)\b", prompt.lower()))
    asks_humidity = bool(re.search(r"\b(humidity|humid)\b", normalized_prompt))
    asks_wind = bool(re.search(r"\b(wind|windy|breeze|breezy)\b", normalized_prompt))

    has_focused_measurement = asks_temperature or asks_feels_like or asks_humidity or asks_wind
    if not weather.get("available") and not has_focused_measurement:
        return f"I can't get a reliable current temperature for {city} right now. Please try again shortly."

    # Focused measurement questions return only the requested observations and their data gaps.
    if asks_temperature or asks_feels_like or asks_humidity or asks_wind:
        measurements = []
        if asks_temperature:
            if weather.get("available") and is_valid_weather_number(temperature):
                measurements.append(f"The temperature is {format_weather_number(temperature)}°C in {city}.")
            else:
                measurements.append(f"I don't have a reliable current temperature reading for {city}.")
        if asks_feels_like:
            feels_like = weather.get("feelsLike")
            if weather.get("available") and is_valid_weather_number(feels_like):
                measurements.append(f"It feels like {format_weather_number(feels_like)}°C in {city}.")
            else:
                measurements.append(f"I don't have a reliable feels-like temperature for {city}.")
        if asks_humidity:
            humidity = weather.get("humidity")
            if weather.get("available") and is_valid_weather_number(humidity) and 0 <= humidity <= 100:
                measurements.append(f"Humidity is {format_weather_number(humidity)}% in {city}.")
            else:
                measurements.append(f"I don't have a reliable humidity reading for {city}.")
        if asks_wind:
            wind = weather.get("windSpeed")
            if weather.get("available") and is_valid_weather_number(wind) and wind >= 0:
                measurements.append(f"Wind is {format_weather_number(wind)} m/s in {city}.")
            else:
                measurements.append(f"I don't have a reliable wind reading for {city}.")
        return format_assistant_reply("", " ".join(measurements), "", tone_prefs)

    if not is_valid_weather_number(temperature):
        return f"I can't get a reliable current temperature for {city} right now. Please try again shortly."

    temp = temperature
    feels_like = weather.get("feelsLike")
    raw_condition = weather.get("description") or weather.get("condition")
    condition = (
        format_condition(raw_condition).lower()
        if isinstance(raw_condition, str) and raw_condition.strip()
        else None
    )
    humidity = weather.get("humidity")
    wind = weather.get("windSpeed")

    current_conditions = f"It's {format_weather_number(temp)}°C"
    if condition:
        current_conditions += f" with {condition}"
    current_conditions += f" in {city}."

    core_parts = [current_conditions]
    if is_valid_weather_number(feels_like):
        core_parts.append(f"It feels like {format_weather_number(feels_like)}°C.")

    detail_parts = []
    valid_humidity = is_valid_weather_number(humidity) and 0 <= humidity <= 100
    valid_wind = is_valid_weather_number(wind) and wind >= 0
    if valid_humidity and asks_humidity:
        detail_parts.append(f"Humidity is {format_weather_number(humidity)}%.")
    if valid_wind and (asks_wind or wind >= 10):
        detail_parts.append(f"Wind is {format_weather_number(wind)} m/s.")
        if wind >= 10:
            detail_parts.append("The stronger wind may make it feel cooler.")

    # The shared recommendation rules keep conversational advice consistent with saved profile preferences.
    if include_advice:
        clothing_advice = get_clothing_advice(
            temp,
            raw_condition if isinstance(raw_condition, str) else "",
            clothing_style,
            sensitivities,
            include_profile_metadata=True,
        )
        _store_recommendation_result(
            recommendation_results,
            "clothing",
            clothing_advice,
            "current",
        )
        detail = clothing_advice_detail(
            clothing_advice, clothing_style, sensitivities, tone_prefs
        )
        if isinstance(detail, str) and detail.strip():
            detail_parts.append(detail)
        if condition and is_rainy_condition(raw_condition):
            rain_advice = get_rain_advice(
                raw_condition,
                clothing_style,
                weather_focus,
                sensitivities,
                include_profile_metadata=True,
            )
            _store_recommendation_result(
                recommendation_results,
                "rain",
                rain_advice,
                "current",
            )
            rain_detail = rain_advice.get("detail")
            if (
                isinstance(rain_detail, str)
                and rain_detail.strip()
                and not (
                    "waterproof" in rain_detail.lower()
                    and any("waterproof" in str(part).lower() for part in detail_parts)
                )
            ):
                detail_parts.append(rain_detail)

    return format_assistant_reply("", " ".join(core_parts), " ".join(detail_parts), tone_prefs)


def handle_forecast(
    forecast,
    location,
    tone_prefs,
    date_resolution=None,
    location_local_date=None,
    is_follow_up=False,
    temperature_focus=False,
    date_expression=None,
    clothing_style=None,
    sensitivities=None,
    weather_focus=None,
    recommendation_results=None,
):
    """Summarize only available forecast fields, with concise wording for a dated follow-up."""
    city = _display_location_name(location)
    if date_resolution is not None and date_resolution.get("requested"):
        if not date_resolution.get("available"):
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(requested_date, location_local_date, date_expression) or "that day"
                location_phrase = "" if is_follow_up else f" in {city}"
                return f"I don't have forecast data for {day_label}{location_phrase}."
            return "I can't work out the location's local date, so I can't check that forecast."

        forecast_days = [date_resolution["record"]]
        selected_day = date_resolution["record"]
        if not any(
            is_valid_weather_number(selected_day.get(field))
            for field in ("highTemp", "lowTemp", "temp")
        ):
            day_label = format_resolved_forecast_day(date_resolution["date"], location_local_date, date_expression) or "that day"
            location_phrase = "" if is_follow_up else f" in {city}"
            return f"I don't have reliable temperature data for {day_label}{location_phrase}."
        selected_day_label = format_resolved_forecast_day(
            date_resolution["date"], location_local_date, date_expression
        )
        if not temperature_focus:
            # Composition uses only this matched row and the same preference-aware rules as the dashboard.
            fact = compose_dated_forecast_fact(
                selected_day, selected_day_label, city, is_follow_up
            )
            rain_advice = forecast_rain_advice(
                selected_day,
                clothing_style,
                weather_focus,
                sensitivities,
                include_profile_metadata=True,
            )
            _store_recommendation_result(
                recommendation_results,
                "rain",
                rain_advice,
                "forecast",
            )
            advice_details = []
            temperature = selected_day.get("temp")
            if is_valid_weather_number(temperature):
                raw_condition = selected_day.get("description") or selected_day.get("condition") or ""
                clothing_advice = get_clothing_advice(
                    temperature,
                    raw_condition,
                    clothing_style,
                    sensitivities,
                    include_profile_metadata=True,
                )
                advice_details.append(
                    clothing_advice_detail(
                        clothing_advice, clothing_style, sensitivities, tone_prefs
                    )
                )
                # The dated forecast handler reuses this exact rule result in its text reply.
                _store_recommendation_result(
                    recommendation_results,
                    "clothing",
                    clothing_advice,
                    "forecast",
                )
            rain_detail = rain_advice.get("detail") if rain_advice else None
            if (
                isinstance(rain_detail, str)
                and rain_detail.strip()
                and not (
                    "waterproof" in rain_detail.lower()
                    and any("waterproof" in str(detail).lower() for detail in advice_details if detail)
                )
            ):
                advice_details.append(rain_detail)
            return format_assistant_reply(
                "", fact, " ".join(filter(None, advice_details)), tone_prefs
            )
    else:
        if not forecast or not isinstance(forecast, list):
            return f"I don't have a reliable forecast for {city} right now. Please try again shortly."
        forecast_days = forecast[:4]
        selected_day_label = None

        # Keep a multi-day answer readable while preserving each supplied forecast value.
        summaries = []
        for item in forecast_days:
            day_label = format_forecast_day(item.get("date"), location_local_date) or "upcoming"
            summaries.append(compose_dated_forecast_fact(item, day_label, city, True))
        core = f"Here's what the forecast suggests for {city}: " + " ".join(summaries)
        return format_assistant_reply("", core, "", tone_prefs)

    lines = []
    for item in forecast_days:
        day_label = (
            selected_day_label
            if item is forecast_days[0] and selected_day_label
            else format_forecast_day(item.get("date"), location_local_date)
        )
        if day_label is None:
            day_label = "upcoming"

        high = item.get("highTemp") if is_valid_weather_number(item.get("highTemp")) else None
        low = item.get("lowTemp") if is_valid_weather_number(item.get("lowTemp")) else None
        temperature = item.get("temp") if is_valid_weather_number(item.get("temp")) else None
        raw_condition = item.get("description") or item.get("condition")
        condition = (
            format_condition(raw_condition).lower()
            if isinstance(raw_condition, str) and raw_condition.strip()
            else None
        )

        temperature_text = None
        partial_coverage = item.get("coverage") == "partial"
        if partial_coverage and high is not None and low is not None:
            temperature_text = (
                f"available forecast temperatures range from {format_weather_number(low)}°C "
                f"to {format_weather_number(high)}°C"
            )
        elif partial_coverage and high is not None:
            temperature_text = f"available forecast intervals reach {format_weather_number(high)}°C"
        elif partial_coverage and low is not None:
            temperature_text = f"available forecast intervals fall to {format_weather_number(low)}°C"
        elif high is not None and low is not None:
            temperature_text = (
                f"a forecast high of {format_weather_number(high)}°C and "
                f"a low of {format_weather_number(low)}°C"
            )
        elif high is not None:
            temperature_text = f"a forecast high of {format_weather_number(high)}°C"
        elif low is not None:
            temperature_text = f"a forecast low of {format_weather_number(low)}°C"
        elif temperature is not None:
            temperature_text = f"a representative forecast interval is around {format_weather_number(temperature)}°C"

        if partial_coverage and temperature is not None:
            representative_text = (
                f"a representative forecast interval is around {format_weather_number(temperature)}°C"
            )
            temperature_text = "; ".join(filter(None, (temperature_text, representative_text)))

        pop = item.get("pop")
        valid_pop = is_valid_weather_number(pop) and 0 <= pop <= 100
        rain_amount = item.get("rainAmount")
        valid_rain_amount = is_valid_weather_number(rain_amount) and rain_amount >= 0
        probability_is_rain_specific = (
            is_forecast_rain_condition(condition or "")
            or (valid_rain_amount and rain_amount > 0)
        )
        rain_probability = (
            f"rain chance is {format_weather_number(pop)}%"
            if valid_pop and pop > 0 and probability_is_rain_specific
            else f"precipitation chance is {format_weather_number(pop)}%"
            if valid_pop and pop > 0
            else None
        )

        is_dated_request = date_resolution is not None and date_resolution.get("requested")
        location_phrase = "" if is_follow_up or not is_dated_request else f" in {city}"

        # A temperature follow-up answers its named measurement before adding other forecast details.
        if temperature_focus:
            if temperature_text is None:
                lines.append(f"I don't have temperature details for {day_label}.")
            elif is_dated_request:
                lines.append(f"For {day_label}{location_phrase}, {temperature_text}.")
            else:
                lines.append(f"{day_label.capitalize()}: {temperature_text}.")
            continue

        details = []
        if condition:
            details.append(condition)
        if temperature_text:
            details.append(temperature_text)
        if rain_probability:
            details.append(rain_probability)
        if valid_rain_amount and rain_amount > 0:
            details.append(f"{format_weather_number(rain_amount)} mm of rain")

        if details:
            lines.append(f"{day_label.capitalize()}{location_phrase}: {', '.join(details)}.")
        else:
            lines.append(f"{day_label.capitalize()}{location_phrase}: forecast details are unavailable.")

    if date_resolution is not None and date_resolution.get("requested"):
        core = lines[0]
    else:
        core = f"Here's the forecast for {city}: " + "; ".join(lines) + "."

    return format_assistant_reply("", core, "", tone_prefs)


def handle_clothing(
    weather,
    clothing_style,
    sensitivities,
    tone_prefs,
    location,
    date_resolution=None,
    location_local_date=None,
    is_follow_up=False,
    date_expression=None,
    weather_focus=None,
    recommendation_results=None,
):
    """Use current observations for today and the exact matched record for a future date."""
    city = _display_location_name(location)
    record = None
    current_day_forecast = None
    day_label = None

    if date_resolution is not None and date_resolution.get("requested"):
        local_date = parse_iso_calendar_date(location_local_date)
        target_date = parse_iso_calendar_date(date_resolution.get("date"))
        if date_resolution.get("available") and target_date is not None:
            if local_date is None and date_expression != "today":
                return "I need the location's local date to safely choose current or forecast clothing advice."
            if local_date is not None and target_date < local_date:
                readable_date = format_readable_weather_date(target_date.isoformat())
                return f"I don't have current clothing guidance for {readable_date} in {city}."
            if local_date is not None and target_date > local_date:
                day_label = format_resolved_forecast_day(
                    date_resolution["date"], location_local_date, date_expression
                ) or "that day"
                record = date_resolution.get("record")
                if not isinstance(record, dict):
                    return f"I don't have a matching forecast record for {day_label} in {city}."
            elif local_date is not None and target_date == local_date:
                candidate = date_resolution.get("record")
                current_day_forecast = candidate if isinstance(candidate, dict) else None
        elif date_expression != "today":
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(
                    requested_date, location_local_date, date_expression
                ) or "that day"
                return f"I don't have a matching forecast for clothing advice {day_label} in {city}."
            return "I can't resolve that date to a forecast, so I can't give date-specific clothing advice."

    if record is not None:
        temperature = record.get("temp")
        raw_condition = record.get("description") or record.get("condition")
        condition = raw_condition if isinstance(raw_condition, str) else ""
        if not is_valid_weather_number(temperature):
            return f"I don't have a reliable forecast temperature for {day_label} in {city}, so I can't suggest an outfit."
        fact = compose_dated_forecast_fact(record, day_label, city, is_follow_up)
        advice = get_clothing_advice(
            temperature,
            condition,
            clothing_style,
            sensitivities,
            include_profile_metadata=True,
        )
        _store_recommendation_result(
            recommendation_results,
            "clothing",
            advice,
            "forecast",
        )
        details = [
            clothing_advice_detail(advice, clothing_style, sensitivities, tone_prefs)
        ]
        low_temperature = record.get("lowTemp")
        colder_note = forecast_colder_period_clothing_note(
            temperature,
            low_temperature,
            condition,
            clothing_style,
            sensitivities,
            advice,
            record.get("coverage"),
        )
        if colder_note:
            # The main outfit stays based on the representative interval; this note reuses the same rules for colder readings.
            advice["detail"] = f"{advice.get('detail', '').strip()} {colder_note['detail']}".strip()
            advice.setdefault("items", []).extend(colder_note["items"])
            details.append(colder_note["detail"])
        rain_advice = forecast_rain_advice(
            record,
            clothing_style,
            weather_focus,
            sensitivities,
            include_profile_metadata=True,
        )
        _store_recommendation_result(
            recommendation_results,
            "rain",
            rain_advice,
            "forecast",
        )
        rain_detail = rain_advice.get("detail") if rain_advice else None
        # Avoid repeating the waterproof recommendation when the clothing rule already covers it.
        if (
            isinstance(rain_detail, str)
            and rain_detail.strip()
            and not (
                "waterproof" in rain_detail.lower()
                and any("waterproof" in str(detail).lower() for detail in details if detail)
            )
        ):
            details.append(rain_detail)
        details_text = " ".join(filter(None, details))
        if has_preference(tone_prefs, "Short Answers"):
            # A short clothing answer still needs its requested practical advice.
            return " ".join(part for part in (fact, details_text) if part)
        return format_assistant_reply("", fact, details_text, tone_prefs)

    temperature = weather.get("temperature")
    raw_condition = weather.get("condition") or weather.get("description")
    if not weather.get("available") or not is_valid_weather_number(temperature):
        return f"I don't have a reliable current temperature for {city}, so I can't suggest an outfit."

    condition = raw_condition if isinstance(raw_condition, str) else ""
    fact = f"It's currently {format_weather_number(temperature)}°C"
    if condition.strip():
        fact += f" with {format_condition(condition).lower()}"
    if date_expression == "today":
        fact += f" in {city} today."
    else:
        fact += f" in {city}."

    advice = get_clothing_advice(
        temperature,
        condition,
        clothing_style,
        sensitivities,
        include_profile_metadata=True,
    )
    _store_recommendation_result(
        recommendation_results,
        "clothing",
        advice,
        "current",
    )
    details = [clothing_advice_detail(advice, clothing_style, sensitivities, tone_prefs)]
    if condition.strip() and is_rainy_condition(condition):
        rain_advice = get_rain_advice(
            condition,
            clothing_style,
            weather_focus,
            sensitivities,
            include_profile_metadata=True,
        )
    elif current_day_forecast is not None:
        rain_advice = forecast_rain_advice(
            current_day_forecast,
            clothing_style,
            weather_focus,
            sensitivities,
            include_profile_metadata=True,
        )
    else:
        rain_advice = None

    _store_recommendation_result(
        recommendation_results,
        "rain",
        rain_advice,
        "forecast" if current_day_forecast is not None else "current",
    )

    rain_detail = rain_advice.get("detail") if rain_advice else None
    if (
        isinstance(rain_detail, str)
        and rain_detail.strip()
        and not (
            "waterproof" in rain_detail.lower()
            and any("waterproof" in str(detail).lower() for detail in details if detail)
        )
    ):
        details.append(rain_detail)
    details_text = " ".join(filter(None, details))
    if has_preference(tone_prefs, "Short Answers"):
        return " ".join(part for part in (fact, details_text) if part)
    return format_assistant_reply("", fact, details_text, tone_prefs)


def forecast_colder_period_clothing_note(
    representative_temperature,
    forecast_low,
    condition,
    clothing_style,
    sensitivities,
    representative_advice,
    coverage=None,
):
    """Use the existing clothing rules to note extra layers for colder forecast intervals."""
    if (
        not is_valid_weather_number(representative_temperature)
        or not is_valid_weather_number(forecast_low)
        or forecast_low >= representative_temperature
    ):
        return None

    colder_advice = get_clothing_advice(
        forecast_low,
        condition,
        clothing_style,
        sensitivities,
        include_profile_metadata=True,
    )
    supported_cold_titles = {
        "Extra warmth recommended",
        "Warm clothing recommended",
        "Heavy coat and layers",
        "Warm jacket",
    }
    if (
        colder_advice.get("title") not in supported_cold_titles
        or colder_advice.get("title") == representative_advice.get("title")
    ):
        return None

    base_visual_ids = {
        item.get("visual_id") for item in representative_advice.get("items", [])
        if isinstance(item, dict)
    }
    additional_layers = [
        item for item in colder_advice.get("items", [])
        if isinstance(item, dict)
        and item.get("category") in {"outerwear", "layers"}
        and item.get("visual_id") not in base_visual_ids
        and isinstance(item.get("label"), str)
        and item.get("label").strip()
    ]
    layer_text = _join_clothing_item_labels(additional_layers)
    if not layer_text:
        return None

    colder_period = (
        "colder available forecast intervals"
        if coverage == "partial"
        else "colder forecast periods"
    )
    if has_preference(sensitivities, "Sensitive to Cold"):
        detail = f"Since your profile notes cold sensitivity, consider {layer_text} for the {colder_period}."
    elif has_preference(clothing_style, "Warm Clothing"):
        detail = f"Since you prefer warm clothing, consider {layer_text} for the {colder_period}."
    else:
        detail = f"For the {colder_period}, consider {layer_text}."
    return {
        "detail": detail,
        "items": additional_layers,
    }


def handle_rain(
    weather,
    forecast,
    prompt,
    clothing_style,
    weather_focus,
    sensitivities,
    tone_prefs,
    location,
    date_resolution=None,
    location_local_date=None,
    is_follow_up=False,
    date_expression=None,
    recommendation_results=None,
):
    """Answer current rain questions or use values from the exact selected forecast date."""
    city = _display_location_name(location)
    cleaned = prompt.lower()

    if date_resolution is not None and date_resolution.get("requested"):
        if not date_resolution.get("available"):
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(requested_date, location_local_date, date_expression) or "that day"
                location_phrase = "" if is_follow_up else f" in {city}"
                return f"I don't have a reliable rain forecast for {day_label}{location_phrase}."
            return "I can't work out the location's local date, so I can't check the rain forecast."

        target_day = date_resolution["record"]
        day_label = format_resolved_forecast_day(
            date_resolution["date"], location_local_date, date_expression
        ) or "that day"
        raw_condition = target_day.get("description") or target_day.get("condition")
        condition = raw_condition if isinstance(raw_condition, str) else ""
        probability = target_day.get("pop")
        if not is_valid_precipitation_probability(probability):
            probability = None
        rain_amount = target_day.get("rainAmount")
        if not is_valid_rain_amount(rain_amount):
            rain_amount = None

        advice = get_rain_advice(
            condition,
            clothing_style,
            weather_focus,
            sensitivities,
            precipitation_probability=probability,
            is_forecast=True,
            rain_amount=rain_amount,
            include_profile_metadata=True,
        )
        if (
            date_resolution.get("date") == location_local_date
            and weather.get("available")
        ):
            current_condition = weather.get("description") or weather.get("condition")
            forecast_state = classify_forecast_precipitation(
                condition,
                probability,
                rain_amount,
            )
            advice = combine_current_rain_with_forecast(
                advice,
                current_condition,
                clothing_style,
                weather_focus,
                sensitivities,
                forecast_state,
                probability,
            )
        if (
            target_day.get("coverage") == "partial"
            and "unavailable" not in str(advice.get("title", "")).casefold()
        ):
            advice["detail"] = (
                f"{advice.get('detail', '').strip()} This reflects the available three-hour "
                "forecast intervals and may not cover the full local day."
            ).strip()
        _store_recommendation_result(
            recommendation_results,
            "rain",
            advice,
            "forecast",
        )
        if str(advice.get("title", "")).startswith("Rain observed now;"):
            location_phrase = "" if is_follow_up else f" in {city}"
            return format_assistant_reply(
                "",
                f"For {day_label}{location_phrase}, {advice.get('detail', '')}",
                "",
                tone_prefs,
            )
        if "unavailable" in str(advice.get("title", "")).casefold():
            location_phrase = "" if is_follow_up else f" in {city}"
            limitation = advice.get("detail")
            if not isinstance(limitation, str) or not limitation.strip():
                limitation = "Rain-specific forecast information is unavailable."
            return format_assistant_reply(
                "", f"For {day_label}{location_phrase}, {limitation}", "", tone_prefs
            )

        if advice.get("title") in {"No rain indicated", "Low rain likelihood"}:
            location_phrase = "" if is_follow_up else f" in {city}"
            detail = advice["detail"]
            detail = detail[:1].lower() + detail[1:]
            return format_assistant_reply(
                "", f"For {day_label}{location_phrase}, {detail}", "", tone_prefs
            )

        if advice.get("title") == "Rain forecast information conflicts":
            location_phrase = "" if is_follow_up else f" in {city}"
            detail = advice["detail"]
            detail = detail[:1].lower() + detail[1:]
            return format_assistant_reply(
                "", f"For {day_label}{location_phrase}, {detail}", "", tone_prefs
            )

        location_phrase = "" if is_follow_up else f" in {city}"
        condition_text = (
            format_condition(condition).lower()
            if condition.strip()
            else None
        )
        partial_forecast = target_day.get("coverage") == "partial"
        source = (
            f"The available forecast intervals for {day_label}{location_phrase}"
            if partial_forecast
            else f"The forecast for {day_label}{location_phrase}"
        )
        # Partial coverage names plural intervals, so its verb must also be plural.
        show_verb = "show" if partial_forecast else "shows"
        report_verb = "report" if partial_forecast else "reports"
        if condition_text and is_forecast_precipitation_condition(condition_text):
            fact = f"{source} {show_verb} {condition_text}"
            if probability is not None:
                probability_kind = (
                    "rain"
                    if any(word in condition_text for word in ("rain", "drizzle", "shower", "thunderstorm"))
                    else "precipitation"
                )
                fact += (
                    f"; the highest reported chance of {probability_kind} across the available "
                    f"three-hour forecast intervals is {format_weather_number(probability)}%"
                )
            else:
                fact += ", but it doesn't include a rain probability"
            fact += "."
        elif rain_amount is not None and rain_amount > 0:
            fact = (
                f"{source} {report_verb} {format_weather_number(rain_amount)} mm of rainfall in total"
            )
            if probability is not None:
                fact += (
                    f"; the highest reported rain chance across the available three-hour "
                    f"forecast intervals is {format_weather_number(probability)}%"
                )
            fact += "."
        else:
            fact = (
                f"The highest reported precipitation chance across the available three-hour "
                f"forecast intervals for {day_label}{location_phrase} is {format_weather_number(probability)}%."
            )

        # The shared rule supplies preference-aware precautions while the sentence above stays tied to forecast facts.
        return format_assistant_reply("", fact, advice.get("detail", ""), tone_prefs)

    # A broad future period cannot be mapped safely to a forecast row by its array position.
    future_period_terms = ["tomorrow", "day after tomorrow", "weekend", "later", "future", "upcoming", "next", "this week"]
    if any(term in cleaned for term in future_period_terms):
        return f"Which day do you mean? I can check the rain forecast for a specific date or weekday in {city}."

    # Current precipitation inquiry
    raw_condition = weather.get("description") or weather.get("condition")
    if not weather.get("available") or not isinstance(raw_condition, str) or not raw_condition.strip():
        return f"I don't have a reliable current weather condition for {city}, so I can't assess rain right now."

    rain_advice = get_rain_advice(
        raw_condition,
        clothing_style,
        weather_focus,
        sensitivities,
        include_profile_metadata=True,
    )
    if raw_condition.strip().casefold() not in {"unknown", "unavailable", "none", "null"}:
        _store_recommendation_result(
            recommendation_results,
            "rain",
            rain_advice,
            "current",
        )
    advice_title = rain_advice["title"]
    if advice_title == "Umbrella not needed now":
        core = "Rain doesn't look like a strong concern right now, so you may not need an umbrella."
    elif "unavailable" in str(advice_title).casefold():
        core = rain_advice.get("detail") or "I don't have enough rain-specific information to recommend an umbrella."
    elif advice_title == "Use waterproof protection":
        core = "Rain is possible, and your waterproof clothing preference makes a waterproof layer a good choice."
    elif advice_title == "Plan for wet weather":
        core = "Wet weather is possible. Given your saved sensitivity, consider a covered route or waterproof layer."
    elif has_preference(weather_focus, "Rain Alerts"):
        core = "Rain is possible, and your Rain Alerts preference makes carrying an umbrella a sensible choice."
    else:
        core = "The current conditions suggest wet weather, so carrying an umbrella is a good idea."

    return format_assistant_reply("", core, "", tone_prefs)


def handle_outdoor(
    weather,
    activities,
    main_activity,
    tone_prefs,
    location,
    recommendation_results=None,
    clothing_style=None,
    sensitivities=None,
):
    """Handle outdoor exercise and movement suitability."""
    city = _display_location_name(location)
    temp = weather.get("temperature")
    raw_condition = weather.get("condition") or weather.get("description")
    wind = weather.get("windSpeed")
    humidity = weather.get("humidity")

    if not weather.get("available") or not is_valid_weather_number(temp):
        return f"I don't have a reliable current temperature for {city}, so I can't assess outdoor conditions."
    if not isinstance(raw_condition, str) or not raw_condition.strip():
        return f"I don't have a reliable weather condition for {city}, so I can't assess outdoor conditions."
    # The existing suitability rules need every listed measurement, so missing data is not replaced with defaults.
    if not is_valid_weather_number(wind) or wind < 0 or not is_valid_weather_number(humidity) or not 0 <= humidity <= 100:
        return f"I don't have all the current weather measurements needed to assess outdoor conditions in {city}."

    outdoor = get_outdoor_advice(temp, raw_condition, wind, humidity, activities, main_activity)
    _store_recommendation_result(
        recommendation_results,
        "outdoor",
        outdoor,
        "current",
    )

    greeting = f"Here is your outdoor activity guidance for {city}."
    core = f"{outdoor['title']}: {outdoor['detail']}"
    details = f"Activity assessment: {outdoor['reason']}"
    if outdoor.get("profileReason"):
        details += f" {outdoor['profileReason']}"

    # Keep the existing outdoor assessment, while reusing clothing rules for a practical cold-weather precaution.
    cold_clothing = get_clothing_advice(
        temp, raw_condition, clothing_style, sensitivities
    )
    if cold_clothing.get("title") in {
        "Extra warmth recommended", "Warm clothing recommended",
        "Heavy coat and layers", "Warm jacket",
    }:
        clothing_detail = clothing_advice_detail(
            cold_clothing, clothing_style, sensitivities, tone_prefs
        )
        if isinstance(clothing_detail, str) and clothing_detail.strip():
            details += f" Cold-weather clothing guidance: {clothing_detail}"

    return format_assistant_reply(greeting, core, details, tone_prefs)


def handle_alerts(weather, sensitivities, tone_prefs, location):
    """
    Check current atmospheric observations against safety thresholds.
    Distinguishes Clima's automated local checks from official meteorological warnings.
    """
    city = _display_location_name(location)

    if not weather.get("available"):
        return f"Weather alert checks require current atmospheric data, which is currently unavailable for {city}."

    wind = weather.get("windSpeed")
    temp = weather.get("temperature")
    cond = str(weather.get("condition") or weather.get("description") or "").lower()

    severe_detected = []
    if wind is not None:
        if wind >= 15:
            severe_detected.append(f"Gale-force or strong winds detected ({wind} m/s). Secure loose outdoor objects.")
        elif wind >= 10:
            severe_detected.append(f"Moderate to strong winds ({wind} m/s) may make cycling or walking difficult.")

    if "thunderstorm" in cond:
        severe_detected.append("Thunderstorms and lightning are detected in the area. Seek sturdy indoor shelter.")
    elif "snow" in cond or "blizzard" in cond:
        severe_detected.append("Snow or icy conditions may cause slippery road surfaces and reduced visibility.")

    if temp is not None:
        if temp <= -10:
            severe_detected.append(f"Severe cold alert ({temp}°C): High risk of frostbite and hypothermia with prolonged exposure.")
        elif temp >= 32:
            severe_detected.append(f"Excessive heat warning ({temp}°C): Stay hydrated and limit direct midday sun exposure.")

    if severe_detected:
        core = (
            f"Clima Local Check: Potential weather concerns detected for {city}: "
            + " ".join(severe_detected)
        )
    else:
        core = (
            f"Clima Local Check: Based on current weather readings for {city}, "
            "no adverse conditions (such as gale-force winds, freezing temperatures, or storms) are detected."
        )

    details = (
        "Notice: Clima provides automated local threshold checks based on OpenWeather observations. "
        "Clima does not issue official meteorological emergency warnings or civil-defense directives. "
        "Always consult your national meteorological service for official emergency advisories."
    )

    return format_assistant_reply("Checking local conditions against safety thresholds.", core, details, tone_prefs)


def handle_explanation(weather, tone_prefs, location):
    """Explain atmospheric dynamics (feels-like temperature, humidity influence, wind chill)."""
    city = _display_location_name(location)

    if not weather.get("available") or not is_valid_weather_number(weather.get("temperature")):
        return f"Atmospheric explanation requires live weather observations, which are currently unavailable for {city}."

    temp = weather.get("temperature")
    feels_like = weather.get("feelsLike")
    humidity = weather.get("humidity")
    wind = weather.get("windSpeed")

    if not is_valid_weather_number(feels_like):
        return f"I don't have a reliable feels-like temperature for {city}, so I can't explain the difference."

    valid_humidity = is_valid_weather_number(humidity) and 0 <= humidity <= 100
    valid_wind = is_valid_weather_number(wind) and wind >= 0

    diff = feels_like - temp
    if diff < -2 and valid_wind:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C "
            f"on the thermometer. Wind at {format_weather_number(wind)} m/s may be contributing to the cooler feel."
        )
    elif diff < -2:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C, "
            "but wind data is unavailable, so I can't explain the difference reliably."
        )
    elif diff > 2 and valid_humidity:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C. "
            f"Humidity is {format_weather_number(humidity)}%, which may contribute to the warmer feel."
        )
    elif diff > 2:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C, "
            "but humidity data is unavailable, so I can't explain the difference reliably."
        )
    else:
        reason = (
            f"The measured temperature is {format_weather_number(temp)}°C, and it feels like "
            f"{format_weather_number(feels_like)}°C."
        )

    return format_assistant_reply("", reason, "", tone_prefs)


def _format_original_weather_evidence(weather_summary, intent, date_context=None):
    """Describe only the bounded measurements saved with the original answer."""
    if not isinstance(weather_summary, dict):
        return None

    def value_for(record, measurement_type):
        measurements = record.get("measurements")
        if not isinstance(measurements, list):
            return None
        for measurement in measurements:
            if (
                isinstance(measurement, dict)
                and measurement.get("type") == measurement_type
                and is_valid_weather_number(measurement.get("value"))
            ):
                return measurement["value"]
        return None

    summary_type = weather_summary.get("type")
    if summary_type == "current_observation":
        record = {"measurements": weather_summary.get("measurements", [])}
        condition = next(
            (
                item.get("value") for item in record["measurements"]
                if isinstance(item, dict) and item.get("type") == "condition" and isinstance(item.get("value"), str)
            ),
            None,
        )
        temperature = value_for(record, "temperature")
        feels_like = value_for(record, "feels_like") if intent == "current_weather" else None
        wind = value_for(record, "wind_speed")
        humidity = value_for(record, "humidity")
        parts = []
        if isinstance(condition, str) and condition.strip():
            parts.append(condition.strip())
        if temperature is not None:
            parts.append(f"a temperature of {format_weather_number(temperature)}°C")
        if feels_like is not None:
            parts.append(f"a feels-like reading of {format_weather_number(feels_like)}°C")
        if wind is not None and intent == "outdoor":
            parts.append(f"a wind speed of {format_weather_number(wind)} m/s")
        if humidity is not None and intent == "outdoor":
            parts.append(f"humidity of {format_weather_number(humidity)}%")
        if not parts:
            return None
        if len(parts) == 1:
            return parts[0]
        if len(parts) == 2:
            return f"{parts[0]} and {parts[1]}"
        return f"{', '.join(parts[:-1])}, and {parts[-1]}"

    if summary_type == "forecast":
        records = weather_summary.get("records")
        if not isinstance(records, list) or not records:
            return None
        record = records[0]
        if not isinstance(record, dict):
            return None
        temperature = value_for(record, "temperature")
        low = value_for(record, "temperature_low")
        high = value_for(record, "temperature_high")
        condition = next(
            (
                item.get("value") for item in record.get("measurements", [])
                if isinstance(item, dict) and item.get("type") == "condition" and isinstance(item.get("value"), str)
            ),
            None,
        )
        probability = value_for(record, "precipitation_probability")
        rain_amount = value_for(record, "rain_amount")
        date_text = record.get("date")
        readable_date = format_readable_weather_date(date_text)
        forecast_label = f"the forecast for {readable_date}" if readable_date else "the original forecast"
        partial_coverage = record.get("coverage") == "partial"
        facts = []
        if intent == "clothing" and temperature is not None:
            facts.append(f"has a representative forecast interval around {format_weather_number(temperature)}°C")
        elif low is not None and high is not None:
            range_text = f"ranges from {format_weather_number(low)}°C to {format_weather_number(high)}°C"
            facts.append(
                f"available interval temperatures {range_text}"
                if partial_coverage
                else range_text
            )
        elif high is not None:
            facts.append(f"available intervals reach {format_weather_number(high)}°C" if partial_coverage else f"has a high of {format_weather_number(high)}°C")
        elif low is not None:
            facts.append(f"available intervals fall to {format_weather_number(low)}°C" if partial_coverage else f"has a low of {format_weather_number(low)}°C")
        if intent == "clothing" and low is not None and high is not None:
            facts.append(
                f"available interval temperatures range from {format_weather_number(low)}°C to {format_weather_number(high)}°C"
                if partial_coverage
                else f"has a forecast low of {format_weather_number(low)}°C and a high of {format_weather_number(high)}°C"
            )
        if isinstance(condition, str) and condition.strip():
            facts.append(f"shows {condition.strip()}")
        if probability is not None:
            facts.append(
                f"has a peak {format_weather_number(probability)}% precipitation chance across the available three-hour intervals"
            )
        if rain_amount is not None and rain_amount > 0:
            interval_label = "available forecast intervals" if partial_coverage else "forecast intervals"
            facts.append(f"reports {format_weather_number(rain_amount)} mm of rain across the {interval_label}")
        if partial_coverage:
            facts.append("covers available intervals only, not necessarily the full local day")
        if not facts:
            return forecast_label
        if len(facts) == 1:
            return f"{forecast_label} {facts[0]}"
        if len(facts) == 2:
            joined_facts = f"{facts[0]} and {facts[1]}"
        else:
            joined_facts = f"{', '.join(facts[:-1])}, and {facts[-1]}"
        return f"{forecast_label} {joined_facts}"

    return None


def _format_partial_forecast_scope_note(weather_summary):
    """Keep the saved partial-day limitation visible in later explanations."""
    if not isinstance(weather_summary, dict) or weather_summary.get("type") != "forecast":
        return None
    records = weather_summary.get("records")
    if not isinstance(records, list) or not records or not isinstance(records[0], dict):
        return None
    record = records[0]
    if record.get("coverage") != "partial":
        return None

    measurements = record.get("measurements")
    measurements = measurements if isinstance(measurements, list) else []
    values = {}
    for measurement in measurements:
        if not isinstance(measurement, dict):
            continue
        measurement_type = measurement.get("type")
        if measurement_type in {"temperature_low", "temperature_high", "temperature"}:
            value = measurement.get("value")
            if is_valid_weather_number(value):
                values[measurement_type] = value

    note = "The saved forecast covers available intervals only"
    low = values.get("temperature_low")
    high = values.get("temperature_high")
    if low is not None and high is not None:
        note += (
            f", with temperatures ranging from {format_weather_number(low)}°C "
            f"to {format_weather_number(high)}°C"
        )
    representative = values.get("temperature")
    if representative is not None:
        note += f" and a representative interval near {format_weather_number(representative)}°C"
    note += "; it may not cover the full local day."
    return note


def handle_contextual_explanation(history, tone_prefs):
    """Explain a saved recommendation from its original evidence, not today's weather."""
    previous_turn = find_previous_weather_turn(history)
    if not isinstance(previous_turn, dict):
        return "I don't have enough context from the previous weather exchange to explain that reliably."

    clarified_city = previous_turn.get("_location_clarification_request")
    if isinstance(clarified_city, str) and clarified_city.strip():
        return (
            f"I can't explain a weather recommendation for {clarified_city} because the earlier request "
            f"was not evaluated for that location. Please select {clarified_city} as your active location first."
        )

    prior_intent = previous_turn.get("_resolved_intent")
    if prior_intent not in CONTEXT_PRESERVING_INTENTS:
        return "I don't have enough context from the previous weather exchange to explain that reliably."

    assistant_context = previous_turn.get("_assistant_context")
    if not isinstance(assistant_context, dict):
        assistant_context = _contextual_snapshot(previous_turn, prior_intent)
    weather_summary = assistant_context.get("weather_summary")
    date_context = assistant_context.get("date_context")
    evidence = _format_original_weather_evidence(
        weather_summary, prior_intent, date_context
    )
    reasons = assistant_context.get("recommendation_reasons")
    reasons = reasons if isinstance(reasons, dict) else {}
    reason_record = reasons.get(prior_intent)
    reason_record = reason_record if isinstance(reason_record, dict) else {}
    original_reason = reason_record.get("reason")
    profile_reason = reason_record.get("profile_reason")
    partial_forecast_note = _format_partial_forecast_scope_note(weather_summary)
    cards = assistant_context.get("recommendation_cards")
    cards = cards if isinstance(cards, list) else []
    matching_card = next(
        (card for card in cards if isinstance(card, dict) and card.get("category") == prior_intent),
        None,
    )

    readable_date = format_readable_weather_date(
        weather_summary.get("date") if isinstance(weather_summary, dict)
        else date_context.get("date") if isinstance(date_context, dict)
        else None
    )

    if prior_intent == "outdoor" and evidence:
        observation_date = f" from the observation on {readable_date}" if readable_date else " from the original observation"
        core = f"I assessed {evidence}{observation_date} against the outdoor guidance rules."
        if isinstance(profile_reason, str) and profile_reason.strip():
            core += f" {profile_reason.strip()}"
        elif isinstance(original_reason, str) and original_reason.strip():
            core += f" {original_reason.strip()}"
        return format_assistant_reply("", core, "", tone_prefs)

    if prior_intent == "clothing" and (evidence or original_reason or matching_card):
        item_label = None
        if isinstance(matching_card, dict) and isinstance(matching_card.get("items"), list):
            item_label = next(
                (item.get("label") for item in matching_card["items"] if isinstance(item, dict) and item.get("category") == "outerwear" and isinstance(item.get("label"), str)),
                None,
            )
        title = item_label or (matching_card.get("title") if isinstance(matching_card, dict) else None)
        if isinstance(title, str) and title.strip() and evidence:
            if isinstance(weather_summary, dict) and weather_summary.get("type") == "forecast":
                source_date = format_readable_weather_date(
                    date_context.get("date") if isinstance(date_context, dict) else None
                )
                source = f"the saved forecast for {source_date}" if source_date else "the saved forecast"
            else:
                source = f"the current observation from {readable_date}" if readable_date else "the original current observation"
            if partial_forecast_note:
                core = f"I suggested {title.strip()} based on {source}. {partial_forecast_note}"
                if isinstance(original_reason, str) and original_reason.strip():
                    core += f" {original_reason.strip()}"
            elif isinstance(original_reason, str) and original_reason.strip():
                core = f"I suggested {title.strip()} based on {source}. {original_reason.strip()}"
            else:
                core = f"I suggested {title.strip()} based on {source}: {evidence}."
        elif isinstance(original_reason, str) and original_reason.strip():
            core = f"I chose that clothing advice because {original_reason.strip()}"
        else:
            core = f"I based the clothing suggestion on {evidence}."
        if isinstance(profile_reason, str) and profile_reason.strip() and profile_reason.strip().casefold() not in core.casefold():
            core += f" {profile_reason.strip()}"
        return format_assistant_reply("", core, "", tone_prefs)

    if prior_intent == "rain" and (evidence or original_reason or matching_card):
        if evidence:
            if isinstance(weather_summary, dict) and weather_summary.get("type") == "forecast":
                core = f"I based the rain-preparation advice on {evidence}."
            else:
                core = f"I based the rain-preparation advice on the original observation: {evidence}."
        else:
            core = f"I based that rain-preparation advice on {original_reason.strip()}"
        if isinstance(profile_reason, str) and profile_reason.strip():
            core += f" {profile_reason.strip()}"
        elif isinstance(original_reason, str) and original_reason.strip() and evidence:
            core += f" The rule noted that {original_reason.strip()}"
        return format_assistant_reply("", core, "", tone_prefs)

    if prior_intent in {"forecast", "current_weather"} and evidence:
        return format_assistant_reply("", f"The original answer used {evidence}.", "", tone_prefs)

    if prior_intent == "alerts":
        return format_assistant_reply(
            "",
            "That was a Clima-generated local check based on available readings and saved thresholds, not an official warning.",
            "",
            tone_prefs,
        )

    previous_reply = previous_turn.get("response")
    if prior_intent == "outdoor" and isinstance(previous_reply, str) and "Activity assessment:" in previous_reply:
        assessment = previous_reply.partition("Activity assessment:")[2].strip()
        if assessment:
            return format_assistant_reply(
                "", f"The outdoor rule used this assessment: {assessment}", "", tone_prefs
            )
    if prior_intent == "outdoor" and isinstance(previous_reply, str) and "isn't available because these recommendations use current weather observations" in previous_reply:
        return format_assistant_reply(
            "",
            "Future outdoor guidance is unavailable because the existing activity rules evaluate current observations only.",
            "",
            tone_prefs,
        )

    date_word = date_context.get("label") if isinstance(date_context, dict) else None
    if date_word:
        return (
            f"I can explain the {prior_intent.replace('_', ' ')} guidance for {date_word}, "
            "but this older conversation record does not include its original weather evidence."
        )

    # Older records may not contain structured snapshots, so explain the limitation honestly.
    return "I don't have enough of the original weather details to explain that recommendation reliably."


def handle_unsupported(tone_prefs):
    """Handle out-of-scope or non-weather inquiries."""
    core = (
        "I am your Clima Weather Assistant. I can help with current weather, multi-day forecasts, "
        "clothing recommendations, rain preparation, and outdoor activity guidance for your location."
    )
    details = (
        "You can ask me questions like:\n"
        "• 'What should I wear today?'\n"
        "• 'Will it rain this afternoon or tomorrow?'\n"
        "• 'What is the upcoming forecast?'\n"
        "• 'Is it good weather for an outdoor walk?'"
    )
    return format_assistant_reply("", core, details, tone_prefs)


def handle_acknowledgment(prompt, tone_prefs):
    """Reply briefly to a standalone acknowledgment while respecting saved tone preferences."""
    normalized = normalize_acknowledgment_text(prompt)
    is_gratitude = normalized in {
        "thanks", "thank you", "ok thanks", "okay thanks", "ok thank you", "okay thank you",
    }
    is_understanding = normalized in {"got it", "understood"}
    is_positive = normalized in {"great", "perfect"}

    if is_gratitude:
        if has_preference(tone_prefs, "Short Answers"):
            return "You're welcome!"
        if has_preference(tone_prefs, "Formal Tone"):
            return "You are welcome. Please let me know if you need further weather guidance."
        return "You're welcome! Let me know if you need more weather advice."

    if is_understanding:
        if has_preference(tone_prefs, "Short Answers"):
            return "Great!"
        if has_preference(tone_prefs, "Formal Tone"):
            return "Understood. Please let me know if you need further assistance."
        return "Great! Let me know if you have another weather question."

    if is_positive:
        if has_preference(tone_prefs, "Short Answers"):
            return "Glad that helped!"
        if has_preference(tone_prefs, "Formal Tone"):
            return "I am glad that was helpful. Please let me know if you need further assistance."
        return "Glad that helped! Let me know if you have another weather question."

    if has_preference(tone_prefs, "Short Answers"):
        return "Sure!"
    if has_preference(tone_prefs, "Formal Tone"):
        return "Certainly. Please let me know if you need further assistance."
    return "Sure! I'm here if you need anything else."


# ----------------------------------------------------------------------
# MAIN ENTRY POINT
# ----------------------------------------------------------------------

def process_assistant_request(payload):
    """
    Primary orchestrator: validates payload, resolves intent, queries rules,
    and returns a structured response dictionary.
    """
    prompt = payload.get("prompt", "").strip()
    location = payload.get("location", {})
    weather = payload.get("weather", {})
    forecast = payload.get("forecast", [])
    user = payload.get("user", {})
    history = payload.get("history", [])
    location_local_date = payload.get("locationLocalDate")

    preferences = user.get("preferences", {})
    tone_prefs = preferences.get("assistantTone", [])
    clothing_style = preferences.get("clothingStyle", [])
    weather_focus = preferences.get("weatherFocus", [])
    sensitivities = preferences.get("weatherSensitivities", [])
    activities = preferences.get("activities", [])
    main_activity = user.get("activity", "")

    if not prompt:
        return {
            "success": False,
            "error": "Empty prompt provided.",
            "intent": "empty",
            "reply": "Please ask a question about the weather.",
        }

    intent = classify_intent(prompt, history)
    date_resolution = resolve_forecast_date(prompt, location_local_date, forecast)
    normalized_prompt = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized_prompt = re.sub(r"\s+", " ", normalized_prompt).strip()
    temperature_focus = bool(re.search(r"\b(temperature|temp)\b", normalized_prompt))
    focused_measurement = temperature_focus or bool(
        re.search(r"\b(humidity|humid|wind|windy|breeze|breezy|feels like)\b", normalized_prompt)
    )
    explicitly_current = bool(re.search(r"\b(now|currently|current|at the moment)\b", normalized_prompt))
    if date_resolution.get("requested") and intent == "current_weather" and not explicitly_current:
        # When the date resolver has selected a day, answer from that forecast row rather than today's observations.
        intent = "forecast"
    has_current_date_reference = has_explicit_date_reference(prompt)
    clear_follow_up = is_clear_weather_follow_up(prompt)
    may_use_weather_context = clear_follow_up or intent in {"clothing", "outdoor"}
    previous_context = (
        find_previous_dated_weather_context(history, location_local_date, forecast)
        if may_use_weather_context else None
    )

    # An explicit date in this message is authoritative; otherwise a clear follow-up
    # may reuse a date from the prior weather exchange, never its historical measurements.
    if previous_context is not None:
        if not has_current_date_reference:
            date_resolution = previous_context["date_resolution"]
            date_expression = previous_context.get("date_expression")
        elif intent == "unsupported" and date_resolution.get("requested"):
            # A date-only question such as "What about today?" needs the earlier topic.
            intent = previous_context["intent"]
            date_expression = forecast_date_expression(prompt)
        else:
            date_expression = forecast_date_expression(prompt)
    else:
        date_expression = forecast_date_expression(prompt)

    # Daily summaries contain temperatures and conditions, but not wind or humidity.
    # A dated follow-up for those measurements must not be answered from today's weather.
    unavailable_dated_measurement = False
    if (
        previous_context is not None and not has_current_date_reference
        and intent == "current_weather" and date_resolution.get("requested")
    ):
        normalized_follow_up = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
        normalized_follow_up = re.sub(r"\s+", " ", normalized_follow_up).strip()
        if re.search(r"\b(wind|windy|humidity|humid|feels like)\b", normalized_follow_up):
            unavailable_dated_measurement = True
        elif re.search(r"\b(temperature|temp|weather|condition|cloud|cloudy|sunny)\b", normalized_follow_up):
            intent = "forecast"
            temperature_focus = bool(re.search(r"\b(temperature|temp)\b", normalized_follow_up))
        else:
            unavailable_dated_measurement = True

    # 1. Safety disclaimers (independent of location or weather availability)
    if intent == "medical_disclaimer":
        reply = (
            "Medical Disclaimer: Clima provides automated weather guidance for everyday daily planning, "
            "but is not a medical tool. If you have asthma, allergies, respiratory issues, or health "
            "conditions influenced by the weather, please consult a qualified healthcare professional."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    if intent == "emergency_disclaimer":
        reply = (
            "Emergency Notice: Clima provides automated forecasts based on OpenWeather data. For civil emergency "
            "declarations, severe storm warnings, or official evacuation directives, please follow guidance from your "
            "local civil emergency services and national meteorological institute."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    # Acknowledgments need no location data, so answer them before weather guards.
    if intent == "acknowledgment":
        response = {
            "success": True,
            "intent": intent,
            "reply": handle_acknowledgment(prompt, tone_prefs),
            "location": location.get("display") or location.get("city") or "Unknown",
        }
        inherited_context = _inherited_assistant_context(history)
        if inherited_context is not None:
            response["assistant_context"] = inherited_context
        return response

    clarified_city = find_previous_location_clarification(history)
    if (
        clarified_city
        and intent in WEATHER_CONTEXT_INTENTS
        and not extract_explicit_weather_location(prompt)
        and not requested_location_matches_selected(clarified_city, location)
    ):
        reply = (
            f"I still need you to select {clarified_city} as your active location before I can answer "
            "that weather follow-up."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    if intent == "explanation" and is_contextual_explanation_follow_up(prompt):
        response = {
            "success": True,
            "intent": intent,
            "reply": handle_contextual_explanation(history, tone_prefs),
            "location": location.get("display") or location.get("city") or "Unknown",
        }
        inherited_context = _inherited_assistant_context(history)
        if inherited_context is not None:
            response["assistant_context"] = inherited_context
        return response

    # 2. Unsupported / non-weather queries
    if intent == "unsupported":
        reply = handle_unsupported(tone_prefs)
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    # 3. Location Availability Guard
    # If no location was selected (neither active in session nor saved in database),
    # inform the user directly rather than silently falling back to a hardcoded city.
    if not location.get("available") or not location.get("city"):
        reply = (
            "No location is currently selected. Please search for a city on the dashboard "
            "or set a default location in your profile so I can provide accurate weather guidance."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": "",
        }

    requested_location = extract_explicit_weather_location(prompt)
    if requested_location and not requested_location_matches_selected(requested_location, location):
        selected_location = location.get("display") or location.get("city")
        if isinstance(selected_location, str) and selected_location.strip():
            if isinstance(weather, dict) and weather.get("available") is True:
                core = (
                    f"I currently have weather information for {selected_location}. "
                    f"To check {requested_location}, please select {requested_location} "
                    "as your active location first."
                )
            else:
                core = (
                    f"The selected location is {selected_location}. I can't confirm weather "
                    f"for {requested_location} from that selection. Please select "
                    f"{requested_location} as your active location first."
                )
            reply = format_assistant_reply("", core, "", tone_prefs)
        else:
            reply = (
                f"I can't confirm weather for {requested_location} from the current selection. "
                f"Please select {requested_location} as your active location first."
            )

        # This check runs before any weather handler, so measurements from the
        # active location cannot be presented as though they belong to the request.
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    if unavailable_dated_measurement:
        requested_date = date_resolution.get("date")
        if requested_date:
            day_label = format_resolved_forecast_day(
                requested_date, location_local_date, date_expression
            ) or "that day"
            reply = f"I don't have that measurement in the forecast for {day_label} in {location.get('city')}."
        else:
            reply = f"I don't have that measurement for the selected forecast date in {location.get('city')}."
        response = {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }
        context = _unavailable_assistant_context(intent, location, date_resolution)
        if context is not None:
            response["assistant_context"] = context
        return response

    # Outdoor suitability still needs current wind and humidity; clothing has a separate exact-day forecast path.
    if intent == "outdoor" and date_resolution.get("requested"):
        local_date = parse_iso_calendar_date(location_local_date)
        target_date = parse_iso_calendar_date(date_resolution.get("date"))
        normalized_prompt = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
        date_expressions = list(FORECAST_DATE_PATTERN.finditer(normalized_prompt))
        unambiguous_today_without_metadata = (
            local_date is None and previous_context is None
            and len(date_expressions) == 1 and date_expressions[0].group(1) == "today"
        )
        if not unambiguous_today_without_metadata and (
            local_date is None or target_date is None or target_date > local_date
        ):
            subject = "Clothing advice" if intent == "clothing" else "Outdoor guidance"
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(
                    requested_date, location_local_date, date_expression
                ) or "that day"
                reply = f"{subject} for {day_label} isn't available because these recommendations use current weather observations."
            else:
                reply = f"{subject} for that forecast date is unavailable because these recommendations use current weather observations."
            response = {
                "success": True,
                "intent": intent,
                "reply": reply,
                "location": location.get("display") or location.get("city") or "Unknown",
            }
            context = _unavailable_assistant_context(intent, location, date_resolution)
            if context is not None:
                response["assistant_context"] = context
            return response

    # Each handler records the exact shared rule results used in its reply, so cards
    # cannot drift to a second evaluation or a different forecast date.
    recommendation_results = {
        "contexts": _recommendation_contexts(
            location_local_date, date_resolution, date_expression
        ),
        "results": {},
    }

    # 4. Route by weather-dependent intent
    if intent == "current_weather":
        reply = handle_current_weather(
            weather,
            location,
            tone_prefs,
            sensitivities,
            clothing_style,
            weather_focus,
            include_advice=not focused_measurement,
            prompt=prompt,
            recommendation_results=recommendation_results,
        )
    elif intent == "forecast":
        reply = handle_forecast(
            forecast,
            location,
            tone_prefs,
            date_resolution,
            location_local_date,
            previous_context is not None,
            temperature_focus,
            date_expression,
            clothing_style,
            sensitivities,
            weather_focus,
            recommendation_results,
        )
    elif intent == "clothing":
        reply = handle_clothing(
            weather,
            clothing_style,
            sensitivities,
            tone_prefs,
            location,
            date_resolution,
            location_local_date,
            previous_context is not None,
            date_expression,
            weather_focus,
            recommendation_results,
        )
    elif intent == "rain":
        reply = handle_rain(
            weather,
            forecast,
            prompt,
            clothing_style,
            weather_focus,
            sensitivities,
            tone_prefs,
            location,
            date_resolution,
            location_local_date,
            previous_context is not None,
            date_expression,
            recommendation_results,
        )
    elif intent == "outdoor":
        reply = handle_outdoor(
            weather,
            activities,
            main_activity,
            tone_prefs,
            location,
            recommendation_results,
            clothing_style,
            sensitivities,
        )
    elif intent == "alerts":
        reply = handle_alerts(weather, sensitivities, tone_prefs, location)
    elif intent == "explanation":
        reply = handle_explanation(weather, tone_prefs, location)
    else:
        reply = handle_unsupported(tone_prefs)

    response = {
        "success": True,
        "intent": intent,
        "reply": reply,
        "location": location.get("display") or location.get("city") or "Unknown",
    }
    recommendation_cards = _build_recommendation_cards(
        intent, recommendation_results, location
    )
    if recommendation_cards:
        response["recommendation_cards"] = recommendation_cards
    weather_summary = build_weather_summary(
        intent,
        weather,
        forecast,
        location,
        location_local_date,
        date_resolution,
        explicitly_current=explicitly_current,
        prompt=prompt,
        recommendation_results=recommendation_results,
    )
    if weather_summary is not None:
        response["weather_summary"] = weather_summary
    assistant_context = _build_assistant_context(
        intent,
        location,
        date_resolution,
        location_local_date,
        weather_summary,
        recommendation_cards,
        recommendation_results,
        date_expression,
    )
    if assistant_context is not None:
        response["assistant_context"] = assistant_context
    return response


if __name__ == "__main__":
    payload = read_input()
    output = process_assistant_request(payload)
    print(json.dumps(output, ensure_ascii=False))
