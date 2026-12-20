<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance LibreCode production

Nextcloud app with the production model LibreCode Coop uses with the
[cooperative production module](https://github.com/LibreCodeCoop/librefinance-cooperative-production)
of LibreFinance.

It registers the module's `revenue_distribution` model: each month's
receipts, customer costs and internal expenses read from LibreFinance (with
the legacy custom fields and this app's entry overrides) give a production
base that is distributed to the members by the hours they worked for each
customer. The model has the same kernel version, hashes the same inputs and
calculates the same results as the module's own copy, so runs calculated
before this app was installed keep their hash. It also keeps, per workspace,
the entry overrides and the contacts of the sectors of public customers, and
lists its screens (`overrides`, `sector_contacts`) in the module's
capabilities under the `librecode` settings key.

Requires LibreFinance and LibreFinance Cooperative Production (0.8.6 or
later). Development preview.

## API

Every route passes the cooperative production module's gate (the module
enabled in the workspace and the manager role). See `openapi.json`.

| Route | |
| --- | --- |
| `GET`/`PUT /api/spaces/{spaceId}/overrides`, `DELETE /api/spaces/{spaceId}/overrides/{overrideId}` | Override of one core entry: competence, discount, treatment or customer |
| `GET`/`PUT`/`DELETE /api/spaces/{spaceId}/sector-contacts` | Contact of each (tax id, sector) of a public customer |

Runs are calculated, approved and published with the module's routes. An
override of an entry an approved run read, or of a revenue month an approved
run closed, is refused (`409 competence_closed`). Sector contacts are not
checked against approved runs: a change only affects runs calculated after it.

## Taking over from the module

Before this app, the module kept the overrides and the sector contacts
itself. Installing this app copies them, once, for each workspace this app
has nothing of yet, in the module's order. The module's copy is left in
place; while this app is installed the module refuses to change it
(`409 librecode_managed_by_app`).

The copy runs once. Once this app has taken over, keep it enabled: with it
disabled the module calculates with its own (older) copy, and the rows
changed meanwhile are not copied again when the app is enabled back.

## Development

```sh
composer install
composer run lint
composer run test:unit
(cd vendor-bin/openapi-extractor && composer install) && composer run openapi
```

Unit tests use synthetic data only. They run against the module's code (a
development dependency), keep the module's golden vectors and check that
the runs pinned by the module hash and calculate the same with this app's
model. The installed-Nextcloud suite is `tests/integration-setup.php`
(before enabling this app) then `tests/integration.php`.
