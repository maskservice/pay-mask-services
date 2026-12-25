# maskservice/pay-mask-services (`https://pay.mask.services/`)

Kanał płatności i subskrypcji dla **MaskService** ([mask.services](https://mask.services)), dostępny wyłącznie dla zalogowanych użytkowników (**PersonAuth OIDC + PKCE**, `client_id: pay-mask-services`), przekierowujący rozliczenia przez centralny geo-router [`api.prototypowanie.pl`](https://github.com/prototypowanie/api-prototypowanie-pl).

## Testy i standardy

```bash
make validate   # walidacja ssot/project.ssot.json + składni PHP
make test       # test bramki 401, PersonAuth redirect, geo-routingu oraz przekierowania do api.prototypowanie.pl
make check      # make test + wellman check
```

## Dokumentacja

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)

Repository-specific rules for agents: [docs/information/agent-rules.md](docs/information/agent-rules.md).
