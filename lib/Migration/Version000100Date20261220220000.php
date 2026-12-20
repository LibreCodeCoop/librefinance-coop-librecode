<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The overrides of core entries and the sector contacts of the LibreCode
 * model, with the columns the cooperative production module used for them.
 * Timestamps are BIGINT Unix seconds, as in the module.
 */
final class Version000100Date20261220220000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lfcl_overrides')) {
			$t = $schema->createTable('lfcl_overrides');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('entity_kind', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('entity_key', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('competence', 'string', ['notnull' => false, 'length' => 7]);
			$t->addColumn('discount_percent', 'string', ['notnull' => false, 'length' => 25]);
			$t->addColumn('treatment', 'string', ['notnull' => false, 'length' => 16]);
			$t->addColumn('customer_contact_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'entity_kind', 'entity_key'], 'lfcl_ov_key');
		}

		if (!$schema->hasTable('lfcl_sector_contacts')) {
			$t = $schema->createTable('lfcl_sector_contacts');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('tax_id', 'string', ['notnull' => true, 'length' => 40]);
			$t->addColumn('sector', 'string', ['notnull' => true, 'length' => 120]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'tax_id', 'sector'], 'lfcl_sc_key');
		}

		return $schema;
	}
}
