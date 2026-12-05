"""Prove the offline CI validator rejects invalid generated documents."""

import copy
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from openapi_spec_validator.validation.exceptions import OpenAPIValidationError
from referencing.exceptions import Unresolvable

from validate import ai_site_connector_validate


class AI_Site_Connector_OpenAPIValidationTest(unittest.TestCase):
    def setUp(self):
        self.spec = {
            "openapi": "3.0.3",
            "info": {"title": "AI Site Connector test API", "version": "1.0.0"},
            "paths": {
                "/content/{id}": {
                    "get": {
                        "parameters": [
                            {
                                "name": "id",
                                "in": "path",
                                "required": True,
                                "schema": {"type": "integer"},
                            }
                        ],
                        "responses": {"200": {"description": "OK"}},
                    }
                }
            },
        }
        self.operation = self.spec["paths"]["/content/{id}"]["get"]

    def test_valid_document_and_internal_references_need_no_network(self):
        self.spec["components"] = {
            "schemas": {"ContentId": {"type": "integer"}}
        }
        self.operation["parameters"][0]["schema"] = {
            "$ref": "#/components/schemas/ContentId"
        }
        with patch("socket.socket", side_effect=AssertionError("Network access")):
            ai_site_connector_validate(self.spec)

    def test_invalid_parameter_schema_is_rejected(self):
        self.operation["parameters"][0]["schema"]["type"] = "invalid-type"
        with self.assertRaises(OpenAPIValidationError):
            ai_site_connector_validate(self.spec)

    def test_duplicate_parameters_are_rejected(self):
        self.operation["parameters"].append(
            copy.deepcopy(self.operation["parameters"][0])
        )
        with self.assertRaises(OpenAPIValidationError):
            ai_site_connector_validate(self.spec)

    def test_missing_path_parameter_is_rejected(self):
        self.operation["parameters"] = []
        with self.assertRaises(OpenAPIValidationError):
            ai_site_connector_validate(self.spec)

    def test_external_references_are_rejected_without_network(self):
        for ref in (
            "https://example.com/schema.json",
            "file:///example/schema.json",
            "schema.json#/ContentId",
        ):
            with self.subTest(ref=ref):
                self.operation["parameters"][0]["schema"] = {"$ref": ref}
                with patch("socket.socket", side_effect=AssertionError("Network access")):
                    with self.assertRaisesRegex(ValueError, "local JSON pointer"):
                        ai_site_connector_validate(self.spec)

    def test_unresolved_internal_reference_is_rejected(self):
        self.operation["parameters"][0]["schema"] = {
            "$ref": "#/components/schemas/Missing"
        }
        with self.assertRaises(Unresolvable):
            ai_site_connector_validate(self.spec)

    def test_empty_route_registry_is_rejected(self):
        self.spec["paths"] = {}
        with self.assertRaisesRegex(ValueError, "must contain REST paths"):
            ai_site_connector_validate(self.spec)

    def test_command_exit_status_tracks_validation_result(self):
        with tempfile.TemporaryDirectory() as directory:
            document = Path(directory) / "openapi.json"
            for content, expected in ((json.dumps(self.spec), 0), ("{", 1)):
                with self.subTest(expected=expected):
                    document.write_text(content, encoding="utf-8")
                    result = subprocess.run(
                        [sys.executable, "-B", str(Path(__file__).with_name("validate.py")), str(document)],
                        capture_output=True,
                        text=True,
                        check=False,
                    )
                    self.assertEqual(expected, result.returncode, result.stderr)


if __name__ == "__main__":
    unittest.main()
