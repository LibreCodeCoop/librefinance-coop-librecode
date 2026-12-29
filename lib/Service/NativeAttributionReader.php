<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * TRANSITIONAL, remove with ModuleFieldCopy once LibreFinance drops its
 * native attribution columns: reads them straight from the core tables
 * (attributed_contact_id of sales invoices, bills, their lines and
 * journals; default_attributed_contact_id of contacts), which FinanceApi
 * does not list for a whole workspace. Read-only.
 */
class NativeAttributionReader {
	/** Journal ids per IN list. */
	private const CHUNK = 500;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * The non-empty native values of one workspace by module field entity
	 * kind (bill, invoice, bill_line, invoice_line, journal, contact) and
	 * entity id, in id order. Removed draft tombstones are left out.
	 *
	 * @return array<string, array<int, int>>
	 */
	public function values(int $spaceId): array {
		$out = ['bill' => [], 'invoice' => [], 'bill_line' => [], 'invoice_line' => [], 'journal' => [], 'contact' => []];
		$kindOf = [];
		foreach ($this->rows('lfi_invoices', ['id', 'kind', 'status', 'attributed_contact_id'], $spaceId) as $row) {
			$kind = (string)$row['kind'];
			if (!in_array($kind, ['bill', 'invoice'], true) || $row['status'] === 'removed') {
				continue;
			}
			$kindOf[(int)$row['id']] = $kind;
			if ($row['attributed_contact_id'] !== null) {
				$out[$kind][(int)$row['id']] = (int)$row['attributed_contact_id'];
			}
		}
		foreach ($this->rows('lfi_invoice_lines', ['id', 'invoice_id', 'attributed_contact_id'], $spaceId) as $row) {
			$kind = $kindOf[(int)$row['invoice_id']] ?? null;
			if ($kind !== null && $row['attributed_contact_id'] !== null) {
				$out[$kind . '_line'][(int)$row['id']] = (int)$row['attributed_contact_id'];
			}
		}
		foreach ($this->rows('lf_journals', ['id', 'attributed_contact_id'], $spaceId) as $row) {
			if ($row['attributed_contact_id'] !== null) {
				$out['journal'][(int)$row['id']] = (int)$row['attributed_contact_id'];
			}
		}
		foreach ($this->rows('lf_contacts', ['id', 'default_attributed_contact_id'], $spaceId) as $row) {
			if ($row['default_attributed_contact_id'] !== null) {
				$out['contact'][(int)$row['id']] = (int)$row['default_attributed_contact_id'];
			}
		}
		foreach ($out as &$values) {
			ksort($values);
		}
		unset($values);
		return $out;
	}

	/**
	 * The direction of journals of one workspace as LibreFinance decides
	 * where a journal module field applies: the sum of its postings on bank
	 * accounts negative is an outflow (out), positive an inflow (in); bank
	 * legs netting to zero (a transfer between own accounts) give
	 * no_direction, a journal without bank legs no_bank_legs.
	 *
	 * @param list<int> $journalIds
	 * @return array<int, 'out'|'in'|'no_direction'|'no_bank_legs'> by journal id
	 */
	public function journalDirections(int $spaceId, array $journalIds): array {
		$bank = [];
		foreach ($this->rows('lf_accounts', ['id', 'is_bank'], $spaceId) as $row) {
			if (in_array($row['is_bank'], [true, 1, '1', 't', 'true'], true)) {
				$bank[(int)$row['id']] = true;
			}
		}
		$sums = [];
		foreach (array_chunk($journalIds, self::CHUNK) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('journal_id', 'account_id', 'amount_minor')->from('lf_postings')
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in('journal_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				if (isset($bank[(int)$row['account_id']])) {
					$journal = (int)$row['journal_id'];
					$sums[$journal] = ($sums[$journal] ?? 0) + (int)$row['amount_minor'];
				}
			}
		}
		$out = [];
		foreach ($journalIds as $id) {
			$sum = $sums[$id] ?? null;
			$out[$id] = match (true) {
				$sum === null => 'no_bank_legs',
				$sum < 0 => 'out',
				$sum > 0 => 'in',
				default => 'no_direction',
			};
		}
		return $out;
	}

	/**
	 * @param list<string> $columns
	 * @return list<array<string, mixed>>
	 */
	private function rows(string $table, array $columns, int $spaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select(...$columns)->from($table)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		return $q->executeQuery()->fetchAllAssociative();
	}
}
