# Offline OpenAPI validation

CI saves the real WordPress REST response from
`/wp-json/ai-site-connector/v1/openapi.json` and validates that local JSON file.
The validator uses bundled OpenAPI 3.0 schemas, rejects external references,
and disables external URI handlers. Only dependency installation needs network
access; the document is never submitted to a hosted validation service.

Run locally with Python 3.10 or newer:

```sh
python3 -m venv .tmp/openapi-venv
.tmp/openapi-venv/bin/python -m pip install -r tests/openapi/requirements.txt
.tmp/openapi-venv/bin/python -B -m unittest discover -s tests/openapi -p 'test_*.py'
OPENAPI_OUTPUT="$PWD/.tmp/openapi.json" bash tests/runtime-smoke.sh
.tmp/openapi-venv/bin/python -B tests/openapi/validate.py .tmp/openapi.json
```

The runtime smoke command needs the same disposable MySQL/WordPress environment
as the other integration tests. The validator's tests need neither WordPress nor
a database and cover invalid schemas, duplicate parameters, missing path
parameters, unresolved references, empty route registries, and offline reference
handling.
