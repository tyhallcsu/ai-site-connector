#!/usr/bin/env python3
"""Validate a generated OpenAPI document without fetching external references."""

import argparse
import json
import sys
from pathlib import Path

from jsonschema_path import SchemaPath
from openapi_spec_validator import OpenAPIV30SpecValidator


def ai_site_connector_check_references(value):
    """Require a self-contained document, including unused components."""
    if isinstance(value, dict):
        for key, child in value.items():
            if key == "$ref" and (
                not isinstance(child, str) or not child.startswith("#/")
            ):
                raise ValueError("OpenAPI $ref must be a local JSON pointer")
            ai_site_connector_check_references(child)
    elif isinstance(value, list):
        for child in value:
            ai_site_connector_check_references(child)


def ai_site_connector_validate(spec):
    """Use bundled OpenAPI 3.0 schemas and disable all external URI handlers."""
    ai_site_connector_check_references(spec)
    if not isinstance(spec, dict) or not spec.get("paths"):
        raise ValueError("Generated OpenAPI document must contain REST paths")
    schema = SchemaPath.from_dict(spec, handlers={})
    OpenAPIV30SpecValidator(schema).validate()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("document", type=Path, help="JSON saved from openapi.json")
    args = parser.parse_args()
    try:
        with args.document.open(encoding="utf-8") as source:
            ai_site_connector_validate(json.load(source))
    except Exception as error:
        print(f"OpenAPI validation failed: {error}", file=sys.stderr)
        return 1
    print("Generated OpenAPI document passed offline validation.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
