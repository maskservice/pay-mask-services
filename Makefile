.PHONY: validate test verify publish check

PROJECT_SSOT_SRC ?= /home/tom/github/wellmanifest/project-ssot/src

validate:
	@if [ -d "$(PROJECT_SSOT_SRC)" ]; then \
		PYTHONPATH="$(PROJECT_SSOT_SRC)" python3 -m project_ssot validate ssot/project.ssot.json; \
	elif python3 -c "import project_ssot" 2>/dev/null; then \
		python3 -m project_ssot validate ssot/project.ssot.json; \
	else \
		python3 -c "import json; d = json.load(open('ssot/project.ssot.json', encoding='utf-8')); assert isinstance(d, dict) and d; print('project_ssot not installed: checked JSON syntax only')"; \
	fi
	for f in app/lib/*.php app/public/*.php; do php -l "$$f"; done

# Self-contained gate for CI and coding agents.
verify: validate
	php tests/test_router_client.php

# Also needs the api-prototypowanie-pl checkout for the integration test.
test: verify
	php tests/test_channel.php

publish:
	bash deploy/publish-plesk.sh

check: test
	wellman check
