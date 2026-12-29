<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit;

use LogicException;
use OCA\LibreFinance\PublicAPI\FinanceApi;

/**
 * The production module's FinanceApi stand-in with the core's module field
 * readers and writers (absent from it), for test doubles.
 */
class ModuleFieldsFinanceApi extends FinanceApi {
	/**
	 * @param list<int> $entityIds
	 * @return array<int, mixed>
	 */
	public function moduleFieldValues(int $spaceId, string $moduleId, string $key, string $entityKind,
		array $entityIds): array {
		throw new LogicException('stub: use a test double');
	}

	/** @param array<int, mixed> $values */
	public function setModuleFieldValues(int $spaceId, string $moduleId, string $key, string $entityKind,
		array $values): int {
		throw new LogicException('stub: use a test double');
	}
}
