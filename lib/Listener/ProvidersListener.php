<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Listener;

use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCoopLibreCode\Policy\LegacyTimeTrackerPolicy;
use OCA\LibreFinanceCoopLibreCode\Settings\LibreCodeSettings;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerPolicy;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers the `revenue_distribution` production model, the `librecode`
 * settings screens and, on a module that offers time tracker policies, the
 * legacy LibreCode rules for time tracker entries. The policy is built only
 * there, since it implements an interface older modules do not have.
 *
 * @template-implements IEventListener<RegisterProductionProvidersEvent>
 */
final class ProvidersListener implements IEventListener {
	public function __construct(
		private RevenueDistributionModel $model,
		private LibreCodeSettings $settings,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof RegisterProductionProvidersEvent) {
			return;
		}
		$event->registerModel($this->model);
		$event->registerSettings($this->settings);
		if (interface_exists(TimeTrackerPolicy::class) && method_exists($event, 'registerTimeTrackerPolicy')) {
			$event->registerTimeTrackerPolicy(new LegacyTimeTrackerPolicy());
		}
	}
}
