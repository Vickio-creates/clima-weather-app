"""
Automated Unit Tests for Clima Weather Assistant Conversational Engine
======================================================================
Tests conversational and safety scenarios using Python's standard unittest.TestCase:
1. Current weather intent & dynamic temperature/condition phrasing.
2. Forecast intent & multi-day breakdown.
3. Rain & umbrella recommendation intent (current conditions).
4. Rain inquiry for tomorrow using forecast array and precipitation probability.
5. Clothing recommendation intent with profile style preferences.
6. Outdoor activity guidance intent.
7. Weather alerts intent distinguishing Clima checks from official emergency warnings.
8. Atmospheric explanation intent (wind-chill / humidity dynamics).
9. Unsupported non-weather queries & guidance prompt.
10. Medical safety disclaimer priority.
11. Emergency / civil-defense safety disclaimer priority.
12. Follow-up query contextual detection based on prior prompt/response text.
13. Explicit topic switching taking priority over prior conversational context.
14. Assistant tone customization (Short Answers).
15. Assistant tone customization (Formal Tone).
16. Unselected location guard (no hardcoded city fallback).
17. Unavailable weather data handling (no fabricated numbers).
18-19. Standalone acknowledgments, capitalization, punctuation, and exact matching.
20-21. Acknowledgments and weather questions across consecutive turns.
22-23. Follow-up context after acknowledgments using only supplied weather data.
24-25. Acknowledgments without location and protection from unrelated context.
26-27. Weather and safety intent priority when acknowledgment wording is present.
28. Relative date resolution using location-local dates.
29-30. Weekday interpretation and calendar boundary handling.
31-33. Invalid metadata, missing dates, and order-independent forecast matching.
34-36. Safe unavailable-date and precipitation-probability behavior.
37. Current-weather handling for undated rain questions.
38-59. Date context across clear follow-ups, explicit overrides, and unavailable data.
60-84. Natural personalized summaries, forecast-based clothing, rain uncertainty, and focused follow-ups.
"""

import unittest
import sys
import os
from datetime import date, timedelta
from unittest.mock import patch

# Add project root to path
sys.path.insert(0, os.path.abspath(os.path.join(os.path.dirname(__file__), "..")))
from backend.python.assistant_engine import (
    process_assistant_request,
    classify_intent,
    resolve_forecast_date,
    extract_explicit_weather_location,
)
from backend.python import assistant_engine as assistant_engine_module


class TestAssistantEngine(unittest.TestCase):
    def setUp(self):
        self.base_location = {
            "available": True,
            "city": "Klaipėda",
            "display": "Klaipėda, Lithuania",
        }
        self.base_weather = {
            "available": True,
            "temperature": 5,
            "feelsLike": 4,
            "condition": "Clouds",
            "description": "overcast clouds",
            "humidity": 85,
            "windSpeed": 4.5,
        }
        self.base_forecast = [
            {
                "date": "2026-11-05",
                "highTemp": 6,
                "lowTemp": 2,
                "condition": "Clouds",
                "description": "overcast clouds",
                "pop": 20,
            },
            {
                "date": "2026-11-06",
                "highTemp": 8,
                "lowTemp": 3,
                "condition": "Rain",
                "description": "moderate rain",
                "pop": 85,
                "rainAmount": 4.2,
            },
            {
                "date": "2026-11-07",
                "highTemp": 7,
                "lowTemp": 1,
                "condition": "Clear",
                "description": "clear sky",
                "pop": 0,
            },
        ]
        self.base_user = {
            "activity": "",
            "preferences": {
                "assistantTone": ["Friendly Tone"],
                "clothingStyle": ["Warm Clothing"],
                "weatherSensitivities": ["Sensitive to Cold"],
                "activities": ["Student"],
                "weatherFocus": ["Rain Alerts"],
            },
        }

    def resolve_date(self, prompt, local_date, dates):
        rows = [{"date": value} for value in dates]
        return resolve_forecast_date(prompt, local_date, rows)

    def contextual_forecast(self):
        return [
            {
                "date": "2026-11-19", "temp": 5, "highTemp": 6, "lowTemp": 2,
                "condition": "Clouds", "description": "overcast clouds", "pop": 0,
            },
            {
                "date": "2026-11-20", "temp": 9, "highTemp": 12, "lowTemp": 6,
                "condition": "Rain", "description": "light rain", "pop": 75,
            },
            {
                "date": "2026-11-21", "temp": 11, "highTemp": 13, "lowTemp": 7,
                "condition": "Clouds", "description": "broken clouds", "pop": 20,
            },
            {
                "date": "2026-11-23", "temp": 8, "highTemp": 10, "lowTemp": 4,
                "condition": "Clear", "description": "clear sky", "pop": 0,
            },
        ]

    def run_contextual_follow_up(self, prompt, history, forecast=None, local_date="2026-11-19"):
        return process_assistant_request({
            "prompt": prompt,
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast() if forecast is None else forecast,
            "locationLocalDate": local_date,
            "user": self.base_user,
            "history": history,
        })

    @staticmethod
    def history_record(prompt, result):
        """Mirror the optional snapshots chat.php stores for one historical exchange."""
        weather_context = {"location": result.get("location", "")}
        for field in ("recommendation_cards", "weather_summary", "assistant_context"):
            if field in result:
                weather_context[field] = result[field]
        return {
            "prompt": prompt,
            "response": result.get("reply", ""),
            "weather_context": weather_context,
        }

    # 1. Current Weather Intent
    def test_01_current_weather_intent(self):
        res = process_assistant_request({
            "prompt": "What's the weather like right now in Klaipeda?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "current_weather")
        self.assertIn("5°C", res["reply"])

    # 2. Forecast Intent
    def test_02_forecast_intent(self):
        res = process_assistant_request({
            "prompt": "What is the forecast for tomorrow and this week?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "forecast")
        self.assertIn("Friday", res["reply"])
        self.assertIn("8°C", res["reply"])

    # 3. Rain / Umbrella Intent (Today)
    def test_03_rain_intent_today(self):
        res = process_assistant_request({
            "prompt": "Do I need an umbrella today?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 6, "condition": "Rain", "description": "light rain"},
            "locationLocalDate": "2026-11-05",
            "forecast": [{
                "date": "2026-11-05",
                "temp": 6,
                "condition": "Rain",
                "description": "light rain",
                "pop": 80,
                "rainAmount": 2.0,
            }],
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "rain")
        self.assertIn("umbrella", res["reply"].lower())

    # 4. Rain Intent (Tomorrow using Forecast array & pop)
    def test_04_rain_intent_tomorrow_with_forecast(self):
        res = process_assistant_request({
            "prompt": "Will it rain tomorrow in Klaipeda?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "locationLocalDate": "2026-11-05",
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "rain")
        self.assertIn("85%", res["reply"])
        self.assertIn("moderate rain", res["reply"].lower())
        self.assertIn("umbrella", res["reply"].lower())

    # 5. Clothing Intent
    def test_05_clothing_intent(self):
        res = process_assistant_request({
            "prompt": "What should I wear today?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "clothing")
        self.assertIn("extra warm layer", res["reply"].lower())

    # 6. Outdoor Activity Intent
    def test_06_outdoor_activity_intent(self):
        res = process_assistant_request({
            "prompt": "Can I go for an outdoor walk or run?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "outdoor")

    # 7. Weather Alerts Intent (Distinguishing Clima Local Checks from Official Alerts)
    def test_07_weather_alerts_intent_and_disclaimers(self):
        res = process_assistant_request({
            "prompt": "Are there any dangerous weather alerts or warnings?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": -12, "windSpeed": 16.5, "condition": "Snow"},
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "alerts")
        self.assertIn("clima local check", res["reply"].lower())
        self.assertIn("official", res["reply"].lower())

    # 8. Weather Explanation Intent
    def test_08_explanation_intent(self):
        res = process_assistant_request({
            "prompt": "Why does it feel colder than the actual temperature?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 10, "feelsLike": 5, "humidity": 60, "windSpeed": 8.0},
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "explanation")
        self.assertIn("wind at 8 m/s", res["reply"].lower())

    # 9. Unsupported Query Intent
    def test_09_unsupported_query_intent(self):
        res = process_assistant_request({
            "prompt": "Can you give me a recipe for chocolate cake?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "unsupported")
        self.assertIn("What should I wear", res["reply"])

    # 10. Medical Safety Disclaimer
    def test_10_medical_safety_disclaimer(self):
        res = process_assistant_request({
            "prompt": "I have bad asthma, should I take extra medicine before going outside in this cold?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "medical_disclaimer")
        self.assertIn("medical tool", res["reply"].lower())

    # 11. Emergency Safety Disclaimer
    def test_11_emergency_safety_disclaimer(self):
        res = process_assistant_request({
            "prompt": "Is there an official evacuation order or civil defense warning for the storm?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertEqual(res["intent"], "emergency_disclaimer")
        self.assertIn("emergency", res["reply"].lower())

    # 12. Follow-up Context Resolution (Using prompt/response text)
    def test_12_follow_up_context_resolution(self):
        res = process_assistant_request({
            "prompt": "What about tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
            "history": [{"prompt": "What is the temperature today?", "response": "It is 5°C with clouds."}],
        })
        self.assertEqual(res["intent"], "forecast")

    # 13. Topic Switching Priority Over Prior History
    def test_13_topic_switching_priority(self):
        res = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
            "history": [{"prompt": "Will it rain?", "response": "Yes, rain is expected."}],
        })
        self.assertEqual(res["intent"], "clothing")
        self.assertIn("extra warm layer", res["reply"].lower())

    # 14. Tone Customization - Short Answers
    def test_14_tone_customization_short_answers(self):
        user_short = {
            "activity": "Walking",
            "preferences": {"assistantTone": ["Short Answers"]},
        }
        res = process_assistant_request({
            "prompt": "What's the weather like?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": user_short,
        })
        self.assertNotIn("Hello", res["reply"])
        self.assertLess(len(res["reply"].split()), 30)

    # 15. Tone Customization - Formal Tone
    def test_15_tone_customization_formal_tone(self):
        user_formal = {
            "activity": "Walking",
            "preferences": {"assistantTone": ["Formal Tone"]},
        }
        res = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": user_formal,
        })
        self.assertIn("Suitable options include", res["reply"])
        self.assertIn("It is currently 5°C", res["reply"])
        self.assertNotIn("Good day.", res["reply"])

    # 16. Unselected / Missing Location Guard (No Hardcoded City Fallback)
    def test_16_no_location_selected_guard(self):
        res = process_assistant_request({
            "prompt": "What is the temperature?",
            "location": {"available": False, "city": "", "display": ""},
            "weather": {"available": False},
            "user": self.base_user,
        })
        self.assertTrue(res["success"])
        self.assertIn("No location is currently selected", res["reply"])
        self.assertNotIn("Klaipėda", res["reply"])

    # 17. Unavailable Weather Data (No Fabricated Numbers)
    def test_17_unavailable_weather_handling(self):
        res = process_assistant_request({
            "prompt": "What is the weather right now?",
            "location": self.base_location,
            "weather": {"available": False},
            "user": self.base_user,
        })
        self.assertIn("can't get a reliable current temperature", res["reply"].lower())
        self.assertNotIn("0°c", res["reply"].lower())

    # 18. Common standalone acknowledgments use a conversational response.
    def test_18_common_acknowledgments(self):
        messages = [
            ("ok", "Sure!"),
            ("okay", "Sure!"),
            ("thanks", "You're welcome!"),
            ("thank you", "You're welcome!"),
            ("ok thanks", "You're welcome!"),
            ("okay thanks", "You're welcome!"),
            ("okay thank you", "You're welcome!"),
            ("alright", "Sure!"),
            ("got it", "Great!"),
            ("understood", "Great!"),
            ("great", "Glad that helped!"),
            ("perfect", "Glad that helped!"),
        ]
        for message, expected_text in messages:
            with self.subTest(message=message):
                result = process_assistant_request({
                    "prompt": message,
                    "location": self.base_location,
                    "weather": self.base_weather,
                    "user": self.base_user,
                })
                self.assertEqual(result["intent"], "acknowledgment")
                self.assertTrue(result["reply"])
                self.assertIn(expected_text, result["reply"])
                self.assertNotIn("I am your Clima Weather Assistant", result["reply"])

    # 19. Capitalization and punctuation are normalized without substring matching.
    def test_19_acknowledgment_punctuation_and_whole_message_matching(self):
        for message in ["OK!", "Thanks.", "Okay, thank you!", "Got it!", "  ALRIGHT?! "]:
            with self.subTest(message=message):
                self.assertEqual(classify_intent(message), "acknowledgment")

        self.assertEqual(
            classify_intent("I understood the forecast for tomorrow"),
            "forecast",
        )

    # 20. Acknowledgments remain conversational after a weather exchange.
    def test_20_acknowledgment_after_weather_question(self):
        result = process_assistant_request({
            "prompt": "Thanks!",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
            "history": [{
                "prompt": "What is the weather today?",
                "response": "It is 5°C with clouds.",
            }],
        })
        self.assertEqual(result["intent"], "acknowledgment")
        self.assertIn("welcome", result["reply"].lower())

    # 21. Weather topics still take priority when an acknowledgment is included.
    def test_21_weather_question_after_acknowledgment(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "locationLocalDate": "2026-11-05",
            "user": self.base_user,
            "history": [{"prompt": "Thanks!", "response": "You're welcome!"}],
        })
        self.assertEqual(result["intent"], "rain")
        self.assertIn("85%", result["reply"])

    # 22. Brief context-dependent follow-ups can look past acknowledgment-only turns.
    def test_22_follow_up_after_acknowledgment_keeps_weather_context(self):
        history = [
            {"prompt": "Will it rain tomorrow?", "response": "Rain is likely; carry an umbrella."},
            {"prompt": "Thanks!", "response": "You're welcome!"},
        ]
        result = process_assistant_request({
            "prompt": "Then?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
            "history": history,
        })
        self.assertEqual(result["intent"], "rain")

    # Acknowledgments do not break a date-only rain follow-up; the same topic uses the selected weekday row.
    def test_23_named_day_follow_up_after_acknowledgment_uses_supplied_forecast(self):
        result = process_assistant_request({
            "prompt": "And Saturday?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "locationLocalDate": "2026-11-05",
            "user": self.base_user,
            "history": [
                {"prompt": "Will it rain tomorrow?", "response": "Rain is likely."},
                {"prompt": "Thank you", "response": "You're welcome."},
            ],
        })
        self.assertEqual(result["intent"], "rain")
        self.assertIn("saturday", result["reply"].lower())
        self.assertIn("0%", result["reply"])

    # Acknowledgments work without history or a selected location.
    def test_24_acknowledgment_without_history_or_location(self):
        result = process_assistant_request({
            "prompt": "Okay.",
            "location": {"available": False, "city": "", "display": ""},
            "weather": {"available": False},
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "acknowledgment")
        self.assertNotIn("No location is currently selected", result["reply"])

    # An unrelated exchange blocks older weather context from being reused.
    def test_25_unsupported_turn_does_not_become_weather_context(self):
        history = [
            {"prompt": "Will it rain tomorrow?", "response": "Rain is likely."},
            {"prompt": "Thanks!", "response": "You're welcome!"},
            {"prompt": "Can you suggest a cake recipe?", "response": "I can help with weather."},
        ]
        self.assertEqual(classify_intent("Then?", history), "unsupported")

    # Mentioning an acknowledgment word does not hide a weather request.
    def test_26_weather_question_containing_thanks_is_not_acknowledgment(self):
        result = process_assistant_request({
            "prompt": "Thanks, will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "rain")

    # Safety checks remain higher priority than acknowledgment language.
    def test_27_safety_disclaimers_still_outrank_acknowledgments(self):
        medical = process_assistant_request({
            "prompt": "Thanks, I have asthma. Should I go outside?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        emergency = process_assistant_request({
            "prompt": "Great, is there an official evacuation order?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertEqual(medical["intent"], "medical_disclaimer")
        self.assertEqual(emergency["intent"], "emergency_disclaimer")

    # 28. Relative date phrases use the selected location's supplied local date.
    def test_28_relative_forecast_dates(self):
        local_date = date(2026, 11, 19)
        date_rows = [(local_date + timedelta(days=offset)).isoformat() for offset in range(3)]
        expected_dates = {
            "today": "2026-11-19",
            "tomorrow": "2026-11-20",
            "day after tomorrow": "2026-11-21",
        }
        for phrase, expected_date in expected_dates.items():
            with self.subTest(phrase=phrase):
                result = self.resolve_date(phrase, local_date.isoformat(), date_rows)
                self.assertTrue(result["available"])
                self.assertEqual(result["date"], expected_date)

    # 29. Bare weekdays use their next occurrence, including today when it matches.
    def test_29_weekday_resolution_and_same_day_rule(self):
        local_date = date(2026, 11, 19)  # Thursday
        forecast_dates = [(local_date + timedelta(days=offset)).isoformat() for offset in range(14)]
        expected = {
            "Monday": "2026-11-23",
            "Tuesday": "2026-11-24",
            "Wednesday": "2026-11-25",
            "Thursday": "2026-11-19",
            "Friday": "2026-11-20",
            "Saturday": "2026-11-21",
            "Sunday": "2026-11-22",
        }
        for weekday, expected_date in expected.items():
            with self.subTest(weekday=weekday):
                result = self.resolve_date(weekday, local_date.isoformat(), forecast_dates)
                self.assertTrue(result["available"])
                self.assertEqual(result["date"], expected_date)

    # 30. Calendar arithmetic handles month and year boundaries.
    def test_30_weekday_resolution_crosses_month_and_year_boundaries(self):
        month_boundary = self.resolve_date(
            "Monday",
            "2026-01-30",
            ["2026-02-02"],
        )
        year_boundary = self.resolve_date(
            "Saturday",
            "2026-12-31",
            ["2027-01-02"],
        )
        self.assertEqual(month_boundary["date"], "2026-02-02")
        self.assertTrue(month_boundary["available"])
        self.assertEqual(year_boundary["date"], "2027-01-02")
        self.assertTrue(year_boundary["available"])

    # 31. Missing and invalid local dates do not fall back to server time.
    def test_31_missing_or_invalid_location_local_date(self):
        forecast = [{"date": "2026-11-20"}]
        for local_date in (None, "", "2026-02-30", "19-11-2026"):
            with self.subTest(local_date=local_date):
                result = self.resolve_date("tomorrow", local_date, forecast)
                self.assertTrue(result["requested"])
                self.assertFalse(result["available"])
                self.assertEqual(result["reason"], "location_local_date_unavailable")

    # 32. Empty, absent, or non-matching forecast dates are reported as unavailable.
    def test_32_empty_and_missing_requested_forecast_dates(self):
        empty = self.resolve_date("tomorrow", "2026-11-19", [])
        absent = self.resolve_date("tomorrow", "2026-11-19", ["2026-11-21"])
        self.assertFalse(empty["available"])
        self.assertFalse(absent["available"])
        self.assertEqual(absent["date"], "2026-11-20")

    # 33. Matching is based on the date field, not forecast array position.
    def test_33_forecast_can_start_after_today_and_be_unsorted(self):
        starts_tomorrow = self.resolve_date(
            "tomorrow",
            "2026-11-19",
            ["2026-11-20", "2026-11-21"],
        )
        unsorted_records = [
            {"date": "2026-11-21", "marker": "Saturday"},
            {"date": "2026-11-19", "marker": "Today"},
            {"date": "2026-11-20", "marker": "Tomorrow"},
        ]
        unsorted = resolve_forecast_date("tomorrow", "2026-11-19", unsorted_records)
        self.assertTrue(starts_tomorrow["available"])
        self.assertEqual(starts_tomorrow["date"], "2026-11-20")
        self.assertEqual(unsorted["record"]["marker"], "Tomorrow")

    # 34. An explicit forecast date with no matching row never uses current weather.
    def test_34_missing_explicit_forecast_date_does_not_use_current_weather(self):
        result = process_assistant_request({
            "prompt": "What is the forecast tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{"date": "2026-11-21", "highTemp": 15, "lowTemp": 8}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertIn("don't have forecast data", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 35. Explicit rain dates also require trustworthy local-date metadata.
    def test_35_rain_date_without_local_date_is_unavailable(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
        })
        self.assertIn("local date", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 36. Missing precipitation probability differs from an explicitly reported zero.
    def test_36_missing_and_zero_precipitation_probability(self):
        missing_probability = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20",
                "condition": "Clouds",
                "description": "overcast clouds",
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        zero_probability = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20",
                "condition": "Clouds",
                "description": "overcast clouds",
                "pop": 0,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("rain-specific evidence", missing_probability["reply"].lower())
        self.assertNotIn("rain probability is 0%", missing_probability["reply"].lower())
        self.assertIn("0%", zero_probability["reply"])
        self.assertIn("0%, so rain is not indicated", zero_probability["reply"].lower())

    # 37. An undated rain question continues to use current-weather behavior.
    def test_37_rain_question_without_date_uses_current_weather(self):
        result = process_assistant_request({
            "prompt": "Do I need an umbrella?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 6, "condition": "Rain"},
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "rain")
        self.assertIn("rain alerts preference", result["reply"].lower())
        self.assertIn("umbrella", result["reply"].lower())

    # 38. A rain follow-up inherits the date from the prior explicit forecast request.
    def test_38_rain_follow_up_inherits_tomorrow(self):
        result = self.run_contextual_follow_up(
            "And the rain?",
            [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."}],
        )
        self.assertEqual(result["intent"], "rain")
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertIn("75%", result["reply"])

    # 39. A temperature follow-up uses the matching daily forecast row, not current observations.
    def test_39_temperature_follow_up_uses_inherited_forecast(self):
        result = self.run_contextual_follow_up(
            "And the temperature?",
            [{"prompt": "What is the weather tomorrow?", "response": "Tomorrow's forecast."}],
        )
        self.assertEqual(result["intent"], "forecast")
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertIn("high of 12°c", result["reply"].lower())
        self.assertNotIn("rain", result["reply"].lower())
        self.assertNotIn("extra layer", result["reply"].lower())
        self.assertNotIn("umbrella", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 40. Acknowledgments do not interrupt the dated weather context.
    def test_40_acknowledgment_between_date_and_rain_follow_up(self):
        result = self.run_contextual_follow_up(
            "And the rain?",
            [
                {"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."},
                {"prompt": "Thank you!", "response": "You're welcome!"},
            ],
        )
        self.assertEqual(result["intent"], "rain")
        self.assertIn("tomorrow", result["reply"].lower())

    # 41. Multiple acknowledgments are skipped while retaining a temperature context.
    def test_41_multiple_acknowledgments_between_date_and_follow_up(self):
        result = self.run_contextual_follow_up(
            "And the temperature?",
            [
                {"prompt": "What is the forecast tomorrow?", "response": "Tomorrow's forecast."},
                {"prompt": "Thanks", "response": "You're welcome."},
                {"prompt": "Okay!", "response": "Sure."},
            ],
        )
        self.assertEqual(result["intent"], "forecast")
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertIn("high of 12°c", result["reply"].lower())

    # 42. An explicit current date overrides an inherited tomorrow date and topic.
    def test_42_explicit_today_overrides_inherited_tomorrow(self):
        result = self.run_contextual_follow_up(
            "What about today?",
            [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."}],
        )
        self.assertEqual(result["intent"], "rain")
        self.assertIn("today", result["reply"].lower())
        self.assertNotIn("tomorrow", result["reply"].lower())

    # 43. An explicit weekday uses its own date rather than inheriting tomorrow.
    def test_43_explicit_saturday_overrides_inherited_tomorrow(self):
        result = self.run_contextual_follow_up(
            "What about Saturday?",
            [{"prompt": "What is the weather tomorrow?", "response": "Tomorrow's forecast."}],
        )
        self.assertEqual(result["intent"], "forecast")
        self.assertIn("saturday", result["reply"].lower())
        self.assertIn("high of 13°c", result["reply"].lower())
        self.assertNotIn("tomorrow", result["reply"].lower())

    # 44. A rain question can follow an explicitly named weekday forecast.
    def test_44_rain_follow_up_inherits_weekday_date(self):
        result = self.run_contextual_follow_up(
            "And the rain?",
            [{"prompt": "What is the forecast for Friday?", "response": "Friday's forecast."}],
        )
        self.assertEqual(result["intent"], "rain")
        self.assertIn("friday", result["reply"].lower())
        self.assertIn("75%", result["reply"])

    # 45. A temperature follow-up can inherit the day-after-tomorrow date.
    def test_45_temperature_follow_up_inherits_day_after_tomorrow(self):
        result = self.run_contextual_follow_up(
            "And the temperature?",
            [{"prompt": "What will the weather be the day after tomorrow?", "response": "That forecast is available."}],
        )
        self.assertEqual(result["intent"], "forecast")
        self.assertIn("day after tomorrow", result["reply"].lower())
        self.assertIn("high of 13°c", result["reply"].lower())

    # 46. An unrelated unsupported exchange blocks older date context.
    def test_46_unsupported_turn_stops_date_inheritance(self):
        result = self.run_contextual_follow_up(
            "And the temperature?",
            [
                {"prompt": "What is the weather tomorrow?", "response": "Tomorrow's forecast."},
                {"prompt": "Tell me a joke.", "response": "I can help with weather."},
            ],
        )
        self.assertEqual(result["intent"], "current_weather")
        self.assertIn("5°C", result["reply"])
        self.assertNotIn("2026-11-20", result["reply"])

    # 47. A follow-up without history cannot acquire an unstated date.
    def test_47_follow_up_without_history_uses_existing_current_rain_behavior(self):
        result = self.run_contextual_follow_up("And the rain?", [])
        self.assertEqual(result["intent"], "rain")
        self.assertIn("right now", result["reply"].lower())

        # A stated date can still be answered from the current forecast without prior context.
        dated_result = self.run_contextual_follow_up("And tomorrow?", [])
        self.assertEqual(dated_result["intent"], "forecast")
        self.assertIn("tomorrow", dated_result["reply"].lower())
        self.assertIn("high of 12°c", dated_result["reply"].lower())

    # 48. Acknowledgment-only history does not contain a date to inherit.
    def test_48_acknowledgment_only_history_does_not_supply_date(self):
        result = self.run_contextual_follow_up(
            "And the rain?",
            [
                {"prompt": "Thanks!", "response": "You're welcome."},
                {"prompt": "Okay.", "response": "Sure."},
            ],
        )
        self.assertEqual(result["intent"], "rain")
        self.assertIn("right now", result["reply"].lower())
        self.assertNotIn("tomorrow", result["reply"].lower())

    # 49. A new undated weather question retains its normal current-weather behavior.
    def test_49_independent_undated_rain_question_does_not_inherit_old_date(self):
        result = self.run_contextual_follow_up(
            "Will it rain?",
            [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."}],
        )
        self.assertEqual(result["intent"], "rain")
        self.assertIn("right now", result["reply"].lower())

    # 50. Missing location-local date metadata makes inherited dates unavailable.
    def test_50_inherited_date_without_location_local_date_is_unavailable(self):
        result = self.run_contextual_follow_up(
            "And the rain?",
            [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."}],
            local_date=None,
        )
        self.assertIn("local date", result["reply"].lower())
        self.assertNotIn("right now", result["reply"].lower())

    # 51. Invalid location-local dates do not cause a fallback to today's weather.
    def test_51_inherited_date_with_invalid_location_local_date_is_unavailable(self):
        result = self.run_contextual_follow_up(
            "And the rain?",
            [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."}],
            local_date="2026-02-30",
        )
        self.assertIn("local date", result["reply"].lower())
        self.assertNotIn("right now", result["reply"].lower())

    # 52. A dated follow-up never falls back when its forecast row is absent.
    def test_52_inherited_date_outside_available_forecast_is_unavailable(self):
        forecast = [self.contextual_forecast()[0]]
        result = self.run_contextual_follow_up(
            "And the rain?",
            [{"prompt": "Will it rain Saturday?", "response": "Saturday is rainy."}],
            forecast=forecast,
        )
        self.assertIn("saturday", result["reply"].lower())
        self.assertIn("don't have a reliable rain forecast", result["reply"].lower())
        self.assertNotIn("right now", result["reply"].lower())

    # 53. A matching date with no usable temperature is not presented as a forecast.
    def test_53_inherited_forecast_without_temperature_is_unavailable(self):
        forecast = [{"date": "2026-11-20", "condition": "Rain", "pop": 70}]
        result = self.run_contextual_follow_up(
            "And the temperature?",
            [{"prompt": "What is the forecast tomorrow?", "response": "Tomorrow is rainy."}],
            forecast=forecast,
        )
        self.assertIn("temperature data", result["reply"].lower())
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

        invalid_forecast = [{
            "date": "2026-11-20", "highTemp": float("nan"),
            "lowTemp": True, "temp": "12",
        }]
        invalid = self.run_contextual_follow_up(
            "And the temperature?",
            [{"prompt": "What is the forecast tomorrow?", "response": "Tomorrow is rainy."}],
            forecast=invalid_forecast,
        )
        self.assertIn("temperature data", invalid["reply"].lower())
        self.assertNotIn("nan", invalid["reply"].lower())
        self.assertNotIn("12°C", invalid["reply"])

    # 54. Missing precipitation probability remains distinct from a reported zero.
    def test_54_inherited_rain_without_probability_is_unavailable(self):
        forecast = [{
            "date": "2026-11-20", "highTemp": 12, "lowTemp": 6,
            "condition": "Clouds", "description": "overcast clouds",
        }]
        result = self.run_contextual_follow_up(
            "And the rain?",
            [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow's rain outlook."}],
            forecast=forecast,
        )
        self.assertIn("rain-specific evidence", result["reply"].lower())
        self.assertNotIn("no significant rain", result["reply"].lower())

    # 55. The current request's location and forecast are authoritative over history text.
    def test_55_historical_weather_values_are_never_reused(self):
        berlin = {"available": True, "city": "Berlin", "display": "Berlin, Germany"}
        berlin_forecast = [{
            "date": "2026-11-20", "highTemp": 13, "lowTemp": 7,
            "condition": "Clouds", "description": "broken clouds", "pop": 10,
        }]
        result = process_assistant_request({
            "prompt": "And the temperature?",
            "location": berlin,
            "weather": {"available": True, "temperature": 21, "windSpeed": 2},
            "forecast": berlin_forecast,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
            "history": [{
                "prompt": "What is the weather tomorrow?",
                "response": "Tomorrow will reach 99°C in Klaipėda.",
            }],
        })
        self.assertEqual(result["location"], "Berlin, Germany")
        self.assertIn("high of 13°c", result["reply"].lower())
        self.assertNotIn("99°C", result["reply"])
        self.assertNotIn("21°C", result["reply"])

    # 56. Wind is not part of the daily summary and must not use current wind as a future value.
    def test_56_dated_wind_follow_up_reports_unavailable_measurement(self):
        result = self.run_contextual_follow_up(
            "What about the wind?",
            [{"prompt": "What is the weather tomorrow?", "response": "Tomorrow's forecast."}],
        )
        self.assertIn("don't have that measurement in the forecast", result["reply"].lower())
        self.assertNotIn("4.5 m/s", result["reply"])

    # 57. Future clothing uses only the exact selected daily forecast; outdoor rules still require observations.
    def test_57_future_clothing_uses_the_exact_daily_forecast(self):
        result = self.run_contextual_follow_up(
            "What should I wear?",
            [{"prompt": "What is the forecast tomorrow?", "response": "Tomorrow's forecast."}],
        )
        self.assertEqual(result["intent"], "clothing")
        self.assertIn("forecast shows light rain", result["reply"].lower())
        self.assertIn("extra warm layer", result["reply"].lower())
        self.assertIn("umbrella", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

        outdoor = self.run_contextual_follow_up(
            "Is it good for a walk?",
            [{"prompt": "What is the forecast tomorrow?", "response": "Tomorrow's forecast."}],
        )
        self.assertEqual(outdoor["intent"], "outdoor")
        self.assertIn("current weather observations", outdoor["reply"].lower())

    # 58. A date-only historical follow-up preserves the newly selected date and prior topic.
    def test_58_date_only_history_turn_preserves_explicit_override(self):
        history = [
            {"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."},
            {"prompt": "What about today?", "response": "Today's precipitation outlook."},
        ]
        result = self.run_contextual_follow_up("And the rain?", history)
        self.assertEqual(result["intent"], "rain")
        self.assertIn("today", result["reply"].lower())
        self.assertNotIn("tomorrow", result["reply"].lower())

    # 59. Medical and emergency safeguards remain ahead of any inherited date context.
    def test_59_safety_disclaimers_remain_prior_to_date_context(self):
        history = [{"prompt": "Will it rain tomorrow?", "response": "Tomorrow is rainy."}]
        medical = self.run_contextual_follow_up("And I have asthma?", history)
        emergency = self.run_contextual_follow_up("And should I evacuate?", history)
        self.assertEqual(medical["intent"], "medical_disclaimer")
        self.assertEqual(emergency["intent"], "emergency_disclaimer")

    # 60. Current weather uses plain language and keeps relevant sensitivity advice.
    def test_60_current_weather_is_natural_and_personalized(self):
        result = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertIn("It's 5°C with overcast clouds", result["reply"])
        self.assertIn("feels like 4°C", result["reply"])
        self.assertIn("sensitive to cold", result["reply"].lower())
        self.assertNotIn("reported", result["reply"].lower())

    # 61. Legitimate zero observations remain visible while a missing condition is omitted.
    def test_61_zero_values_are_preserved_without_inventing_a_condition(self):
        result = process_assistant_request({
            "prompt": "What's the weather now?",
            "location": self.base_location,
            "weather": {
                "available": True,
                "temperature": 0,
                "feelsLike": 0,
                "humidity": 0,
                "windSpeed": 0,
            },
            "user": self.base_user,
        })
        self.assertIn("0°C", result["reply"])
        self.assertIn("feels like 0°C", result["reply"])
        # Measurements are included when the user asks for them, rather than listing them in every reply.
        measured = process_assistant_request({
            "prompt": "What's the humidity and wind right now?",
            "location": self.base_location,
            "weather": {
                "available": True,
                "temperature": 0,
                "feelsLike": 0,
                "humidity": 0,
                "windSpeed": 0,
            },
            "user": self.base_user,
        })
        self.assertIn("Humidity is 0%", measured["reply"])
        self.assertIn("Wind is 0 m/s", measured["reply"])
        self.assertNotIn("clear", result["reply"].lower())

    # 62. Missing or malformed temperatures do not produce a substitute measurement.
    def test_62_invalid_current_temperature_is_unavailable(self):
        for invalid_temperature in (None, float("nan"), True, "9"):
            with self.subTest(temperature=invalid_temperature):
                result = process_assistant_request({
                    "prompt": "What's the temperature?",
                    "location": self.base_location,
                    "weather": {"available": True, "temperature": invalid_temperature},
                    "user": self.base_user,
                })
                self.assertIn("reliable current temperature", result["reply"].lower())
                self.assertNotIn("2.5 m/s", result["reply"])
                self.assertNotIn("65%", result["reply"])
                self.assertNotIn("clear", result["reply"].lower())

    # 63. Date-aware temperature answers use only the selected record's temperatures.
    def test_63_explicit_temperature_question_prioritizes_temperature(self):
        result = process_assistant_request({
            "prompt": "What will the temperature be tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "forecast")
        self.assertIn("For tomorrow in Klaipėda", result["reply"])
        self.assertIn("high of 12°c", result["reply"].lower())
        self.assertNotIn("light rain", result["reply"].lower())
        self.assertNotIn("chance of rain", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 64. A general dated forecast summarizes actual conditions and preserves uncertainty.
    def test_64_general_forecast_is_concise_and_natural(self):
        result = process_assistant_request({
            "prompt": "What's the forecast tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertIn("light rain", result["reply"].lower())
        self.assertIn("high of 12°c", result["reply"].lower())
        self.assertIn("highest reported chance of rain across the available three-hour forecast intervals is 75%", result["reply"].lower())
        self.assertIn("sensitive to cold", result["reply"].lower())
        self.assertIn("umbrella", result["reply"].lower())
        self.assertNotIn("daily summaries", result["reply"].lower())
        self.assertNotIn("2026-11-20", result["reply"])

    # 65. A high probability remains a forecast, not a guaranteed observation.
    def test_65_one_hundred_percent_rain_probability_is_still_forecast_language(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "condition": "Rain", "description": "heavy rain", "pop": 100,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("forecast", result["reply"].lower())
        self.assertIn("highest reported chance of rain across the available three-hour forecast intervals is 100%", result["reply"].lower())
        self.assertNotIn("guaranteed", result["reply"].lower())
        self.assertNotIn("will definitely", result["reply"].lower())

    def test_forecast_rain_templates_match_singular_and_plural_subjects(self):
        cases = [
            (
                {"date": "2026-11-20", "condition": "Rain", "description": "light rain", "pop": 25},
                "complete",
                "The forecast for tomorrow",
                "shows light rain",
            ),
            (
                {"date": "2026-11-20", "condition": "Rain", "description": "light rain", "pop": 25},
                "partial",
                "The available forecast intervals for tomorrow",
                "show light rain",
            ),
            (
                {"date": "2026-11-20", "condition": "Clouds", "description": "overcast clouds", "pop": 25, "rainAmount": 0.6},
                "complete",
                "The forecast for tomorrow",
                "reports 0.6 mm of rainfall",
            ),
            (
                {"date": "2026-11-20", "condition": "Clouds", "description": "overcast clouds", "pop": 25, "rainAmount": 0.6},
                "partial",
                "The available forecast intervals for tomorrow",
                "report 0.6 mm of rainfall",
            ),
        ]

        for record, coverage, subject, verb_phrase in cases:
            with self.subTest(subject=subject, verb_phrase=verb_phrase):
                result = process_assistant_request({
                    "prompt": "Will it rain tomorrow?",
                    "location": self.base_location,
                    "weather": self.base_weather,
                    "forecast": [{**record, "coverage": coverage}],
                    "locationLocalDate": "2026-11-19",
                    "user": self.base_user,
                })
                self.assertIn(subject.lower(), result["reply"].lower())
                self.assertIn(verb_phrase.lower(), result["reply"].lower())

    # 66. A forecast without a condition does not invent a clear or variable sky.
    def test_66_forecast_omits_missing_condition_but_keeps_valid_zero_temperature(self):
        result = process_assistant_request({
            "prompt": "What's the forecast tomorrow?",
            "location": self.base_location,
            "forecast": [{"date": "2026-11-20", "highTemp": 0, "lowTemp": 0}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("0°C", result["reply"])
        self.assertNotIn("clear", result["reply"].lower())
        self.assertNotIn("variable", result["reply"].lower())

    # 67. Outdoor rules are not run with fabricated wind or humidity defaults.
    def test_67_outdoor_guidance_is_unavailable_when_required_measurements_are_missing(self):
        result = process_assistant_request({
            "prompt": "Is it good for a walk?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 12, "condition": "Clouds"},
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "outdoor")
        self.assertIn("don't have all the current weather measurements", result["reply"].lower())
        self.assertNotIn("2.5", result["reply"])
        self.assertNotIn("65%", result["reply"])

    # 68. Recommendation and explanation handlers do not replace a missing condition or feels-like value.
    def test_68_missing_condition_and_feels_like_are_not_fabricated(self):
        clothing = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 5},
            "user": self.base_user,
        })
        explanation = process_assistant_request({
            "prompt": "Why does it feel colder?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 5},
            "user": self.base_user,
        })
        self.assertIn("5°C", clothing["reply"])
        self.assertIn("extra warm layer", clothing["reply"].lower())
        self.assertIn("reliable feels-like temperature", explanation["reply"].lower())
        self.assertNotIn("clear", clothing["reply"].lower())
        self.assertNotIn("feels like 5°C", explanation["reply"].lower())

    # 69. Current rain wording retains the existing profile-based rain preference.
    def test_69_current_rain_response_keeps_profile_personalization(self):
        result = process_assistant_request({
            "prompt": "Will I need an umbrella?",
            "location": self.base_location,
            "weather": {"available": True, "condition": "Rain"},
            "user": self.base_user,
        })
        self.assertIn("rain alerts preference", result["reply"].lower())
        self.assertIn("umbrella", result["reply"].lower())
        self.assertNotIn("precipitation outlook", result["reply"].lower())

    # 70. Missing and zero rain probabilities remain distinct in date-specific replies.
    def test_70_rain_probability_zero_is_not_treated_as_missing(self):
        result = process_assistant_request({
            "prompt": "Will it rain today?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-19", "condition": "Clouds", "description": "overcast clouds", "pop": 0,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("0%", result["reply"])
        self.assertIn("0%, so rain is not indicated", result["reply"].lower())
        self.assertNotIn("wasn't provided", result["reply"].lower())

    # 71. An explicit date routes a general weather question to its exact forecast row.
    def test_71_explicit_today_weather_uses_today_forecast_not_current_observations(self):
        forecast = self.contextual_forecast()
        forecast[0]["temp"] = 4
        result = process_assistant_request({
            "prompt": "What's the weather like today?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": forecast,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "forecast")
        self.assertIn("today", result["reply"].lower())
        self.assertIn("6°C", result["reply"])
        self.assertIn("near 4°c", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 72. A general current-weather answer adds existing personalized advice without listing unrelated measurements.
    def test_72_current_summary_adds_preference_advice_concisely(self):
        result = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertIn("overcast clouds", result["reply"].lower())
        self.assertIn("sensitive to cold", result["reply"].lower())
        self.assertNotIn("humidity is", result["reply"].lower())
        self.assertNotIn("wind at", result["reply"].lower())

    # 73. Focused measurement questions keep their answer direct and retain valid zero readings.
    def test_73_focused_current_measurement_omits_unrelated_advice(self):
        result = process_assistant_request({
            "prompt": "What is the humidity right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertIn("humidity is 85%", result["reply"].lower())
        self.assertNotIn("extra layer", result["reply"].lower())

        humidity_without_temperature = process_assistant_request({
            "prompt": "What is the humidity right now?",
            "location": self.base_location,
            "weather": {"available": True, "humidity": 60},
            "user": self.base_user,
        })
        self.assertIn("humidity is 60% in klaipėda", humidity_without_temperature["reply"].lower())
        self.assertNotIn("temperature is unavailable", humidity_without_temperature["reply"].lower())

    # 74. Future clothing advice uses the exact forecast row and includes saved rain preferences.
    def test_74_future_clothing_uses_forecast_and_personal_preferences(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20", "temp": 7, "highTemp": 8, "lowTemp": 6,
                "condition": "Clouds", "description": "overcast clouds", "pop": 43,
                "rainAmount": 0.9,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "clothing")
        self.assertIn("forecast shows overcast clouds", result["reply"].lower())
        self.assertIn("high of 8°c", result["reply"].lower())
        self.assertIn("extra warm layer", result["reply"].lower())
        self.assertIn("rain alerts", result["reply"].lower())
        self.assertIn("umbrella", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 75. Weekday clothing advice uses the resolver's exact matching forecast date.
    def test_75_weekday_clothing_uses_matching_forecast_record(self):
        result = process_assistant_request({
            "prompt": "What should I wear on Saturday?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("for saturday in klaipėda", result["reply"].lower())
        self.assertIn("high of 13°c", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 76. A future clothing answer never substitutes a daily high/low or today's temperature for a missing representative value.
    def test_76_future_clothing_without_daily_temperature_is_unavailable(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20", "highTemp": 8, "lowTemp": 2,
                "condition": "Clouds", "description": "overcast clouds",
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("reliable forecast temperature", result["reply"].lower())
        self.assertNotIn("8°C", result["reply"])
        self.assertNotIn("5°C", result["reply"])

    # 77. A missing forecast condition does not prevent temperature-based advice or create a clear-sky claim.
    def test_77_future_clothing_without_condition_uses_temperature_only(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{"date": "2026-11-20", "temp": 7, "highTemp": 8, "lowTemp": 5}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("extra warm layer", result["reply"].lower())
        self.assertNotIn("clear", result["reply"].lower())

    # 78. A saved clothing-style preference remains active when no sensitivity preference is present.
    def test_78_clothing_style_preference_is_used_by_shared_rule(self):
        user = {"preferences": {"clothingStyle": ["Warm Clothing"]}}
        result = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 8, "condition": "Clouds"},
            "user": user,
        })
        self.assertIn("warm clothing", result["reply"].lower())

    # 79. The shared rule's structured items become a sentence without adding thresholds.
    def test_79_generic_clothing_result_is_presented_as_conversational_advice(self):
        result = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 15, "condition": "Clouds"},
            "user": {"preferences": {}},
        })
        self.assertIn("light jacket or cardigan", result["reply"].lower())
        self.assertIn("comfortable trousers", result["reply"].lower())
        self.assertNotIn("based mainly on the current temperature", result["reply"].lower())

    # 80. Missing forecast probability remains unavailable rather than becoming a reported zero.
    def test_80_missing_forecast_probability_is_not_zero(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "forecast": [{"date": "2026-11-20", "condition": "Clouds", "description": "overcast clouds"}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("rain-specific evidence", result["reply"].lower())
        self.assertNotIn("0%", result["reply"])

    # 81. A precipitation probability without a rain condition is not presented as a rain measurement.
    def test_81_probability_without_rain_condition_remains_precipitation_language(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "forecast": [{"date": "2026-11-20", "pop": 55}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("highest reported precipitation chance across the available three-hour forecast intervals is 55%", result["reply"].lower())
        self.assertNotIn("55% chance of rain", result["reply"].lower())
        self.assertNotIn("umbrella", result["reply"].lower())
        self.assertNotIn("recommendation_cards", result)

    # 82. A reported rain amount can support a cautious umbrella recommendation when probability is absent.
    def test_82_reported_rain_amount_can_support_precaution_without_inventing_probability(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "condition": "Clouds", "description": "overcast clouds",
                "rainAmount": 0.9,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("0.9 mm of rain", result["reply"].lower())
        self.assertIn("umbrella", result["reply"].lower())
        self.assertNotIn("%", result["reply"])

    # 83. Current observations are used for today's outfit, while the same request uses the resolved forecast for a future day.
    def test_83_today_clothing_uses_current_observations(self):
        result = process_assistant_request({
            "prompt": "What should I wear today?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 2, "condition": "Clouds"},
            "forecast": [{
                "date": "2026-11-19", "temp": 12, "highTemp": 14, "lowTemp": 10,
                "condition": "Clouds", "description": "overcast clouds", "pop": 55,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("2°C", result["reply"])
        self.assertNotIn("14°C", result["reply"])
        self.assertNotIn("umbrella", result["reply"].lower())

    # 84. A temperature-only dated follow-up does not repeat broader clothing or rain advice.
    def test_84_temperature_follow_up_stays_focused_after_personalized_forecast(self):
        result = self.run_contextual_follow_up(
            "And the temperature?",
            [{"prompt": "What's the weather tomorrow?", "response": "A forecast and clothing suggestion were provided."}],
        )
        self.assertIn("high of 12°c", result["reply"].lower())
        self.assertNotIn("extra layer", result["reply"].lower())
        self.assertNotIn("umbrella", result["reply"].lower())

    # 85. A current clothing request uses saved sensitivity and neutral item suggestions without a repeated greeting.
    def test_85_today_clothing_suggests_items_and_supported_rain_protection(self):
        result = process_assistant_request({
            "prompt": "I'm going to university today. What should I wear?",
            "location": self.base_location,
            "weather": {
                "available": True, "temperature": 7,
                "condition": "Clouds", "description": "overcast clouds",
            },
            "forecast": [{
                "date": "2026-11-19", "temp": 7, "condition": "Rain",
                "description": "light rain", "pop": 43,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        reply = result["reply"].lower()
        self.assertEqual(result["intent"], "clothing")
        self.assertIn("7°c", reply)
        self.assertIn("sensitive to cold", reply)
        self.assertIn("warm jacket", reply)
        self.assertIn("trousers", reply)
        self.assertIn("closed shoes", reply)
        self.assertIn("umbrella", reply)
        self.assertNotIn("hello", reply)
        self.assertNotIn("have a wonderful day", reply)
        self.assertNotIn("university", reply)

    # 86. A future outfit uses the resolved date's representative temperature, not today's observation.
    def test_86_future_clothing_items_use_the_exact_forecast_record(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 25, "condition": "Clear"},
            "forecast": [
                {"date": "2026-11-20", "temp": 7, "highTemp": 10, "lowTemp": 4,
                 "condition": "Clouds", "description": "overcast clouds"},
                {"date": "2026-11-21", "temp": 24, "highTemp": 26, "lowTemp": 20,
                 "condition": "Clear", "description": "clear sky"},
            ],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "clothing")
        self.assertIn("extra warm layer", result["reply"].lower())
        self.assertIn("warm jacket", result["reply"].lower())
        self.assertNotIn("25°C", result["reply"])
        self.assertNotIn("lightweight top", result["reply"].lower())

    # 87. Invalid future temperatures do not fall back to current weather or daily extremes.
    def test_87_invalid_future_temperature_keeps_clothing_advice_unavailable(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20", "temp": float("nan"),
                "highTemp": 8, "lowTemp": 2, "condition": "Clouds",
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertIn("reliable forecast temperature", result["reply"].lower())
        self.assertNotIn("warm jacket", result["reply"].lower())
        self.assertNotIn("8°C", result["reply"])
        self.assertNotIn("5°C", result["reply"])

    # 88. Forecast wording remains probabilistic and does not repeat the same chance.
    def test_88_natural_forecast_mentions_probability_once_without_extra_rule_language(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20", "temp": 7, "highTemp": 8, "lowTemp": 6,
                "condition": "Rain", "description": "light rain", "pop": 75,
                "rainAmount": 0.9,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        reply = result["reply"].lower()
        self.assertIn("highest reported chance of rain across the available three-hour forecast intervals is 75%", reply.lower())
        self.assertEqual(reply.count("75%"), 1)
        self.assertIn("reported rainfall total across the three-hour forecast intervals is 0.9 mm", reply)
        self.assertNotIn("the forecast also gives", reply)
        self.assertNotIn("precipitation is possible in the forecast", reply)
        self.assertNotIn("guaranteed", reply)

    # 89. Short Answers still include clothing advice, while formal wording stays distinct and concise.
    def test_89_short_clothing_answer_keeps_action_and_formal_reply_has_no_salutation(self):
        short = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": {"preferences": {"assistantTone": ["Short Answers"]}},
        })
        formal = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": {"preferences": {"assistantTone": ["Formal Tone"]}},
        })

        self.assertIn("warm jacket", short["reply"].lower())
        self.assertIn("suitable options include", formal["reply"].lower())
        self.assertNotIn("good day", formal["reply"].lower())

    # 90. A clear city mismatch is disclosed before selected-city weather is used.
    def test_90_explicit_other_city_does_not_use_selected_city_weather(self):
        self.assertEqual(
            extract_explicit_weather_location("Will it be cold in Nantes?"),
            "Nantes",
        )
        result = process_assistant_request({
            "prompt": "What is the weather in Nantes today?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "locationLocalDate": "2026-11-05",
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "forecast")
        self.assertIn("Nantes", result["reply"])
        self.assertIn("Klaipėda, Lithuania", result["reply"])
        self.assertIn("select Nantes", result["reply"])
        self.assertNotIn("5°C", result["reply"])
        self.assertNotIn("cloud", result["reply"].lower())
        self.assertNotIn("85%", result["reply"])

    # 91. An exact selected-city request continues through the normal weather handler.
    def test_91_explicit_selected_city_keeps_existing_weather_behavior(self):
        result = process_assistant_request({
            "prompt": "What's the weather in Klaipėda right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "current_weather")
        self.assertIn("5°C", result["reply"])
        self.assertNotIn("select Klaipėda", result["reply"])

    # 92. Ordinary city-free weather questions still use the current selection.
    def test_92_weather_question_without_location_keeps_existing_behavior(self):
        result = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "current_weather")
        self.assertIn("5°C", result["reply"])
        self.assertNotIn("select", result["reply"].lower())

    # 93. A date-only follow-up is not interpreted as a place name.
    def test_93_date_follow_up_does_not_trigger_location_safeguard(self):
        result = self.run_contextual_follow_up(
            "And tomorrow?",
            [{"prompt": "What is the weather tomorrow?", "response": "Tomorrow's forecast."}],
            local_date="2026-11-19",
        )

        self.assertEqual(result["intent"], "forecast")
        self.assertNotIn("select", result["reply"].lower())

    # 94. Generic time, activity, and conversational phrases are not city candidates.
    def test_94_ambiguous_location_phrases_are_not_guessed(self):
        for prompt in (
            "Will it rain in the morning?",
            "What is the weather in my area today?",
            "What about the rain?",
            "Is it a good day for walking today?",
        ):
            with self.subTest(prompt=prompt):
                self.assertIsNone(extract_explicit_weather_location(prompt))

        result = process_assistant_request({
            "prompt": "Will it rain in the morning?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.base_forecast,
            "user": self.base_user,
        })
        self.assertEqual(result["intent"], "rain")
        self.assertNotIn("select", result["reply"].lower())

    # 95. Unicode names and optional country labels remain intact for comparison.
    def test_95_unicode_selected_city_and_country_are_compared_conservatively(self):
        self.assertEqual(
            extract_explicit_weather_location("Weather in Nantes, France tomorrow?"),
            "Nantes, France",
        )
        same_location = process_assistant_request({
            "prompt": "What's the weather in Klaipėda, Lithuania right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        self.assertIn("5°C", same_location["reply"])

    # 96. Without a comparable selected city label, explicit requests still avoid using GPS weather.
    def test_96_explicit_city_with_unlabelled_active_location_does_not_use_its_weather(self):
        result = process_assistant_request({
            "prompt": "What's the weather in Nantes today?",
            "location": {"available": True, "city": "Current location", "display": "Current location"},
            "weather": self.base_weather,
            "user": self.base_user,
        })

        self.assertIn("Nantes", result["reply"])
        self.assertNotIn("5°C", result["reply"])
        self.assertIn("select Nantes", result["reply"])

    # 97. Current clothing cards reuse the exact structured result behind the reply.
    def test_97_current_clothing_response_includes_shared_structured_card(self):
        result = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": self.base_weather,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertIn("warm jacket", result["reply"].lower())
        card = result["recommendation_cards"][0]
        self.assertEqual(card["category"], "clothing")
        self.assertEqual(card["title"], "Extra warmth recommended")
        self.assertEqual(card["icon"], "shirt")
        self.assertEqual(card["date_context"], {
            "type": "current_observation", "date": "2026-11-19", "label": "today"
        })
        self.assertEqual(card["location"]["city"], "Klaipėda")
        self.assertEqual(card["items"][0], {
            "category": "outerwear", "label": "a warm jacket", "visual_id": "warm_jacket"
        })
        self.assertIn("cold sensitivity", card["reason"].lower())

    # 98. Future clothing cards retain the resolver's exact forecast date and row.
    def test_98_future_clothing_card_uses_exact_resolved_forecast_record(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        clothing = next(card for card in result["recommendation_cards"] if card["category"] == "clothing")
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertEqual(clothing["date_context"]["type"], "forecast")
        self.assertEqual(clothing["date_context"]["date"], "2026-11-20")
        self.assertEqual(clothing["date_context"]["label"], "tomorrow")
        self.assertTrue(any("warm jacket" in item["label"] for item in clothing["items"]))
        self.assertEqual(clothing["reason"], "The temperature is 9°C and your profile notes cold sensitivity.")

    # 99. Current rain cards use the same rain-rule output as the conversational answer.
    def test_99_current_rain_question_includes_rain_preparation_card(self):
        weather = dict(self.base_weather, condition="Rain", description="light rain")
        result = process_assistant_request({
            "prompt": "Should I bring an umbrella now?",
            "location": self.base_location,
            "weather": weather,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertIn("umbrella", result["reply"].lower())
        card = result["recommendation_cards"][0]
        self.assertEqual(card["category"], "rain")
        self.assertEqual(card["icon"], "umbrella")
        self.assertEqual(card["date_context"]["type"], "current_observation")
        self.assertEqual(card["title"], "Umbrella recommended")
        self.assertIn("saved weather focus", card["reason"].lower())
        self.assertEqual(card["items"], [
            {"category": "accessory", "label": "an umbrella", "visual_id": "umbrella"}
        ])

    # 100. Future rain cards use forecast data and preserve the local resolved date.
    def test_100_future_rain_card_uses_exact_forecast_date(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        card = result["recommendation_cards"][0]
        self.assertEqual(card["category"], "rain")
        self.assertEqual(card["date_context"]["type"], "forecast")
        self.assertEqual(card["date_context"]["date"], "2026-11-20")
        self.assertIn("forecast", result["reply"].lower())
        self.assertIn("highest reported chance of rain across the available three-hour forecast intervals is 75%", result["reply"].lower())
        self.assertIn(card["description"], result["reply"])
        self.assertEqual(card["title"], "Rain focus active")
        self.assertEqual(card["items"][0]["visual_id"], "umbrella")

    # 101. Outdoor cards are returned only after the existing required-measurement checks pass.
    def test_101_supported_outdoor_question_includes_one_outdoor_card(self):
        result = process_assistant_request({
            "prompt": "Is it good for a walk?",
            "location": self.base_location,
            "weather": self.base_weather,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "outdoor")
        self.assertEqual(len(result["recommendation_cards"]), 1)
        card = result["recommendation_cards"][0]
        self.assertEqual(card["category"], "outdoor")
        self.assertEqual(card["icon"], "trees")
        self.assertIn(card["title"], result["reply"])
        self.assertEqual(card["date_context"]["type"], "current_observation")

    # 102. General weather cards are limited to results whose existing reason cites profile data.
    def test_102_general_weather_only_includes_recommendation_that_used_saved_preference(self):
        personalized = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        general_user = {"preferences": {"assistantTone": ["Friendly Tone"]}}
        general = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": general_user,
        })

        self.assertEqual([card["category"] for card in personalized["recommendation_cards"]], ["clothing"])
        self.assertIn("sensitive to cold", personalized["reply"].lower())
        self.assertNotIn("recommendation_cards", general)

    # 103. Follow-up cards resolve the inherited date against the current request location.
    def test_103_follow_up_card_uses_current_location_and_exact_inherited_date(self):
        history = [{
            "prompt": "Will it rain tomorrow in Berlin?",
            "response": "Tomorrow's rain forecast shows a chance of rain.",
        }]
        vilnius = {"available": True, "city": "Vilnius", "country": "Lithuania", "display": "Vilnius, Lithuania"}
        result = process_assistant_request({
            "prompt": "And the rain?",
            "location": vilnius,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
            "history": history,
        })

        card = result["recommendation_cards"][0]
        self.assertEqual(card["date_context"]["date"], "2026-11-20")
        self.assertEqual(card["location"]["city"], "Vilnius")
        self.assertEqual(card["location"]["country"], "Lithuania")
        self.assertNotIn("Berlin", str(card))

    # 104. Missing measurements and unavailable dates do not produce recommendation cards.
    def test_104_missing_measurements_and_unavailable_dates_have_no_cards(self):
        missing_clothing = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": None},
            "user": self.base_user,
        })
        missing_outdoor = process_assistant_request({
            "prompt": "Is it good for a walk?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": 10, "condition": "Clouds"},
            "user": self.base_user,
        })
        unavailable_date = process_assistant_request({
            "prompt": "What should I wear Sunday?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        unsupported_future_outdoor = process_assistant_request({
            "prompt": "Is it good for a walk tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        missing_rain_evidence = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{"date": "2026-11-20", "condition": "Clouds"}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        for result in (
            missing_clothing,
            missing_outdoor,
            unavailable_date,
            unsupported_future_outdoor,
            missing_rain_evidence,
        ):
            self.assertNotIn("recommendation_cards", result)

    # 105. Valid zero temperatures remain measurements in clothing-card reasons.
    def test_105_zero_temperature_is_preserved_in_current_clothing_card(self):
        result = process_assistant_request({
            "prompt": "What should I wear today?",
            "location": self.base_location,
            "weather": dict(self.base_weather, temperature=0),
            "forecast": [{"date": "2026-11-19", "temp": 0, "condition": "Clouds"}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        card = next(card for card in result["recommendation_cards"] if card["category"] == "clothing")
        self.assertIn("0°C", card["reason"])
        self.assertTrue(any("warm jacket" in item["label"] for item in card["items"]))

    # 106. A valid zero forecast probability remains available and supports a rain card.
    def test_106_zero_forecast_probability_is_not_confused_with_missing_data(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{"date": "2026-11-20", "condition": "Clouds", "pop": 0}],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        card = result["recommendation_cards"][0]
        self.assertEqual(card["category"], "rain")
        self.assertEqual(card["title"], "No rain indicated")
        self.assertIn("0%", card["description"])
        self.assertEqual(card["date_context"]["date"], "2026-11-20")

    # 107. Safety, unsupported, acknowledgment, and clarification replies never contain cards.
    def test_107_non_recommendation_responses_exclude_cards(self):
        prompts = (
            "I have asthma, should I go outside?",
            "Should I evacuate because of the storm?",
            "Thanks!",
            "Hello!",
            "Tell me a joke.",
            "What is the weather in Nantes today?",
        )
        for prompt in prompts:
            with self.subTest(prompt=prompt):
                result = process_assistant_request({
                    "prompt": prompt,
                    "location": self.base_location,
                    "weather": self.base_weather,
                    "forecast": self.base_forecast,
                    "locationLocalDate": "2026-11-05",
                    "user": self.base_user,
                })
                self.assertNotIn("recommendation_cards", result)

    # 108. Legacy reply fields remain unchanged and focused facts do not receive unrelated cards.
    def test_108_additive_cards_preserve_legacy_fields_and_focused_measurements(self):
        result = process_assistant_request({
            "prompt": "What is the temperature right now?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "current_weather")
        self.assertEqual(result["location"], "Klaipėda, Lithuania")
        self.assertEqual(set(result).intersection({"success", "intent", "reply", "location"}), {
            "success", "intent", "reply", "location"
        })
        self.assertNotIn("recommendation_cards", result)

    # 109. A date-only follow-up keeps a clothing topic and selects the exact future row.
    def test_109_clothing_topic_is_preserved_by_date_only_follow_up(self):
        history = [{
            "prompt": "What should I wear today?",
            "response": "Today in Klaipėda, wear a warm jacket because you are sensitive to cold.",
        }]
        result = self.run_contextual_follow_up("What about tomorrow?", history)

        self.assertEqual(result["intent"], "clothing")
        card = next(card for card in result["recommendation_cards"] if card["category"] == "clothing")
        self.assertEqual(card["date_context"]["date"], "2026-11-20")
        self.assertIn("tomorrow", result["reply"].lower())
        self.assertTrue(any("warm jacket" in item["label"] for item in card["items"]))
        self.assertNotIn("5°C", result["reply"])

    # 110. Rain remains the topic when only the requested date changes.
    def test_110_rain_topic_is_preserved_by_date_only_follow_up(self):
        result = self.run_contextual_follow_up(
            "And tomorrow?",
            [{"prompt": "Will it rain today?", "response": "Today's rain outlook is available."}],
        )

        self.assertEqual(result["intent"], "rain")
        self.assertEqual(result["recommendation_cards"][0]["category"], "rain")
        self.assertEqual(result["recommendation_cards"][0]["date_context"]["date"], "2026-11-20")
        self.assertIn("highest reported chance of rain across the available three-hour forecast intervals is 75%", result["reply"].lower())

    # 111. General dated weather questions continue as forecasts rather than recommendation topics.
    def test_111_general_weather_date_follow_up_remains_a_forecast(self):
        result = self.run_contextual_follow_up(
            "What about tomorrow?",
            [{"prompt": "What's the weather today?", "response": "Today's weather summary."}],
        )

        self.assertEqual(result["intent"], "forecast")
        self.assertIn("high of 12°C", result["reply"])
        self.assertNotIn("5°C", result["reply"])

    # 112. Inheriting outdoor intent does not add unsupported future outdoor advice.
    def test_112_outdoor_date_follow_up_remains_unavailable_for_future(self):
        result = self.run_contextual_follow_up(
            "What about tomorrow?",
            [{"prompt": "Is it suitable for outdoor activities today?", "response": "Outdoor plans look suitable."}],
        )

        self.assertEqual(result["intent"], "outdoor")
        self.assertIn("current weather observations", result["reply"].lower())
        self.assertNotIn("recommendation_cards", result)
        self.assertNotIn("5°C", result["reply"])

    # 113. Contextual explanations cite the original reply and never substitute new live weather.
    def test_113_clothing_why_uses_original_reply_after_location_change(self):
        original = process_assistant_request({
            "prompt": "What should I wear?",
            "location": self.base_location,
            "weather": self.base_weather,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        berlin = {"available": True, "city": "Berlin", "display": "Berlin, Germany"}
        explanation = process_assistant_request({
            "prompt": "Why?",
            "location": berlin,
            "weather": {"available": True, "temperature": 27, "feelsLike": 29},
            "user": self.base_user,
            "history": [{"prompt": "What should I wear?", "response": original["reply"]}],
        })

        self.assertEqual(explanation["intent"], "explanation")
        self.assertIn("don't have enough of the original weather details", explanation["reply"].lower())
        self.assertNotIn("27°C", explanation["reply"])
        self.assertNotIn("29°C", explanation["reply"])

    # 114. Rain explanations after an acknowledgment retain the relevant earlier answer.
    def test_114_rain_why_skips_acknowledgment_and_uses_prior_rain_context(self):
        rain_reply = "Tomorrow in Klaipėda, the forecast shows a 75% chance of rain."
        result = self.run_contextual_follow_up(
            "Why is that?",
            [
                {"prompt": "Will it rain tomorrow?", "response": rain_reply},
                {"prompt": "Thanks!", "response": "You're welcome."},
            ],
        )

        self.assertEqual(result["intent"], "explanation")
        self.assertIn("don't have enough of the original weather details", result["reply"].lower())
        self.assertNotIn(rain_reply, result["reply"])

    # 115. Outdoor explanations use the original rule assessment where it is present.
    def test_115_outdoor_why_uses_prior_activity_assessment(self):
        original = process_assistant_request({
            "prompt": "Is it suitable for outdoor activities today?",
            "location": self.base_location,
            "weather": self.base_weather,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        result = self.run_contextual_follow_up(
            "Why did you recommend that?",
            [{"prompt": "Is it suitable for outdoor activities today?", "response": original["reply"]}],
        )

        self.assertEqual(result["intent"], "explanation")
        self.assertIn("outdoor rule used this assessment", result["reply"].lower())
        self.assertIn("student lifestyle", result["reply"].lower())
        self.assertNotIn("walking as your main daily activity", result["reply"].lower())
        self.assertIn("wind", result["reply"].lower())

    # 116. Legacy forecast prose cannot provide the absolute date or original measurements.
    def test_116_legacy_forecast_explanation_does_not_infer_date_from_prose(self):
        original = self.run_contextual_follow_up(
            "What should I wear tomorrow?", [],
        )
        changed_location = {"available": True, "city": "Berlin", "display": "Berlin, Germany"}
        result = process_assistant_request({
            "prompt": "Why is that recommendation suitable?",
            "location": changed_location,
            "weather": {"available": True, "temperature": 24},
            "user": self.base_user,
            "history": [{"prompt": "What should I wear tomorrow?", "response": original["reply"]}],
        })

        self.assertEqual(result["intent"], "explanation")
        self.assertIn("don't have enough of the original weather details", result["reply"].lower())
        self.assertNotIn("tomorrow", result["reply"].lower())
        self.assertNotIn("24°C", result["reply"])

    # 117. Explicit topic switches take precedence over a previously inherited topic.
    def test_117_explicit_rain_topic_overrides_prior_clothing_topic(self):
        result = self.run_contextual_follow_up(
            "Will it rain tomorrow?",
            [{"prompt": "What should I wear today?", "response": "A warm jacket may help."}],
        )

        self.assertEqual(result["intent"], "rain")
        self.assertEqual(result["recommendation_cards"][0]["category"], "rain")

    # 118. An unrelated turn prevents a date-only follow-up from inheriting older clothing context.
    def test_118_unrelated_turn_stops_date_only_context_inheritance(self):
        history = [
            {"prompt": "What should I wear today?", "response": "Wear a warm jacket."},
            {"prompt": "Tell me a joke.", "response": "I can help with weather questions."},
        ]
        self.assertEqual(classify_intent("What about tomorrow?", history), "forecast")

    # 119. A changed active location supplies the new exact forecast record and card identity.
    def test_119_date_only_follow_up_uses_current_location_and_current_forecast(self):
        berlin = {"available": True, "city": "Berlin", "display": "Berlin, Germany"}
        berlin_forecast = [{
            "date": "2026-11-21", "highTemp": 8, "lowTemp": 1,
            "condition": "Rain", "description": "light rain", "pop": 75,
        }]
        result = process_assistant_request({
            "prompt": "And tomorrow?",
            "location": berlin,
            "weather": self.base_weather,
            "forecast": berlin_forecast,
            "locationLocalDate": "2026-11-20",
            "user": self.base_user,
            "history": [{
                "prompt": "Will it rain tomorrow in Klaipėda?",
                "response": "Tomorrow in Klaipėda, rain is possible.",
            }],
        })

        self.assertEqual(result["intent"], "rain")
        self.assertEqual(result["location"], "Berlin, Germany")
        self.assertEqual(result["recommendation_cards"][0]["location"]["city"], "Berlin")
        self.assertEqual(result["recommendation_cards"][0]["date_context"]["date"], "2026-11-21")
        self.assertNotIn("Klaipėda", result["reply"])

    # 124. An acknowledgment between clothing and a date-only follow-up keeps the clothing topic.
    def test_124_acknowledgment_does_not_break_date_only_clothing_context(self):
        result = self.run_contextual_follow_up(
            "What about tomorrow?",
            [
                {"prompt": "What should I wear today?", "response": "Today, a warm jacket may help."},
                {"prompt": "Thanks!", "response": "You're welcome."},
            ],
        )

        self.assertEqual(result["intent"], "clothing")
        self.assertTrue(any(card["category"] == "clothing" for card in result["recommendation_cards"]))
        self.assertEqual(
            next(card for card in result["recommendation_cards"] if card["category"] == "clothing")["date_context"]["date"],
            "2026-11-20",
        )

    # 125. An advisory explanation refers to the previous Clima check, not newly loaded readings.
    def test_125_alert_explanation_uses_prior_local_check(self):
        original = process_assistant_request({
            "prompt": "Are there any weather alerts?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        result = process_assistant_request({
            "prompt": "Why is that warning shown?",
            "location": self.base_location,
            "weather": dict(self.base_weather, temperature=40),
            "user": self.base_user,
            "history": [{"prompt": "Are there any weather alerts?", "response": original["reply"]}],
        })

        self.assertEqual(result["intent"], "explanation")
        self.assertIn("not an official warning", result["reply"].lower())
        self.assertNotIn("40°C", result["reply"])

    # 126. A follow-up after an unresolved explicit-city request cannot fall back to another active city.
    def test_126_unresolved_city_clarification_blocks_active_location_substitution(self):
        history = [{
            "prompt": "What is the weather in Nantes today?",
            "response": (
                "I currently have weather information for Klaipėda, Lithuania. "
                "To check Nantes, please select Nantes as your active location first."
            ),
        }]
        klaipeda_follow_up = process_assistant_request({
            "prompt": "And tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
            "history": history,
        })
        nantes = {"available": True, "city": "Nantes", "country": "France", "display": "Nantes, France"}
        nantes_follow_up = process_assistant_request({
            "prompt": "And tomorrow?",
            "location": nantes,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-21", "temp": 8, "highTemp": 11, "lowTemp": 6,
                "condition": "Clouds", "description": "broken clouds", "pop": 0,
            }],
            "locationLocalDate": "2026-11-20",
            "user": self.base_user,
            "history": history,
        })

        self.assertIn("select Nantes", klaipeda_follow_up["reply"])
        self.assertNotIn("5°C", klaipeda_follow_up["reply"])
        self.assertEqual(nantes_follow_up["location"], "Nantes, France")
        self.assertIn("high of 11°C", nantes_follow_up["reply"])
        self.assertEqual(nantes_follow_up["recommendation_cards"][0]["location"]["city"], "Nantes")

    # 127. Topic and exact forecast date survive the acknowledgement and explanation bridge turns.
    def test_127_weather_topic_survives_acknowledgment_and_why_before_tomorrow(self):
        cases = (
            ("Is it suitable for outdoor activities today?", "outdoor"),
            ("What should I wear today?", "clothing"),
            ("Will it rain today?", "rain"),
            ("What's the weather like today?", "forecast"),
        )
        forecast = self.contextual_forecast()

        for opening_prompt, expected_intent in cases:
            with self.subTest(opening_prompt=opening_prompt):
                original = process_assistant_request({
                    "prompt": opening_prompt,
                    "location": self.base_location,
                    "weather": self.base_weather,
                    "forecast": forecast,
                    "locationLocalDate": "2026-11-19",
                    "user": self.base_user,
                })
                history = [self.history_record(opening_prompt, original)]
                acknowledgment = process_assistant_request({
                    "prompt": "Thanks!",
                    "location": self.base_location,
                    "user": self.base_user,
                    "history": history,
                })
                history.append(self.history_record("Thanks!", acknowledgment))
                explanation = process_assistant_request({
                    "prompt": "Why?",
                    "location": self.base_location,
                    "user": self.base_user,
                    "history": history,
                })
                history.append(self.history_record("Why?", explanation))
                follow_up = process_assistant_request({
                    "prompt": "What about tomorrow?",
                    "location": self.base_location,
                    "weather": self.base_weather,
                    "forecast": forecast,
                    "locationLocalDate": "2026-11-19",
                    "user": self.base_user,
                    "history": history,
                })

                self.assertEqual(follow_up["intent"], expected_intent)
                self.assertEqual(
                    follow_up.get("assistant_context", {}).get("date_context", {}).get("date"),
                    "2026-11-20",
                )
                if expected_intent == "outdoor":
                    self.assertIn("current weather observations", follow_up["reply"].lower())
                    self.assertNotIn("recommendation_cards", follow_up)
                elif expected_intent == "clothing":
                    self.assertIn("tomorrow", follow_up["reply"].lower())
                    self.assertIn("6°C", follow_up["reply"])
                    self.assertIn("12°C", follow_up["reply"])
                elif expected_intent == "rain":
                    self.assertIn("highest reported chance of rain across the available three-hour forecast intervals is 75%", follow_up["reply"].lower())
                else:
                    self.assertIn("high of 12°C", follow_up["reply"])
                    self.assertNotIn("5°C", follow_up["reply"])

    # 128. Structured historical explanations use the original date and values after location/weather changes.
    def test_128_historical_explanation_uses_saved_forecast_snapshot(self):
        original = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": self.contextual_forecast(),
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        self.assertIn("weather_summary", original)
        self.assertEqual(original["weather_summary"]["records"][0]["date"], "2026-11-20")
        berlin = {"available": True, "city": "Berlin", "display": "Berlin, Germany"}
        explanation = process_assistant_request({
            "prompt": "Why?",
            "location": berlin,
            "weather": {"available": True, "temperature": 27, "feelsLike": 29},
            "forecast": [{"date": "2026-11-20", "highTemp": 30, "lowTemp": 24, "condition": "Clear"}],
            "locationLocalDate": "2026-11-20",
            "user": self.base_user,
            "history": [self.history_record("What should I wear tomorrow?", original)],
        })

        self.assertIn("saved forecast for 20 nov 2026", explanation["reply"].lower())
        self.assertIn("temperature is 9°C", explanation["reply"])
        self.assertIn("cold sensitivity", explanation["reply"].lower())
        self.assertNotIn("27°C", explanation["reply"])
        self.assertNotIn("30°C", explanation["reply"])
        self.assertEqual(
            explanation["assistant_context"]["weather_summary"]["records"][0]["date"],
            "2026-11-20",
        )

        history_record = self.history_record("What should I wear tomorrow?", original)
        history_record["weather_context"]["assistant_context"]["date_context"].pop("label", None)
        restored_explanation = process_assistant_request({
            "prompt": "Why?",
            "location": berlin,
            "weather": {"available": True, "temperature": 27},
            "locationLocalDate": "2026-11-20",
            "user": self.base_user,
            "history": [history_record],
        })
        self.assertIn("saved forecast for 20 nov 2026", restored_explanation["reply"].lower())
        self.assertNotIn("tomorrow", restored_explanation["reply"].lower())

    # 129. Current summary metadata preserves zero and negative measurements without filling omissions.
    def test_129_current_weather_summary_preserves_valid_zero_and_negative_values(self):
        result = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": {
                "available": True,
                "temperature": 0,
                "feelsLike": -2,
                "condition": "Clouds",
                "windSpeed": 0,
                "humidity": None,
            },
            "user": self.base_user,
        })

        self.assertEqual(result["success"], True)
        self.assertEqual(result["intent"], "current_weather")
        self.assertIsInstance(result["reply"], str)
        values = {item["type"]: item["value"] for item in result["weather_summary"]["measurements"]}
        self.assertEqual(values["temperature"], 0)
        self.assertEqual(values["feels_like"], -2)
        self.assertEqual(values["wind_speed"], 0)
        self.assertNotIn("humidity", values)

    # 130. Rain summaries retain generic probability as precipitation, never relabel it as rain.
    def test_130_rain_summary_keeps_generic_probability_type(self):
        result = process_assistant_request({
            "prompt": "Will it rain tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "condition": "light snow", "pop": 35,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertNotIn("umbrella", result["reply"].lower())
        measurements = result["weather_summary"]["records"][0]["measurements"]
        self.assertIn({"type": "precipitation_probability", "value": 35}, measurements)
        self.assertNotIn({"type": "rain_probability", "value": 35}, measurements)

    # 131. Missing measurements and non-weather turns do not produce a misleading structured summary.
    def test_131_missing_weather_and_conversational_turns_have_no_weather_summary(self):
        missing_weather = process_assistant_request({
            "prompt": "What's the weather like right now?",
            "location": self.base_location,
            "weather": {"available": True, "temperature": None},
            "user": self.base_user,
        })
        acknowledgment = process_assistant_request({
            "prompt": "Okay!",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })
        unsupported = process_assistant_request({
            "prompt": "Tell me a joke.",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
        })

        self.assertNotIn("weather_summary", missing_weather)
        self.assertNotIn("weather_summary", acknowledgment)
        self.assertNotIn("weather_summary", unsupported)

    # 120. An unavailable exact forecast date is not replaced with the current observation.
    def test_120_missing_inherited_clothing_date_does_not_use_current_weather(self):
        result = self.run_contextual_follow_up(
            "What about tomorrow?",
            [{"prompt": "What should I wear today?", "response": "Today, a warm jacket is useful."}],
            forecast=[{"date": "2026-11-21", "highTemp": 14, "lowTemp": 8, "condition": "Clouds"}],
        )

        self.assertEqual(result["intent"], "clothing")
        self.assertIn("matching forecast", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])
        self.assertNotIn("recommendation_cards", result)

    # 121. Contextual explanation reports missing original text instead of using current weather.
    def test_121_missing_original_context_produces_honest_explanation_limit(self):
        result = process_assistant_request({
            "prompt": "Why?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
            "history": [{"prompt": "What should I wear?", "response": ""}],
        })

        self.assertEqual(result["intent"], "explanation")
        self.assertIn("original weather details", result["reply"].lower())
        self.assertNotIn("5°C", result["reply"])

    # 122. Atmospheric explanations and both safety priorities keep their existing routes.
    def test_122_physical_explanations_and_safety_disclaimers_keep_priority(self):
        physical = process_assistant_request({
            "prompt": "Why does it feel colder?",
            "location": self.base_location,
            "weather": self.base_weather,
            "user": self.base_user,
            "history": [{"prompt": "What should I wear?", "response": "Wear a jacket."}],
        })
        medical = self.run_contextual_follow_up(
            "Why should I take my medication?",
            [{"prompt": "What should I wear today?", "response": "Wear a jacket."}],
        )
        emergency = self.run_contextual_follow_up(
            "Why should I evacuate?",
            [{"prompt": "Will it rain today?", "response": "Rain is possible."}],
        )

        self.assertIn("feels like 4°C", physical["reply"])
        self.assertEqual(medical["intent"], "medical_disclaimer")
        self.assertEqual(emergency["intent"], "emergency_disclaimer")

    # 123. General weather cards use the structured profile signal, not wording in a reason.
    def test_123_general_weather_card_requires_explicit_profile_signal(self):
        fabricated_keyword_reason = {
            "title": "Warm jacket",
            "detail": "A warm jacket may help.",
            "reason": "A profile preference is mentioned in this ordinary reason.",
            "items": [],
        }
        with patch.object(
            assistant_engine_module,
            "get_clothing_advice",
            return_value=fabricated_keyword_reason,
        ):
            result = process_assistant_request({
                "prompt": "What's the weather right now?",
                "location": self.base_location,
                "weather": self.base_weather,
                "user": {"preferences": {"assistantTone": []}},
            })

        self.assertNotIn("recommendation_cards", result)

    # 124. Today's clothing uses current readings while its optional rain card labels forecast evidence separately.
    def test_124_current_clothing_and_same_day_rain_keep_distinct_evidence_sources(self):
        current_weather = {
            "available": True,
            "temperature": 0,
            "feelsLike": -5,
            "condition": "Clouds",
            "description": "light snow",
            "humidity": 80,
            "windSpeed": 2,
        }
        today_forecast = [{
            "date": "2026-11-19", "temp": 1, "highTemp": 2, "lowTemp": 0,
            "condition": "Rain", "description": "light rain", "pop": 50,
        }]
        result = process_assistant_request({
            "prompt": "What should I wear today?",
            "location": self.base_location,
            "weather": current_weather,
            "forecast": today_forecast,
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        values = {item["type"]: item["value"] for item in result["weather_summary"]["measurements"]}
        self.assertEqual(values["temperature"], 0)
        self.assertEqual(values["condition"], "Clouds")
        self.assertNotIn("feels_like", values)
        self.assertNotIn("light snow", [item["value"] for item in result["weather_summary"]["measurements"]])
        card_contexts = {card["category"]: card["date_context"]["type"] for card in result["recommendation_cards"]}
        self.assertEqual(card_contexts["clothing"], "current_observation")
        self.assertEqual(card_contexts["rain"], "forecast")

        historical = self.history_record("What should I wear today?", result)
        explanation = process_assistant_request({
            "prompt": "Why?",
            "location": {"available": True, "city": "Berlin", "display": "Berlin, Germany"},
            "weather": {"available": True, "temperature": 27, "condition": "Clear"},
            "user": self.base_user,
            "history": [historical],
        })
        self.assertIn("current observation from 19 nov 2026", explanation["reply"].lower())
        self.assertIn("temperature is 0°C", explanation["reply"])
        self.assertIn("cold sensitivity", explanation["reply"].lower())
        self.assertNotIn("-5°C", explanation["reply"])
        self.assertNotIn("light snow", explanation["reply"].lower())
        self.assertNotIn("27°C", explanation["reply"])

    # 125. Outdoor summaries use the measurements checked by the activity rule and add existing cold clothing guidance.
    def test_125_cold_outdoor_assessment_keeps_positive_rule_and_adds_clothing_precaution(self):
        result = process_assistant_request({
            "prompt": "Is it good for a walk today?",
            "location": self.base_location,
            "weather": {
                "available": True, "temperature": 0, "feelsLike": -5,
                "condition": "Clouds", "description": "light snow",
                "humidity": 80, "windSpeed": 2,
            },
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertEqual(result["intent"], "outdoor")
        self.assertIn("good for outdoor plans", result["reply"].lower())
        self.assertIn("cold-weather clothing guidance", result["reply"].lower())
        self.assertIn("sensitive to cold", result["reply"].lower())
        values = {item["type"]: item["value"] for item in result["weather_summary"]["measurements"]}
        self.assertEqual(values["temperature"], 0)
        self.assertEqual(values["condition"], "Clouds")
        self.assertEqual(values["wind_speed"], 2)
        self.assertEqual(values["humidity"], 80)
        self.assertNotIn("feels_like", values)
        self.assertNotIn("light snow", result["reply"].lower())

    # 126. Forecast clothing evidence preserves the representative value and available daily range.
    def test_126_future_clothing_summary_labels_representative_and_range_values(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "weather": self.base_weather,
            "forecast": [{
                "date": "2026-11-20", "temp": 0, "highTemp": 4, "lowTemp": -3,
                "coverage": "partial",
                "condition": "Clouds", "description": "overcast clouds", "pop": 0,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        record = result["weather_summary"]["records"][0]
        values = {item["type"]: item["value"] for item in record["measurements"]}
        self.assertEqual(record["date"], "2026-11-20")
        self.assertEqual(record["coverage"], "partial")
        self.assertEqual(values["temperature"], 0)
        self.assertEqual(values["temperature_high"], 4)
        self.assertEqual(values["temperature_low"], -3)
        self.assertEqual(values["condition"], "overcast clouds")
        self.assertIn("representative forecast interval", result["reply"].lower())
        self.assertIn("temperatures ranging from", result["reply"].lower())
        self.assertNotIn("full local day", result["reply"].lower())

    # 127. Resolved display names are used in conversation without changing city identity.
    def test_127_reply_uses_resolved_location_display_name(self):
        result = process_assistant_request({
            "prompt": "What's the weather right now?",
            "location": {"available": True, "city": "paris", "display": "Paris, France"},
            "weather": self.base_weather,
            "user": self.base_user,
        })

        self.assertIn("Paris, France", result["reply"])
        self.assertNotIn("in paris.", result["reply"].lower())

    # 129. Absolute weather dates have a readable display format while invalid dates are rejected.
    def test_129_absolute_weather_dates_have_a_readable_display_format(self):
        self.assertEqual(
            assistant_engine_module.format_readable_weather_date("2026-11-16"),
            "16 Nov 2026",
        )
        self.assertIsNone(assistant_engine_module.format_readable_weather_date("2026-02-31"))

    # 132. A colder daily interval adds advice from the same existing clothing thresholds.
    def test_132_forecast_clothing_adds_supported_outerwear_for_colder_intervals(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "temp": 12, "highTemp": 13, "lowTemp": 4,
                "coverage": "complete", "condition": "Clouds", "description": "overcast clouds",
            }],
            "locationLocalDate": "2026-11-19",
            "user": {"preferences": {}},
        })

        self.assertIn("representative forecast interval near 12°c", result["reply"].lower())
        self.assertIn("for the colder forecast periods", result["reply"].lower())
        self.assertIn("warm jacket", result["reply"].lower())
        self.assertNotIn("morning", result["reply"].lower())
        clothing_card = next(card for card in result["recommendation_cards"] if card["category"] == "clothing")
        self.assertTrue(any(item["visual_id"] == "warm_jacket" for item in clothing_card["items"]))

    # 133. Partial-day clothing guidance is limited to the forecast intervals actually available.
    def test_133_partial_forecast_clothing_does_not_claim_full_day_coverage(self):
        result = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "temp": 12, "highTemp": 13, "lowTemp": 4,
                "coverage": "partial", "condition": "Clouds", "description": "overcast clouds",
            }],
            "locationLocalDate": "2026-11-19",
            "user": {"preferences": {}},
        })

        self.assertIn("temperatures ranging from", result["reply"].lower())
        self.assertIn("colder available forecast intervals", result["reply"].lower())
        self.assertIn("warm jacket", result["reply"].lower())
        self.assertNotIn("full local day", result["reply"].lower())
        self.assertEqual(result["weather_summary"]["records"][0]["coverage"], "partial")

    # 134. A daily precipitation probability is identified as the maximum among forecast intervals.
    def test_134_forecast_probability_is_scoped_to_three_hour_intervals(self):
        result = process_assistant_request({
            "prompt": "What's the forecast tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "temp": 7, "highTemp": 9, "lowTemp": 4,
                "coverage": "partial", "condition": "Clouds", "description": "scattered clouds",
                "pop": 0,
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })

        self.assertIn("highest reported three-hour probability is 0%", result["reply"].lower())
        self.assertNotIn("chance of rain", result["reply"].lower())
        self.assertIn("precipitation_probability", [item["type"] for item in result["weather_summary"]["records"][0]["measurements"]])

    # 135. Historical explanations retain the original coverage metadata instead of consulting current forecasts.
    def test_135_historical_explanation_preserves_partial_forecast_scope(self):
        original = process_assistant_request({
            "prompt": "What should I wear tomorrow?",
            "location": self.base_location,
            "forecast": [{
                "date": "2026-11-20", "temp": 9, "highTemp": 10, "lowTemp": 4,
                "coverage": "partial", "condition": "Clouds", "description": "overcast clouds",
            }],
            "locationLocalDate": "2026-11-19",
            "user": self.base_user,
        })
        current_location = {"available": True, "city": "Berlin", "display": "Berlin, Germany"}
        explanation = process_assistant_request({
            "prompt": "Why?",
            "location": current_location,
            "history": [self.history_record("What should I wear tomorrow?", original)],
            "user": self.base_user,
        })

        self.assertIn("temperatures ranging from 4°c to 10°c", explanation["reply"].lower())
        self.assertIn("covers available intervals only", explanation["reply"].lower())
        self.assertEqual(
            explanation["assistant_context"]["weather_summary"]["records"][0]["coverage"],
            "partial",
        )

    # 136. Outdoor explanations name lifestyle context without inventing a main activity.
    def test_136_traveler_lifestyle_with_empty_activity_does_not_claim_walking(self):
        result = process_assistant_request({
            "prompt": "Is the weather suitable for outdoor activities today?",
            "location": self.base_location,
            "weather": {
                "available": True,
                "temperature": 18,
                "condition": "Clouds",
                "humidity": 50,
                "windSpeed": 3,
            },
            "locationLocalDate": "2026-11-19",
            "user": {"activity": "", "preferences": {"activities": ["Traveler"]}},
        })

        self.assertEqual(result["intent"], "outdoor")
        self.assertIn("traveler lifestyle", result["reply"].lower())
        self.assertNotIn("walking as your main daily activity", result["reply"].lower())

    # 137. Missing activity and lifestyle selections are described without false personalization.
    def test_137_missing_activity_and_lifestyle_are_not_described_as_selected(self):
        result = process_assistant_request({
            "prompt": "Is it good for outdoor plans today?",
            "location": self.base_location,
            "weather": {
                "available": True,
                "temperature": 18,
                "condition": "Clouds",
                "humidity": 50,
                "windSpeed": 3,
            },
            "locationLocalDate": "2026-11-19",
            "user": {"preferences": {"activities": []}},
        })

        self.assertEqual(result["intent"], "outdoor")
        self.assertIn("no selected lifestyle category or main daily activity", result["reply"].lower())
        self.assertNotIn("walking as your main daily activity", result["reply"].lower())

    # 138. Today's rain answer separates a wet observation from a dry same-day forecast.
    def test_138_today_rain_reply_and_card_distinguish_current_rain_from_zero_forecast(self):
        result = process_assistant_request({
            "prompt": "Will it rain today?",
            "location": self.base_location,
            "weather": {
                "available": True,
                "temperature": 7,
                "condition": "Rain",
                "description": "light rain",
                "humidity": 96,
                "windSpeed": 2.1,
            },
            "forecast": [{
                "date": "2026-11-19",
                "condition": "Clouds",
                "description": "overcast clouds",
                "pop": 0,
                "rainAmount": 0,
                "coverage": "complete",
            }],
            "locationLocalDate": "2026-11-19",
            "user": {"activity": "", "preferences": {}},
        })

        self.assertEqual(result["intent"], "rain")
        self.assertIn("for today in klaipėda", result["reply"].lower())
        self.assertIn("rain is being observed now", result["reply"].lower())
        self.assertIn("0%", result["reply"])
        self.assertEqual(result["reply"].count("0%"), 1, "same-day forecast probability is stated once")
        self.assertIn(
            "Rain observed now; no rain indicated in the forecast",
            result["recommendation_cards"][0]["title"],
        )


if __name__ == "__main__":
    unittest.main()
