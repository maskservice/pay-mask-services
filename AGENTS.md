# AGENTS.md — maskservice/pay-mask-services

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Authentication via PersonAuth (`pay-mask-services`) is mandatory (`HTTP 401` when unauthenticated).
- Keep channel HMAC secrets strictly outside Git in `/var/www/vhosts/mask.services/pay-mask-services-private/channel.config.php`.
- Run `make test` and `wellman check` before claiming done.
