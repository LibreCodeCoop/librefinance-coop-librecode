<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode;

/**
 * Native OpenAPI response types of the LibreCode production app.
 *
 * @psalm-type LibreFinanceCoopLibreCodeError = array{error: string}
 *
 * @psalm-type LibreFinanceCoopLibreCodeOverride = array{
 *     id: int,
 *     entityKind: 'event'|'document',
 *     entityKey: string,
 *     competence: ?string,
 *     discountPercent: ?string,
 *     treatment: 'include_pending'|'ignore'|'distinct'|null,
 *     customerContactId: ?int,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceCoopLibreCodeOverrideList = array{
 *     overrides: list<LibreFinanceCoopLibreCodeOverride>,
 * }
 *
 * @psalm-type LibreFinanceCoopLibreCodeSectorContact = array{
 *     taxId: string,
 *     sector: string,
 *     contactId: int,
 *     updatedBy: string,
 *     updatedAt: int,
 * }
 *
 * @psalm-type LibreFinanceCoopLibreCodeSectorContactList = array{
 *     sectorContacts: list<LibreFinanceCoopLibreCodeSectorContact>,
 * }
 */
final class ResponseDefinitions {
}
