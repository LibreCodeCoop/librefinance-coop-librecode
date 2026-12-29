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
			// 30, 32 and 36 outgoing, 31 incoming, 34 a transfer between own accounts, 35 without bank legs.
			'lf_journals' => [
				['id' => 30, 'space_id' => self::SPACE, 'attributed_contact_id' => 407],
				['id' => 31, 'space_id' => self::SPACE, 'attributed_contact_id' => 408],
				['id' => 32, 'space_id' => self::SPACE, 'attributed_contact_id' => 401],
				['id' => 33, 'space_id' => self::SPACE, 'attributed_contact_id' => null],
				['id' => 34, 'space_id' => self::SPACE, 'attributed_contact_id' => 402],
				['id' => 35, 'space_id' => self::SPACE, 'attributed_contact_id' => 403],
				['id' => 36, 'space_id' => self::SPACE, 'attributed_contact_id' => 404],
			],
			'lf_accounts' => [
				['id' => 1, 'space_id' => self::SPACE, 'is_bank' => true],
				['id' => 2, 'space_id' => self::SPACE, 'is_bank' => '1'],
				['id' => 3, 'space_id' => self::SPACE, 'is_bank' => false],
				['id' => 9, 'space_id' => 8, 'is_bank' => true],
			],
			'lf_postings' => [
				...self::postings(30, [1, -1000], [3, 1000]),
				...self::postings(31, [1, 2500], [3, -2500]),
				// Two bank legs: their sum decides.
				...self::postings(32, [1, 300], [2, -500], [3, 200]),
				...self::postings(34, [1, -700], [2, 700]),
				// An account of another space is not a bank leg here.
				...self::postings(35, [3, -100], [9, 100]),
				...self::postings(36, [2, -50], [3, 50]),
			],
			'lf_contacts' => [
				['id' => 500, 'space_id' => self::SPACE, 'default_attributed_contact_id' => 401],
				['id' => 501, 'space_id' => self::SPACE, 'default_attributed_contact_id' => null],
			],
		];
	}

	/** @return list<array<string, int>> */
	private static function postings(int $journal, array ...$legs): array {
		return array_map(static fn (array $leg): array => ['space_id' => self::SPACE, 'journal_id' => $journal,
			'account_id' => $leg[0], 'amount_minor' => $leg[1]], $legs);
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
			// The core refuses journal 36 (say it changed meanwhile), and the whole call.
			if ($kind === 'journal' && isset($values[36])) {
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

	/** @return array<string, array<string, mixed>> by "kind key", without them */
	private static function byKind(array $report): array {
		$out = [];
		foreach ($report as $row) {
			$out[$row['kind'] . ' ' . $row['key']] = array_diff_key($row, ['kind' => true, 'key' => true]);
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
			'journal' => [30 => 407, 31 => 408, 32 => 401, 34 => 402, 35 => 403, 36 => 404],
			'contact' => [500 => 401],
		], (new NativeAttributionReader($this->db()))->values(self::SPACE));
	}

	public function testJournalDirectionsFollowTheBankSideSumLikeTheCore(): void {
		self::assertSame([30 => 'out', 31 => 'in', 32 => 'out', 34 => 'no_direction', 35 => 'no_bank_legs',
			36 => 'out', 37 => 'no_bank_legs'],
			(new NativeAttributionReader($this->db()))->journalDirections(self::SPACE, [30, 31, 32, 34, 35, 36, 37]));
	}

	public function testADryRunCountsWithoutWriting(): void {
		$this->module['attributed_customer|journal'] = [30 => 407, 32 => 499];
		$report = self::byKind($this->copy()->run(self::SPACE, false));
		self::assertSame([], $this->fieldWrites);
		self::assertSame(['bill attributed_customer', 'invoice attributed_revenue_customer',
			'bill_line attributed_customer', 'invoice_line attributed_revenue_customer', 'journal attributed_customer',
			'journal attributed_revenue_customer', 'journal unclassified', 'contact default_attributed_customer'],
			array_keys($report));
		// Outgoing journals go to the cost's customer, incoming ones to the revenue's.
		self::assertSame(['native' => 3, 'toCopy' => 1, 'alreadySame' => 1, 'conflicts' => [32], 'written' => 0,
			'refused' => []], $report['journal attributed_customer']);
		self::assertSame(['native' => 1, 'toCopy' => 1, 'alreadySame' => 0, 'conflicts' => [], 'written' => 0,
			'refused' => []], $report['journal attributed_revenue_customer']);
		// A journal with neither direction is refused with its reason before anything is written.
		self::assertSame(['native' => 2, 'toCopy' => 0, 'alreadySame' => 0, 'conflicts' => [], 'written' => 0,
			'refused' => [34 => 'journal_transfer_between_own_accounts', 35 => 'journal_without_bank_legs']],
			$report['journal unclassified']);
		self::assertSame(1, $report['contact default_attributed_customer']['toCopy']);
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
			['attributed_revenue_customer', 'journal', [31]],
			['default_attributed_customer', 'contact', [500]],
		], $this->fieldWrites);
		$cost = $report['journal attributed_customer'];
		self::assertSame([1, [36 => 'custom_field_not_applicable'], [32]],
			[$cost['written'], $cost['refused'], $cost['conflicts']]);
		self::assertSame(1, $report['journal attributed_revenue_customer']['written']);
		self::assertSame(408, $this->module['attributed_revenue_customer|journal'][31]);
		self::assertArrayNotHasKey(31, $this->module['attributed_customer|journal']);
		self::assertSame([34, 35], array_keys($report['journal unclassified']['refused']));
		self::assertSame(499, $this->module['attributed_customer|journal'][32]);
		self::assertSame([401, 404, 406], [$this->module['attributed_customer|bill'][1],
			$this->module['attributed_customer|bill_line'][12], $this->module['attributed_customer|bill_line'][41]]);

		$this->fieldWrites = [];
		$again = self::byKind($this->copy()->run(self::SPACE, true));
		self::assertSame([], array_filter($this->fieldWrites, static fn (array $w): bool => $w[1] !== 'journal'));
		self::assertSame([1, 1, 1, 0], [$again['bill attributed_customer']['alreadySame'],
			$again['journal attributed_customer']['alreadySame'], $again['journal attributed_revenue_customer']['alreadySame'],
			$again['bill attributed_customer']['written']]);
	}

	public function testThePlanNeverOverwritesAValue(): void {
		self::assertSame(['copy' => [1 => 5], 'same' => 1, 'conflicts' => [3]],
			ModuleFieldCopy::plan([1 => 5, 2 => 6, 3 => 7], [2 => 6, 3 => 8]));
	}
}
