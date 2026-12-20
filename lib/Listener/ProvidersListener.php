<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Listener;

use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCoopLibreCode\Settings\LibreCodeSettings;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers the `revenue_distribution` production model (it replaces the
 * module's own) and the `librecode` settings screens.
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
		if ($event instanceof RegisterProductionProvidersEvent) {
			$event->registerModel($this->model);
			$event->registerSettings($this->settings);
		}
	}
}
