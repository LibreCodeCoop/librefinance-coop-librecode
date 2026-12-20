<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance LibreCode production

Nextcloud app with the production model LibreCode Coop uses with the
[cooperative production module](https://github.com/LibreCodeCoop/librefinance-cooperative-production)
of LibreFinance.

Requires LibreFinance and LibreFinance Cooperative Production. Development
preview.

## Development

```sh
composer install
composer run lint
composer run test:unit
```

Unit tests use synthetic data only.
