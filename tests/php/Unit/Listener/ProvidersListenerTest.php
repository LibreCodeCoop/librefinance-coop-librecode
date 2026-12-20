<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Listener;

use OCA\LibreFinanceCoopLibreCode\Listener\ProvidersListener;
use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCoopLibreCode\Settings\LibreCodeSettings;
use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\CsvHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\KimaiHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel as ModuleRevenueModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;

final class ProvidersListenerTest extends TestCase {
	private static function bare(string $class): object {
		return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
	}

	public function testItsModelReplacesTheModulesOwnAndItsScreensAreListed(): void {
		$model = self::bare(RevenueDistributionModel::class);
		$listener = new ProvidersListener($model, new LibreCodeSettings());
		$dispatcher = new class($listener) implements IEventDispatcher {
			public function __construct(private ProvidersListener $listener) {
			}

			public function dispatchTyped(Event $event): void {
				$this->listener->handle($event);
			}
		};
		$module = self::bare(ModuleRevenueModel::class);
		$valued = new ValuedEntriesModel(self::bare(ProductionEntryService::class));
		$registry = new ProviderRegistry($dispatcher, new ProductionProvidersListener($module, $valued,
			self::bare(CsvHoursSource::class), self::bare(KimaiHoursSource::class)));
		self::assertSame($model, $registry->model('revenue_distribution'));
		self::assertSame($valued, $registry->model('valued_entries'));
		self::assertTrue($registry->revenueFromApp());
		self::assertSame(['librecode'], array_keys($registry->settingsContributions()));
		self::assertSame(['overrides', 'sector_contacts'], $registry->settingsContributions()['librecode']->capabilities(7));
	}

	public function testTheModelKeepsTheModulesIdsAndContract(): void {
		$model = self::bare(RevenueDistributionModel::class);
		$module = self::bare(ModuleRevenueModel::class);
		self::assertSame([$module->id(), $module->kernelVersion(), ProductionModel::CONTRACT_VERSION],
			[$model->id(), $model->kernelVersion(), $model->contractVersion()]);
	}

	public function testOtherEventsAreIgnored(): void {
		$listener = new ProvidersListener(self::bare(RevenueDistributionModel::class), new LibreCodeSettings());
		$listener->handle(new Event());
		$event = new RegisterProductionProvidersEvent();
		$listener->handle($event);
		self::assertSame(['revenue_distribution'], array_keys($event->models()));
	}
}
