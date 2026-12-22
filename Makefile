.PHONY: validate test publish check

validate:
	@if [ -d "$${PROJECT_SSOT_SRC:-/home/tom/github/wellmanifest/project-ssot/src}" ]; then \
		PYTHONPATH="$${PROJECT_SSOT_SRC:-/home/tom/github/wellmanifest/project-ssot/src}" python3 -m project_ssot validate ssot/project.ssot.json; \
	elif python3 -c "import project_ssot" 2>/dev/null; then \
		python3 -m project_ssot validate ssot/project.ssot.json; \
	else \
		python3 -c "import json; d = json.load(open('ssot/project.ssot.json', encoding='utf-8')); assert isinstance(d, dict) and d; print('ok (json fallback)')"; \
	fi
	for f in app/lib/*.php app/public/*.php; do php -l "$$f"; done

test: validate
	php tests/test_channel.php

publish:
	bash deploy/publish-plesk.sh

check: test
	wellman check
