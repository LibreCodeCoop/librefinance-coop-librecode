<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Policy;

use OCA\LibreFinanceCoopLibreCode\Policy\LegacyTimeTrackerPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The legacy rules on the entries a time tracker connector maps, with the
 * synthetic Kimai workspace the module's own Kimai source was tested on.
 */
final class LegacyTimeTrackerPolicyTest extends TestCase {
	private const H = 3600;
	private const EXTERNAL = 50;
	private const INTERNAL = 90;

	/** @var array<int, int> project or customer ID → detail reads */
	private array $reads = [];

	private static function entry(int $row, int $contact, int $project, int $customer, int $seconds): array {
		return ['row' => $row, 'memberId' => 1, 'contactId' => $contact, 'seconds' => $seconds, 'projectId' => $project,
			'customerId' => $customer, 'userId' => 10, 'userAlias' => 'Synthetic'];
	}

	/** @return array{entries: list<array<string, mixed>>, dropped: int, contracts: ?array<int, int>} */
	private function apply(array $entries, bool $contracted): array {
		$projects = [
			100 => ['id' => 100, 'timeBudget' => 36 * self::H, 'start' => null, 'end' => null],
			101 => ['id' => 101, 'timeBudget' => 0, 'start' => null, 'end' => null],
			102 => ['id' => 102, 'timeBudget' => 10 * self::H, 'start' => '2026-04-01', 'end' => null],
		];
		$this->reads = [];
		return (new LegacyTimeTrackerPolicy())->apply(7, '2026-03', $entries,
			function (int $id) use ($projects): array {
				$this->reads['project ' . $id] = ($this->reads['project ' . $id] ?? 0) + 1;
				return $projects[$id];
			},
			function (int $id): array {
				$this->reads['customer ' . $id] = ($this->reads['customer ' . $id] ?? 0) + 1;
				return ['id' => $id, 'timeBudget' => $id === 1000 ? 40 * self::H : 0];
			},
			$contracted, [self::INTERNAL => true]);
	}

	public function testCountsBudgetedActiveProjectsAndInternalContactsAndContractsTheGreatestBudget(): void {
		// 2 h on budgeted project 100 (36 h) of external customer 1000, 1 h of the internal contact,
		// 3 h on unbudgeted project 101 and 1 h on project 102 that starts next month (both dropped).
		$entries = [
			self::entry(1, self::EXTERNAL, 100, 1000, 2 * self::H),
			self::entry(2, self::INTERNAL, 200, 2000, self::H),
			self::entry(3, self::EXTERNAL, 101, 1000, 3 * self::H),
			self::entry(4, self::EXTERNAL, 102, 1000, self::H),
		];
		foreach ([true, false] as $contracted) {
			$result = $this->apply($entries, $contracted);
			self::assertSame([$entries[0], $entries[1]], $result['entries']);
			self::assertSame(2, $result['dropped']);
			// The customer budget (40 h) is above the project's (36 h) and the 2 h worked.
			self::assertSame($contracted ? [self::EXTERNAL => 40 * self::H] : null, $result['contracts']);
			// Each detail is read once; the internal contact's project and customer are not read.
			self::assertSame(['project 100' => 1, 'project 101' => 1, 'project 102' => 1]
				+ ($contracted ? ['customer 1000' => 1] : []), $this->reads);
		}
	}

	public function testItsIdIsLibreCode(): void {
		self::assertSame('librecode', (new LegacyTimeTrackerPolicy())->id());
	}
}
