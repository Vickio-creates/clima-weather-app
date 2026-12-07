"""Tests for Clima's structured, deterministic weather advisory rules."""

import math
import json
import os
import subprocess
import sys
import unittest

sys.path.insert(0, os.path.abspath(os.path.join(os.path.dirname(__file__), "..")))
from backend.python.alert_rules import evaluate_weather_advisories


_DEFAULT = object()


class TestAlertRules(unittest.TestCase):
    def setUp(self):
        self.weather = {
            "temperature": 5,
            "windSpeed": 4.5,
            "condition": "Clouds",
        }
        self.notifications = {
            "types": {
                "weatherAlerts": True,
                "weatherAlertTypes": ["strong_wind", "cold_warning", "extreme_heat"],
            }
        }

    def evaluate(self, weather=_DEFAULT, notifications=_DEFAULT):
        return evaluate_weather_advisories(
            self.weather if weather is _DEFAULT else weather,
            self.notifications if notifications is _DEFAULT else notifications,
        )

    def test_wind_thresholds_preserve_existing_assistant_boundaries(self):
        cases = (
            (9.99, None),
            (10, "moderate"),
            (14.99, "moderate"),
            (15, "high"),
        )
        for wind_speed, expected_severity in cases:
            with self.subTest(wind_speed=wind_speed):
                result = self.evaluate({**self.weather, "windSpeed": wind_speed})
                wind_advisories = [item for item in result["advisories"] if item["type"] == "strong_wind"]
                if expected_severity is None:
                    self.assertEqual(wind_advisories, [])
                else:
                    self.assertEqual(wind_advisories[0]["severity"], expected_severity)
                    self.assertEqual(wind_advisories[0]["measurement"]["value"], wind_speed)

    def test_cold_and_heat_thresholds_are_inclusive_and_unchanged(self):
        cases = (
            (-9.99, "cold_warning", False),
            (-10, "cold_warning", True),
            (31.99, "extreme_heat", False),
            (32, "extreme_heat", True),
        )
        for temperature, alert_type, expected in cases:
            with self.subTest(temperature=temperature, alert_type=alert_type):
                selected = {"types": {"weatherAlerts": True, "weatherAlertTypes": [alert_type]}}
                result = self.evaluate({**self.weather, "temperature": temperature}, selected)
                found = any(item["type"] == alert_type for item in result["advisories"])
                self.assertEqual(found, expected)

    def test_zero_measurements_are_valid_and_do_not_become_missing(self):
        result = self.evaluate({"temperature": 0, "windSpeed": 0, "condition": "Clear"})

        self.assertEqual(result["evaluationStatus"], "complete")
        self.assertEqual(result["unavailableMeasurements"], [])
        self.assertEqual(result["advisories"], [])

    def test_missing_measurements_make_evaluation_incomplete(self):
        result = self.evaluate({"condition": "Clouds"})

        self.assertEqual(result["evaluationStatus"], "incomplete")
        self.assertEqual(result["unavailableMeasurements"], ["windSpeed", "temperature"])
        self.assertEqual(result["advisories"], [])

    def test_explicitly_unavailable_weather_cannot_use_supplied_measurements(self):
        result = self.evaluate({"available": False, "temperature": -20, "windSpeed": 20})

        self.assertEqual(result["evaluationStatus"], "incomplete")
        self.assertEqual(result["unavailableMeasurements"], ["windSpeed", "temperature"])
        self.assertEqual(result["advisories"], [])

    def test_invalid_measurements_are_not_treated_as_zero(self):
        invalid_values = (None, True, "15", math.nan, math.inf, -math.inf, -1)
        for value in invalid_values:
            with self.subTest(wind=value):
                result = self.evaluate({"windSpeed": value, "temperature": 0})
                self.assertEqual(result["evaluationStatus"], "incomplete")
                self.assertIn("windSpeed", result["unavailableMeasurements"])
                self.assertFalse(any(item["type"] == "strong_wind" for item in result["advisories"]))

        for value in (None, True, "-12", math.nan, math.inf, -math.inf):
            with self.subTest(temperature=value):
                result = self.evaluate({"windSpeed": 0, "temperature": value})
                self.assertEqual(result["evaluationStatus"], "incomplete")
                self.assertIn("temperature", result["unavailableMeasurements"])
                self.assertFalse(any(item["type"] == "cold_warning" for item in result["advisories"]))

    def test_only_selected_alert_types_can_generate_advisories(self):
        selected = {"types": {"weatherAlerts": True, "weatherAlertTypes": ["strong_wind"]}}
        result = self.evaluate({"temperature": -20, "windSpeed": 12}, selected)

        self.assertEqual([item["type"] for item in result["advisories"]], ["strong_wind"])

    def test_master_toggle_disables_all_advisories(self):
        preferences = {"types": {"weatherAlerts": False, "weatherAlertTypes": ["strong_wind", "cold_warning"]}}
        result = self.evaluate({"temperature": -20, "windSpeed": 20}, preferences)

        self.assertEqual(result["evaluationStatus"], "disabled")
        self.assertEqual(result["advisories"], [])

    def test_absent_or_unset_preferences_do_not_enable_alert_types(self):
        for preferences in (None, {}, {"types": {"weatherAlerts": True, "weatherAlertTypes": None}}):
            with self.subTest(preferences=preferences):
                result = self.evaluate({"temperature": -20, "windSpeed": 20}, preferences)
                self.assertEqual(result["evaluationStatus"], "incomplete")
                self.assertEqual(result["advisories"], [])
                self.assertTrue(result["unavailablePreferences"])

    def test_explicitly_empty_alert_type_list_is_disabled(self):
        preferences = {"types": {"weatherAlerts": True, "weatherAlertTypes": []}}
        result = self.evaluate({"temperature": -20, "windSpeed": 20}, preferences)

        self.assertEqual(result["evaluationStatus"], "disabled")
        self.assertEqual(result["advisories"], [])

    def test_no_applicable_advisory_is_a_complete_evaluation(self):
        result = self.evaluate({"temperature": 20, "windSpeed": 2, "condition": "Clouds"})

        self.assertEqual(result["evaluationStatus"], "complete")
        self.assertEqual(result["advisories"], [])

    def test_partial_evaluation_returns_available_advisory_and_missing_measurement(self):
        result = self.evaluate({"temperature": -12, "condition": "Snow"})

        self.assertEqual(result["evaluationStatus"], "incomplete")
        self.assertEqual(result["unavailableMeasurements"], ["windSpeed"])
        self.assertEqual([item["type"] for item in result["advisories"]], ["cold_warning"])

    def test_duplicate_selected_types_create_only_one_advisory(self):
        preferences = {"types": {"weatherAlerts": True, "weatherAlertTypes": ["strong_wind", "strong_wind"]}}
        result = self.evaluate({"temperature": 0, "windSpeed": 15}, preferences)

        self.assertEqual([item["type"] for item in result["advisories"]], ["strong_wind"])

    def test_heavy_rain_is_reported_unsupported_not_inferred_from_probability(self):
        preferences = {"types": {"weatherAlerts": True, "weatherAlertTypes": ["heavy_rain"]}}
        weather = {"temperature": 5, "windSpeed": 2, "condition": "Rain", "precipitationProbability": 100, "rainAmount": 100}
        result = self.evaluate(weather, preferences)

        self.assertEqual(result["evaluationStatus"], "incomplete")
        self.assertEqual(result["unsupportedAlertTypes"], ["heavy_rain"])
        self.assertEqual(result["advisories"], [])

    def test_thunderstorm_and_snow_are_not_mapped_to_other_alert_types(self):
        for condition, expected in (("Thunderstorm", "thunderstorm"), ("Snow", "snow"), ("Blizzard", "snow")):
            with self.subTest(condition=condition):
                result = self.evaluate({"temperature": 0, "windSpeed": 0, "condition": condition})
                self.assertEqual(result["evaluationStatus"], "incomplete")
                self.assertIn(expected, result["unsupportedConditions"])
                self.assertEqual(result["advisories"], [])

    def test_advisories_have_consistent_clima_source_and_time_fields(self):
        result = self.evaluate({"temperature": -10, "windSpeed": 15, "condition": "Clouds"})

        self.assertEqual(len(result["advisories"]), 2)
        for advisory in result["advisories"]:
            with self.subTest(alert_type=advisory["type"]):
                self.assertEqual(advisory["timeContext"], "current_observation")
                self.assertEqual(advisory["sourceClassification"], "clima_generated_advisory")
                self.assertIn("measurement", advisory)
                self.assertIn("severity", advisory)
                self.assertIn("title", advisory)
                self.assertIn("description", advisory)

    def test_json_command_line_interface_returns_structured_result(self):
        script = os.path.abspath(
            os.path.join(os.path.dirname(__file__), "..", "backend", "python", "alert_rules.py")
        )
        payload = {
            "weather": {"temperature": 5, "windSpeed": 15, "condition": "Clouds"},
            "notifications": self.notifications,
        }
        completed = subprocess.run(
            [sys.executable, "-B", script],
            input=json.dumps(payload),
            text=True,
            capture_output=True,
            check=False,
        )

        self.assertEqual(completed.returncode, 0)
        result = json.loads(completed.stdout)
        self.assertEqual(result["evaluationStatus"], "complete")
        self.assertEqual(result["advisories"][0]["type"], "strong_wind")

    def test_json_command_line_interface_rejects_malformed_input_safely(self):
        script = os.path.abspath(
            os.path.join(os.path.dirname(__file__), "..", "backend", "python", "alert_rules.py")
        )
        completed = subprocess.run(
            [sys.executable, "-B", script],
            input="{invalid",
            text=True,
            capture_output=True,
            check=False,
        )

        self.assertNotEqual(completed.returncode, 0)
        self.assertEqual(completed.stdout, "")
        self.assertEqual(completed.stderr, "")


if __name__ == "__main__":
    unittest.main()
