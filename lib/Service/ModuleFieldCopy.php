<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Service;

use DomainException;
use OCA\LibreFinanceCoopLibreCode\Listener\ModuleFieldsListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContexts;

/**
 * TRANSITIONAL, remove once LibreFinance drops its native attribution
 * columns: copies them (NativeAttributionReader) into this app's module
 * fields (ModuleFieldsListener) of one workspace, through
 * FinanceApi::setModuleFieldValues with the production module's id, as the
 * calculation reads them. A module field that already has a value is never
 * changed: the same value is already_same, another one a conflict. A dry run
 * writes nothing; running it again copies nothing twice.
 *
 * The native journal attribution applied in any direction; the module
 * fields do not: an outgoing movement takes COST_CUSTOMER, an incoming one
 * REVENUE_CUSTOMER. Each journal goes to the field of its direction
 * (NativeAttributionReader::journalDirections, as LibreFinance decides it);
 * a journal with neither (a transfer between own accounts, no bank legs) is
 * refused in its own row, with the reason, in a dry run too.
 */
class ModuleFieldCopy {
	/** Module field of each entity kind. */
	public const KEYS = [
		'bill' => ModuleFieldsListener::COST_CUSTOMER,
		'bill_line' => ModuleFieldsListener::COST_CUSTOMER,
		'invoice' => ModuleFieldsListener::REVENUE_CUSTOMER,
		'invoice_line' => ModuleFieldsListener::REVENUE_CUSTOMER,
		'contact' => ModuleFieldsListener::SUPPLIER_DEFAULT,
	];
	/** Module field of a journal by its direction. */
	public const JOURNAL_KEYS = [
		'out' => ModuleFieldsListener::COST_CUSTOMER,
		'in' => ModuleFieldsListener::REVENUE_CUSTOMER,
	];
	/** Key of the report row of the journals that take neither field. */
	public const UNCLASSIFIED = 'unclassified';
	/** Ids per FinanceApi call (its DOCUMENTS_MAX_IDS). */
	private const CHUNK = 500;

	public function __construct(
		private NativeAttributionReader $native,
		private ProductionContexts $contexts,
	) {
	}

	/**
	 * Per entity kind and module field (journals: one row per direction,
	 * plus UNCLASSIFIED when some have none): the native values, those to
	 * copy, already the same, conflicts (ids whose module field names another
	 * contact) and the refusals by id: when applied, the core's error code;
	 * on UNCLASSIFIED, always, journal_transfer_between_own_accounts or
	 * journal_without_bank_legs.
	 *
	 * @return list<array{kind: string, key: string, native: int, toCopy: int, alreadySame: int,
	 *     conflicts: list<int>, written: int, refused: array<int, string>}>
	 */
	public function run(int $spaceId, bool $apply): array {
		$context = $this->contexts->of($spaceId);
		$finance = $context->finance();
		$appId = $context->appId();
		$report = [];
		foreach ($this->groups($spaceId) as [$kind, $key, $native]) {
			if ($key === self::UNCLASSIFIED) {
				$report[] = ['kind' => $kind, 'key' => $key, 'native' => count($native), 'toCopy' => 0, 'alreadySame' => 0,
					'conflicts' => [], 'written' => 0, 'refused' => $native];
				continue;
			}
			$module = [];
			foreach (array_chunk(array_keys($native), self::CHUNK) as $chunk) {
				$module += $finance->moduleFieldValues($spaceId, $appId, $key, $kind, $chunk);
			}
			$plan = self::plan($native, $module);
			$row = ['kind' => $kind, 'key' => $key, 'native' => count($native), 'toCopy' => count($plan['copy']),
				'alreadySame' => $plan['same'], 'conflicts' => $plan['conflicts'], 'written' => 0, 'refused' => []];
			if ($apply) {
				foreach (array_chunk($plan['copy'], self::CHUNK, true) as $chunk) {
					try {
						$row['written'] += $finance->setModuleFieldValues($spaceId, $appId, $key, $kind, $chunk);
					} catch (DomainException) {
						// One refused record rolls its chunk back: write them one by one to keep the others.
						foreach ($chunk as $id => $contact) {
							try {
								$row['written'] += $finance->setModuleFieldValues($spaceId, $appId, $key, $kind, [$id => $contact]);
							} catch (DomainException $e) {
								$row['refused'][$id] = $e->getMessage();
							}
						}
					}
				}
			}
			$report[] = $row;
		}
		return $report;
	}

	/**
	 * The native values grouped by kind and module field: journals by
	 * direction, those without one under UNCLASSIFIED with their reason.
	 *
	 * @return list<array{string, string, array<int, int|string>}> kind, key, values by entity id
	 */
	private function groups(int $spaceId): array {
		$groups = [];
		foreach ($this->native->values($spaceId) as $kind => $native) {
			if ($kind !== 'journal') {
				$groups[] = [$kind, self::KEYS[$kind], $native];
				continue;
			}
			$byKey = array_fill_keys([...array_values(self::JOURNAL_KEYS), self::UNCLASSIFIED], []);
			foreach ($this->native->journalDirections($spaceId, array_keys($native)) as $id => $direction) {
				if (isset(self::JOURNAL_KEYS[$direction])) {
					$byKey[self::JOURNAL_KEYS[$direction]][$id] = $native[$id];
				} else {
					$byKey[self::UNCLASSIFIED][$id] = $direction === 'no_direction'
						? 'journal_transfer_between_own_accounts' : 'journal_without_bank_legs';
				}
			}
			foreach ($byKey as $key => $values) {
				if ($key !== self::UNCLASSIFIED || $values !== []) {
					$groups[] = [$kind, $key, $values];
				}
			}
		}
		return $groups;
	}

	/**
	 * @param array<int, int> $native contact id by entity id
	 * @param array<int, mixed> $module the module field's current values by entity id
	 * @return array{copy: array<int, int>, same: int, conflicts: list<int>}
	 */
	public static function plan(array $native, array $module): array {
		$copy = [];
		$same = 0;
		$conflicts = [];
		foreach ($native as $id => $contact) {
			$current = $module[$id] ?? null;
			if ($current === null) {
				$copy[$id] = $contact;
			} elseif ($current === $contact) {
				$same++;
			} else {
				$conflicts[] = $id;
			}
		}
		return ['copy' => $copy, 'same' => $same, 'conflicts' => $conflicts];
	}
}
