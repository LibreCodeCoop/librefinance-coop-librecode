<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Stand-in for the LibreFinance core event (OCA\LibreFinance\PublicAPI\ResolveLegacyCustomerEvent),
// with its public surface, for unit tests outside Nextcloud.
namespace OCA\LibreFinance\PublicAPI {
	if (!class_exists(ResolveLegacyCustomerEvent::class)) {
		final class ResolveLegacyCustomerEvent extends \OCP\EventDispatcher\Event {
			/** @var list<int> */
			private array $answers = [];

			public function __construct(
				public readonly int $spaceId,
				public readonly string $taxId,
				public readonly string $sector,
			) {
			}

			public function taxIdDigits(): string {
				return (string)preg_replace('/\D+/', '', $this->taxId);
			}

			public function answer(int $contactId): void {
				if ($contactId > 0 && !in_array($contactId, $this->answers, true)) {
					$this->answers[] = $contactId;
				}
			}

			/** @return list<int> */
			public function answers(): array {
				return $this->answers;
			}
		}
	}
}
