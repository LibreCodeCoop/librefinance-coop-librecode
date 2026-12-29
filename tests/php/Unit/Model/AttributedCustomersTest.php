<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Model;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCoopLibreCode\Tests\Unit\Domain\Production\InputClassifierTest as C;
use OCA\LibreFinanceCoopLibreCode\Tests\Unit\ModuleFieldsFinanceApi;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use PHPUnit\Framework\TestCase;

/**
 * The attributed customers the model reads from this app's module fields
 * (RevenueDistributionModel::withAttributedCustomers). Synthetic ids only.
 */
final class AttributedCustomersTest extends TestCase {
	private const SPACE = 7;

	/** @var array<string, array<int, mixed>> values by "key|entityKind" and entity id */
	private array $values = [];
	/** @var list<array{string, string, list<int>}> reads: key, entity kind, ids */
	private array $reads = [];
	/** @var list<array{code: string, reference: string}> */
	private array $blockers = [];

	private static function bare(string $class): object {
		return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
	}

	private function context(?FinanceApi $finance = null): ProductionContext {
		if ($finance === null) {
			$finance = $this->createStub(ModuleFieldsFinanceApi::class);
			$finance->method('moduleFieldValues')->willReturnCallback(function (int $space, string $module, string $key,
				string $kind, array $ids): array {
				self::assertSame([self::SPACE, 'librefinance_coop_production'], [$space, $module]);
				self::assertLessThanOrEqual(500, count($ids));
				$this->reads[] = [$key, $kind, $ids];
				return array_intersect_key($this->values[$key . '|' . $kind] ?? [], array_flip($ids));
			});
		}
		return new ProductionContext(self::SPACE, $finance, self::bare(SettingsService::class),
			self::bare(MemberService::class), self::bare(HoursService::class));
	}

	/** @param list<array{int, int}> $lines id, totalMinor */
	private static function withLines(array $document, array $lines): array {
		$document['lines'] = array_map(static fn (array $l): array => ['id' => $l[0], 'lineNo' => $l[0] % 10,
			'totalMinor' => $l[1]], $lines);
		return $document;
	}

	public function testDocumentsLinesAndEventsTakeTheModuleFields(): void {
		// Bill 1 for customer 401, its line 12 for 402; invoice 2 for 403 by its line 21 only;
		// bill 3 without any: its payment takes its movement's (journal 30); journal 40 has no document.
		$this->values = [
			'attributed_customer|bill' => [1 => 401, 3 => null],
			'attributed_customer|bill_line' => [12 => 402],
			'attributed_revenue_customer|invoice_line' => [21 => 403],
			'attributed_customer|journal' => [10 => 499, 30 => 405, 40 => 406],
			// An incoming movement without a document carries the revenue field.
			'attributed_revenue_customer|journal' => [50 => 407],
		];
		$documents = [
			1 => self::withLines(C::document(1, 'bill', C::COSTS, '2026-04-30', 1000, 0), [[11, 600], [12, 400]]),
			2 => self::withLines(C::document(2, 'invoice', C::SERVICES, '2026-04-30', 2000, 0), [[21, 2000]]),
			3 => self::withLines(C::document(3, 'bill', C::COSTS, '2026-04-30', 500, 0), [[31, 500]]),
		];
		$due = [self::withLines(C::document(4, 'bill', C::COSTS, '2026-05-30', 700, 0), [[41, 700]])];
		$events = [
			C::event('alloc:10', '2026-04-10', 'out', 1000, 1, C::COSTS),
			C::event('alloc:20', '2026-04-11', 'in', 2000, 2, C::SERVICES),
			C::event('alloc:30', '2026-04-12', 'out', 500, 3, C::COSTS),
			C::event('journal:40', '2026-04-13', 'out', 90, null, C::COSTS),
			C::event('journal:50', '2026-04-14', 'in', 80, null, C::SERVICES),
		];
		RevenueDistributionModel::withAttributedCustomers($this->context(), $events, $documents, $due, $this->blockers);

		self::assertSame([401, null, null], array_column($documents, 'attributedCustomerId'));
		self::assertSame([null, 402], array_column($documents[1]['lines'], 'attributedCustomerId'));
		self::assertSame([403], array_column($documents[2]['lines'], 'attributedCustomerId'));
		self::assertNull($due[0]['attributedCustomerId']);
		self::assertSame([null], array_column($due[0]['lines'], 'attributedCustomerId'));
		// The document's value wins over its movement's; else the movement's.
		self::assertSame([401, null, 405, 406, 407], array_column($events, 'attributedCustomerId'));
		self::assertSame([
			['attributed_customer', 'bill', [1, 3, 4]],
			['attributed_revenue_customer', 'invoice', [2]],
			['attributed_customer', 'bill_line', [11, 12, 31, 41]],
			['attributed_revenue_customer', 'invoice_line', [21]],
			['attributed_customer', 'journal', [10, 20, 30, 40, 50]],
			['attributed_revenue_customer', 'journal', [10, 20, 30, 40, 50]],
		], $this->reads);
		self::assertSame([], $this->blockers);
	}

	public function testTheSplitAndTheCustomersOfTheClassifierFollowTheFields(): void {
		$this->values = ['attributed_customer|bill_line' => [12 => 402]];
		$documents = [1 => self::withLines(C::document(1, 'bill', C::COSTS, '2026-04-30', 1000, 0), [[11, 600], [12, 400]])];
		$due = [];
		$events = [C::event('alloc:10', '2026-04-10', 'out', 1000, 1, C::COSTS)];
		RevenueDistributionModel::withAttributedCustomers($this->context(), $events, $documents, $due, $this->blockers);
		// Lines of different customers: the classifier splits the document, no customer of the whole.
		self::assertSame([], RevenueDistributionModel::attributedCustomers($events, $documents));
		$this->values = ['attributed_customer|bill_line' => [11 => 402, 12 => 402]];
		RevenueDistributionModel::withAttributedCustomers($this->context(), $events, $documents, $due, $this->blockers);
		// Every line names the same customer: the whole document is that customer's.
		self::assertSame(['document:1' => 402, 'event:alloc:10' => 402],
			RevenueDistributionModel::attributedCustomers($events, $documents));
	}

	public function testReadsInChunksOfTheCoreLimit(): void {
		$documents = [];
		for ($id = 1; $id <= 501; $id++) {
			$documents[$id] = C::document($id, 'bill', C::COSTS, '2026-04-30', 100, 0);
		}
		$this->values = ['attributed_customer|bill' => [501 => 7]];
		$events = [];
		$due = [];
		RevenueDistributionModel::withAttributedCustomers($this->context(), $events, $documents, $due, $this->blockers);
		self::assertSame([500, 1], array_map(static fn (array $r): int => count($r[2]),
			array_values(array_filter($this->reads, static fn (array $r): bool => $r[1] === 'bill'))));
		self::assertSame(7, $documents[501]['attributedCustomerId']);
	}

	public function testAFieldTheWorkspaceDoesNotHaveBlocksTheRun(): void {
		$finance = $this->createStub(ModuleFieldsFinanceApi::class);
		$finance->method('moduleFieldValues')->willReturnCallback(static fn (int $space, string $module, string $key,
			string $kind, array $ids): array => $kind === 'bill'
				? throw new DomainException('custom_field_not_found') : []);
		$documents = [1 => C::document(1, 'bill', C::COSTS, '2026-04-30', 100, 0)];
		$events = [C::event('alloc:10', '2026-04-10', 'out', 100, 1, C::COSTS)];
		$due = [];
		RevenueDistributionModel::withAttributedCustomers($this->context($finance), $events, $documents, $due,
			$this->blockers);
		self::assertNull($documents[1]['attributedCustomerId']);
		self::assertNull($events[0]['attributedCustomerId']);
		// Named by key and kind, never silently empty.
		self::assertSame([['code' => 'module_field_missing', 'reference' => 'attributed_customer:bill']],
			$this->blockers);
	}

	public function testOtherCoreRefusalsAreNotHidden(): void {
		$finance = $this->createStub(ModuleFieldsFinanceApi::class);
		$finance->method('moduleFieldValues')->willThrowException(new DomainException('module_disabled'));
		$documents = [1 => C::document(1, 'bill', C::COSTS, '2026-04-30', 100, 0)];
		$events = [];
		$due = [];
		$this->expectExceptionMessage('module_disabled');
		RevenueDistributionModel::withAttributedCustomers($this->context($finance), $events, $documents, $due,
			$this->blockers);
	}

	public function testACoreWithoutModuleFieldsCannotCalculate(): void {
		$documents = [];
		$events = [];
		$due = [];
		$this->expectExceptionMessage('core_read_api_unavailable');
		RevenueDistributionModel::withAttributedCustomers($this->context($this->createStub(FinanceApi::class)),
			$events, $documents, $due, $this->blockers);
	}
}
