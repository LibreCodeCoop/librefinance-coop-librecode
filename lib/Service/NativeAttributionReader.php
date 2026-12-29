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
