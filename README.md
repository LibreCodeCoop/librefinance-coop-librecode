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
calculates the same results as the module's own copy had (up to module
0.8), so runs calculated before this app was installed keep their hash. It
also keeps, per workspace, the entry overrides and the contacts of the
sectors of public customers, and lists its screens (`overrides`,
`sector_contacts`) in the module's capabilities under the `librecode`
settings key.

On module 0.9 or later it also registers the `librecode` time tracker
policy: the legacy rules the module's time tracker rules apply to the
entries of the Kimai connector (entries of the workspace's internal contacts
always count; others only on projects with a time budget active in the
month; each external contact is contracted the greatest of its first
project's budget, its customer's budget and the month's worked time).

Requires LibreFinance and LibreFinance Cooperative Production (0.8.6 or
later; 0.9 or later for the time tracker policy). Since module 0.9 the
revenue distribution model is only this app's: install both in one
maintenance window (see the module's `docs/UPGRADE.md`). Development
preview.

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

## Attributed customer

This app adds its own fields to the LibreFinance records (core module
fields, in the section "Cooperative production (LibreCode)" of forms and
details, each with an explanation behind a "(?)"):

- *Customer who originated the cost* (`attributed_customer`) on bills,
  their items and outgoing movements: a cost incurred for a specific
  customer, deducted from that customer's revenue before production is
  divided among the members. Empty for the cooperative's own costs.
- *Customer this revenue belongs to* (`attributed_revenue_customer`) on
  sales invoices, their items and incoming movements: a sale made for
  another customer than the invoice's, or the customer of a receipt without
  an invoice.

A movement takes one of the two customer fields, by its direction as
LibreFinance decides it (bank-side sum negative: outgoing; positive:
incoming); a transfer between own accounts takes neither.
- *Default customer of this supplier's costs* (`default_attributed_customer`)
  on contacts: new bills of the supplier start with it.

The fields belong to this app (listed only while it is enabled) and the
production module reads and writes their values (the id this app reads the
core with). Their values change
neither balances nor accounting.

The attributed customer is the customer whose cost or revenue the entry
is: below an explicit override of this app, above the legacy
`customer_cnpj` and `sector` custom fields, which are only read while they
exist (calculation memory source `attributed_customer`). A document's
payments take the document's customer; a payment of a document without any
attribution (neither the document nor an item) and without an explicit
customer takes its movement's, so a document's payments of different
customers count one input line each (`document:<id>#<contact id>`).

A bill or invoice whose lines name different customers (a line without one
takes the document's) is split: each customer counts the share of the
document's money (its payments of the month, or the document by its
competence) in proportion to its lines' totals, truncated to the cent, the
cents left going to the largest share (first in line order), which also
takes what is left of the prorated gross and withheld taxes, so the shares
add up to the unsplit values. A customer whose share is zero gets no line;
when a single customer is left, the document counts unsplit for it. Each share is
an input line `<line key>#<contact id>` (`#none` when it has no customer,
which blocks a customer cost or receipt like an unattributed one) with
`detail.attribution` (its lines, their total and the document lines' total)
and source `attributed_line` when its lines name the customer. An explicit
override naming the document's customer is never split; documents whose
lines all inherit count as before (same lines, same input hash). Lines
whose totals cannot be shared (negative share or no positive total) block
(`line_attribution_unsplittable`).

### Moving the native attribution (transitional)

LibreFinance versions before module fields kept the attributed customer in
columns of their own. Until they are dropped, copy them into this app's
fields once per workspace, before recalculating, as a manager of the
workspace:

```
occ librefinance-coop-librecode:module-fields:copy-from-core <spaceId> <user>          # dry run
occ librefinance-coop-librecode:module-fields:copy-from-core <spaceId> <user> --apply
```

Per kind (bill, invoice, their lines, journal, contact) and field it prints
the native values, those to copy, those already the same and the conflicts
(a module field that names another customer is never changed). A journal
goes to the field of its direction: outgoing to `attributed_customer`,
incoming to `attributed_revenue_customer`; one with neither (a transfer
between own accounts, or no bank legs) is listed as refused in the row
`journal unclassified`, with the reason, also in a dry run. With `--apply`
it also prints how many were written and each record LibreFinance refused;
any refusal makes the command fail. Running it again copies nothing twice.

## Taking over from the module

Before this app, the module kept the overrides and the sector contacts
itself. Installing this app copies them, once, for each workspace this app
has nothing of yet, in the module's order. The module's copy is left in
place, read-only: module 0.8 refuses to change it while this app is
installed (`409 librecode_managed_by_app`) and module 0.9 no longer has
routes for it.

The copy runs once. Once this app has taken over, keep it enabled: with it
disabled, module 0.9 blocks revenue distribution runs
(`production_model_unavailable`) and module 0.8 calculates with its own
(older) copy; the rows changed meanwhile are not copied again when the app
is enabled back.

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
(on module 0.8, before enabling this app), then, after upgrading the module
to 0.9 and enabling this app, `tests/integration.php`.
