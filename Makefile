.PHONY: validate test verify publish check

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	for f in app/lib/*.php app/public/*.php; do php -l "$$f"; done

test: validate
	php tests/test_channel.php
	php tests/test_router_client.php

verify: test

publish:
	bash deploy/publish-plesk.sh

check: test
	wellman check
