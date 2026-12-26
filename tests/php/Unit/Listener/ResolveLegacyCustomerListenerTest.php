<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Listener;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\PublicAPI\ResolveLegacyCustomerEvent;
use OCA\LibreFinanceCoopLibreCode\Listener\ResolveLegacyCustomerListener;
use OCA\LibreFinanceCoopLibreCode\Service\SectorContactService;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContexts;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionRuns;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\ActiveMembers;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;

/**
 * The legacy customer_cnpj + sector pair that LibreFinance migrates to the
 * attributed customer resolves to the sector contact the calculation used.
 * Synthetic tax ids and contacts only.
 */
final class ResolveLegacyCustomerListenerTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const TAX_ID = '11222333000181';

	protected function setUp(): void {
		$row = static fn (int $id, int $space, string $sector, int $contact): array => ['id' => $id, 'space_id' => $space,
			'tax_id' => self::TAX_ID, 'sector' => $sector, 'contact_id' => $contact, 'updated_by' => 'synthetic-manager',
			'updated_at' => 1767225600];
		$this->tables = ['lfcl_sector_contacts' => [$row(1, self::SPACE, 'north', 401), $row(2, self::SPACE, 'são paulo', 402),
			$row(3, 8, 'south', 403)]];
	}

	private function listener(): ResolveLegacyCustomerListener {
		$finance = $this->createStub(FinanceApi::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$db = $this->db();
		$members = new MemberService($db, $finance, $time);
		$settings = new SettingsService($db, $finance, $time);
		$runs = new RunRepository($db);
		$contexts = new ProductionContexts($finance, $settings, $members,
			new HoursService($db, $finance, $time, new ActiveMembers($members), $settings, $runs));
		return new ResolveLegacyCustomerListener(new SectorContactService($db, $time, new ProductionRuns($runs), $contexts));
	}

	/** @return list<int> */
	private function answers(int $space, string $taxId, string $sector): array {
		$event = new ResolveLegacyCustomerEvent($space, $taxId, $sector);
		$this->listener()->handle($event);
		return $event->answers();
	}

	public function testTheSectorContactOfThePairIsTheAnswer(): void {
		// Normalized as the calculation reads the custom fields: punctuation and case of the tax id,
		// spaces and case of the sector.
		self::assertSame([401], $this->answers(self::SPACE, '11.222.333/0001-81', '  North '));
		self::assertSame([402], $this->answers(self::SPACE, self::TAX_ID, 'SÃO PAULO'));
	}

	public function testWithoutAMappingOrASectorItDoesNotAnswer(): void {
		self::assertSame([], $this->answers(self::SPACE, self::TAX_ID, 'east'));
		self::assertSame([], $this->answers(self::SPACE, self::TAX_ID, '   '));
		// Another workspace's mapping, a malformed tax id.
		self::assertSame([], $this->answers(self::SPACE, self::TAX_ID, 'south'));
		self::assertSame([], $this->answers(self::SPACE, '1122', 'north'));
	}

	public function testOtherEventsAreIgnored(): void {
		$this->listener()->handle(new Event());
		$this->addToAssertionCount(1);
	}
}
