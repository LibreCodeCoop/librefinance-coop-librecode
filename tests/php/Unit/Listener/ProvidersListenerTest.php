<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Listener;

use OCA\LibreFinanceCoopLibreCode\Listener\ProvidersListener;
use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCoopLibreCode\Policy\LegacyTimeTrackerPolicy;
use OCA\LibreFinanceCoopLibreCode\Settings\LibreCodeSettings;
use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\CsvHoursSource;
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

	public function testItsModelScreensAndTimeTrackerPolicyAreRegistered(): void {
		$model = self::bare(RevenueDistributionModel::class);
		$listener = new ProvidersListener($model, new LibreCodeSettings());
		$dispatcher = new class($listener) implements IEventDispatcher {
			public function __construct(private ProvidersListener $listener) {
			}

			public function dispatchTyped(Event $event): void {
				$this->listener->handle($event);
			}
		};
		$valued = new ValuedEntriesModel(self::bare(ProductionEntryService::class));
		$registry = new ProviderRegistry($dispatcher, new ProductionProvidersListener($valued,
			self::bare(CsvHoursSource::class)));
		self::assertSame($model, $registry->model('revenue_distribution'));
		self::assertSame($valued, $registry->model('valued_entries'));
		self::assertSame(['librecode'], array_keys($registry->settingsContributions()));
		self::assertSame(['overrides', 'sector_contacts'], $registry->settingsContributions()['librecode']->capabilities(7));
		self::assertInstanceOf(LegacyTimeTrackerPolicy::class, $registry->timeTrackerPolicy());
	}

	public function testTheModelKeepsTheModulesIdsAndContract(): void {
		// The ids and kernel version the module's own model had: the stored runs keep their hashes.
		$model = self::bare(RevenueDistributionModel::class);
		self::assertSame(['revenue_distribution', 'lfcp-kernel-1', ProductionModel::CONTRACT_VERSION],
			[$model->id(), $model->kernelVersion(), $model->contractVersion()]);
	}

	public function testOtherEventsAreIgnored(): void {
		$listener = new ProvidersListener(self::bare(RevenueDistributionModel::class), new LibreCodeSettings());
		$listener->handle(new Event());
		$event = new RegisterProductionProvidersEvent();
		$listener->handle($event);
		self::assertSame(['revenue_distribution'], array_keys($event->models()));
		self::assertInstanceOf(LegacyTimeTrackerPolicy::class, $event->timeTrackerPolicy());
	}
}
