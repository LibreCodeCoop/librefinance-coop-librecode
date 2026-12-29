<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\AppInfo;

use OCA\LibreFinanceCoopLibreCode\Listener\ContactsMergedListener;
use OCA\LibreFinanceCoopLibreCode\Listener\ModuleFieldsListener;
use OCA\LibreFinanceCoopLibreCode\Listener\ProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'librefinance_coop_librecode';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		// The event class belongs to the production module; the listener only runs when the
		// module dispatches it, so the app loads (and does nothing) without the module.
		$context->registerEventListener(RegisterProductionProvidersEvent::class, ProvidersListener::class);
		// Records of contacts that LibreFinance merges follow the kept contact (a core without the event never dispatches it).
		$context->registerEventListener('OCA\\LibreFinance\\PublicAPI\\ContactsMergedEvent', ContactsMergedListener::class);
		// The customer fields of the calculation, added to the core records (a core without module fields never dispatches it).
		$context->registerEventListener('OCA\\LibreFinance\\PublicAPI\\RegisterModuleFieldsEvent', ModuleFieldsListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
