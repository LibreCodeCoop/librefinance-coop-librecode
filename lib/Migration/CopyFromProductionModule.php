<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Migration;

use OCA\LibreFinanceCoopLibreCode\Service\OverrideService;
use OCA\LibreFinanceCoopLibreCode\Service\SectorContactService;
use OCA\LibreFinanceCoopLibreCode\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Throwable;

/**
 * Takes over the LibreCode model's inputs the cooperative production module
 * kept before this app existed: per workspace, the overrides
 * (lfcp_overrides) and the sector contacts (lfcp_sector_contacts). A
 * workspace is copied only while this app has neither of it, and the copy
 * runs once (app config copied_from_module): an upgrade never brings back
 * rows deleted here.
 * Overrides are copied in id order, so the approval digest of the explicit
 * overrides (their order included) stays the module's. The module's rows are
 * left in place (read-only for the module while this app is installed).
 */
final class CopyFromProductionModule implements IRepairStep {
	private const COLUMNS = [
		'lfcp_overrides' => [OverrideService::TABLE, ['space_id', 'entity_kind', 'entity_key', 'competence',
			'discount_percent', 'treatment', 'customer_contact_id', 'updated_by', 'updated_at']],
		'lfcp_sector_contacts' => [SectorContactService::TABLE, ['space_id', 'tax_id', 'sector', 'contact_id',
			'updated_by', 'updated_at']],
	];
	private const INTEGERS = ['space_id', 'customer_contact_id', 'contact_id', 'updated_at'];
	public const DONE = 'copied_from_module';

	public function __construct(
		private IDBConnection $db,
		private IAppConfig $config,
	) {
	}

	public function getName(): string {
		return 'Copy the overrides and sector contacts kept by the cooperative production module';
	}

	public function run(IOutput $output): void {
		if ($this->config->getValueBool(Application::APP_ID, self::DONE)) {
			return;
		}
		$spaces = [];
		foreach (array_keys(self::COLUMNS) as $table) {
			if (!$this->db->tableExists($table)) {
				continue;
			}
			$q = $this->db->getQueryBuilder();
			$q->selectDistinct('space_id')->from($table);
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				$spaces[(int)$row['space_id']] = true;
			}
		}
		ksort($spaces);
		$copied = 0;
		foreach (array_keys($spaces) as $spaceId) {
			if ($this->hasOwnData($spaceId)) {
				continue;
			}
			$this->db->beginTransaction();
			try {
				foreach (self::COLUMNS as $from => [$to, $columns]) {
					if ($this->db->tableExists($from)) {
						$this->copy($from, $to, $spaceId, $columns);
					}
				}
				$this->db->commit();
			} catch (Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			$copied++;
		}
		$this->config->setValueBool(Application::APP_ID, self::DONE, true);
		if ($copied > 0) {
			$output->info('Copied the overrides and sector contacts of ' . $copied . ' workspace(s) from the cooperative production module');
		}
	}

	private function hasOwnData(int $spaceId): bool {
		foreach ([OverrideService::TABLE, SectorContactService::TABLE] as $table) {
			$q = $this->db->getQueryBuilder();
			$q->select('space_id')->from($table)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			if ($q->executeQuery()->fetchOne() !== false) {
				return true;
			}
		}
		return false;
	}

	/** @param list<string> $columns copied as they are, in the source id order (the ids are new) */
	private function copy(string $from, string $to, int $spaceId, array $columns): void {
		$q = $this->db->getQueryBuilder();
		$q->select(...$columns)->from($from)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert($to);
			foreach ($columns as $column) {
				$value = $row[$column];
				$type = match (true) {
					$value === null => IQueryBuilder::PARAM_NULL,
					in_array($column, self::INTEGERS, true) => IQueryBuilder::PARAM_INT,
					default => IQueryBuilder::PARAM_STR,
				};
				$insert->setValue($column, $insert->createNamedParameter(
					$type === IQueryBuilder::PARAM_INT ? (int)$value : $value, $type));
			}
			$insert->executeStatement();
		}
	}
}
