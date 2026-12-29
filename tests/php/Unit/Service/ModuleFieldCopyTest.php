<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinanceCoopLibreCode\Service\ModuleFieldCopy;
use OCA\LibreFinanceCoopLibreCode\Service\NativeAttributionReader;
use OCA\LibreFinanceCoopLibreCode\Tests\Unit\ModuleFieldsFinanceApi;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContexts;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;

/** The transitional copy of the native attributions into the module fields. Synthetic ids only. */
final class ModuleFieldCopyTest extends DatabaseTestCase {
	private const SPACE = 7;

	/** @var array<string, array<int, int>> module field values by "key|entityKind" and entity id */
	private array $module = [];
	/** @var list<array{string, string, list<int>}> writes: key, entity kind, ids */
	private array $fieldWrites = [];

	protected function setUp(): void {
		$this->tables = [
			'lfi_invoices' => [
				['id' => 1, 'space_id' => self::SPACE, 'kind' => 'bill', 'status' => 'paid', 'attributed_contact_id' => 401],
				['id' => 2, 'space_id' => self::SPACE, 'kind' => 'invoice', 'status' => 'issued', 'attributed_contact_id' => 402],
				['id' => 3, 'space_id' => self::SPACE, 'kind' => 'bill', 'status' => 'removed', 'attributed_contact_id' => 403],
				['id' => 4, 'space_id' => self::SPACE, 'kind' => 'bill', 'status' => 'draft', 'attributed_contact_id' => null],
				['id' => 5, 'space_id' => 8, 'kind' => 'bill', 'status' => 'paid', 'attributed_contact_id' => 409],
			],
			'lfi_invoice_lines' => [
				['id' => 11, 'space_id' => self::SPACE, 'invoice_id' => 1, 'attributed_contact_id' => null],
				['id' => 12, 'space_id' => self::SPACE, 'invoice_id' => 1, 'attributed_contact_id' => 404],
				['id' => 21, 'space_id' => self::SPACE, 'invoice_id' => 2, 'attributed_contact_id' => 405],
				['id' => 31, 'space_id' => self::SPACE, 'invoice_id' => 3, 'attributed_contact_id' => 405],
				['id' => 41, 'space_id' => self::SPACE, 'invoice_id' => 4, 'attributed_contact_id' => 406],
			],
			'lf_journals' => [
				['id' => 30, 'space_id' => self::SPACE, 'attributed_contact_id' => 407],
				['id' => 31, 'space_id' => self::SPACE, 'attributed_contact_id' => 408],
				['id' => 32, 'space_id' => self::SPACE, 'attributed_contact_id' => 401],
				['id' => 33, 'space_id' => self::SPACE, 'attributed_contact_id' => null],
			],
			'lf_contacts' => [
				['id' => 500, 'space_id' => self::SPACE, 'default_attributed_contact_id' => 401],
				['id' => 501, 'space_id' => self::SPACE, 'default_attributed_contact_id' => null],
			],
		];
	}

	private function copy(): ModuleFieldCopy {
		$finance = $this->createStub(ModuleFieldsFinanceApi::class);
		$finance->method('moduleFieldValues')->willReturnCallback(function (int $space, string $module, string $key,
			string $kind, array $ids): array {
			self::assertSame([self::SPACE, 'librefinance_coop_production'], [$space, $module]);
			return array_intersect_key($this->module[$key . '|' . $kind] ?? [], array_flip($ids));
		});
		$finance->method('setModuleFieldValues')->willReturnCallback(function (int $space, string $module, string $key,
			string $kind, array $values): int {
			// Journal 31 is not an outflow: the core refuses the field there, and the whole call.
			if ($kind === 'journal' && isset($values[31])) {
				throw new DomainException('custom_field_not_applicable');
			}
			$this->fieldWrites[] = [$key, $kind, array_keys($values)];
			foreach ($values as $id => $contact) {
				$this->module[$key . '|' . $kind][$id] = $contact;
			}
			return count($values);
		});
		$bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		return new ModuleFieldCopy(new NativeAttributionReader($this->db()),
			new ProductionContexts($finance, $bare(SettingsService::class), $bare(MemberService::class), $bare(HoursService::class)));
	}

	/** @return array<string, array<string, mixed>> by kind, without the key */
	private static function byKind(array $report): array {
		$out = [];
		foreach ($report as $row) {
			$out[$row['kind']] = array_diff_key($row, ['kind' => true]);
		}
		return $out;
	}

	public function testReadsTheNativeValuesOfTheWorkspace(): void {
		self::assertSame([
			'bill' => [1 => 401],
			'invoice' => [2 => 402],
			// Lines of a removed draft are left out with it.
			'bill_line' => [12 => 404, 41 => 406],
			'invoice_line' => [21 => 405],
			'journal' => [30 => 407, 31 => 408, 32 => 401],
			'contact' => [500 => 401],
		], (new NativeAttributionReader($this->db()))->values(self::SPACE));
	}

	public function testADryRunCountsWithoutWriting(): void {
		$this->module['attributed_customer|journal'] = [30 => 407, 32 => 499];
		$report = self::byKind($this->copy()->run(self::SPACE, false));
		self::assertSame([], $this->fieldWrites);
		self::assertSame(['bill', 'invoice', 'bill_line', 'invoice_line', 'journal', 'contact'], array_keys($report));
		self::assertSame(['key' => 'attributed_customer', 'native' => 3, 'toCopy' => 1, 'alreadySame' => 1,
			'conflicts' => [32], 'written' => 0, 'refused' => []], $report['journal']);
		self::assertSame('attributed_revenue_customer', $report['invoice_line']['key']);
		self::assertSame(['default_attributed_customer', 1], [$report['contact']['key'], $report['contact']['toCopy']]);
	}

	public function testApplyWritesKeepsConflictsReportsRefusalsAndIsIdempotent(): void {
		$this->module['attributed_customer|journal'] = [32 => 499];
		$report = self::byKind($this->copy()->run(self::SPACE, true));
		self::assertSame([
			['attributed_customer', 'bill', [1]],
			['attributed_revenue_customer', 'invoice', [2]],
			['attributed_customer', 'bill_line', [12, 41]],
			['attributed_revenue_customer', 'invoice_line', [21]],
			// The chunk with the refused journal is written one by one.
			['attributed_customer', 'journal', [30]],
			['default_attributed_customer', 'contact', [500]],
		], $this->fieldWrites);
		self::assertSame([1, [31 => 'custom_field_not_applicable'], [32]],
			[$report['journal']['written'], $report['journal']['refused'], $report['journal']['conflicts']]);
		self::assertSame(499, $this->module['attributed_customer|journal'][32]);
		self::assertSame([401, 404, 406], [$this->module['attributed_customer|bill'][1],
			$this->module['attributed_customer|bill_line'][12], $this->module['attributed_customer|bill_line'][41]]);

		$this->fieldWrites = [];
		$again = self::byKind($this->copy()->run(self::SPACE, true));
		self::assertSame([], array_filter($this->fieldWrites, static fn (array $w): bool => $w[1] !== 'journal'));
		self::assertSame([1, 1, 0], [$again['bill']['alreadySame'], $again['journal']['alreadySame'], $again['bill']['written']]);
	}

	public function testThePlanNeverOverwritesAValue(): void {
		self::assertSame(['copy' => [1 => 5], 'same' => 1, 'conflicts' => [3]],
			ModuleFieldCopy::plan([1 => 5, 2 => 6, 3 => 7], [2 => 6, 3 => 8]));
	}
}
