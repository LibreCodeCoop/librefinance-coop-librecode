<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Listener;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use OCA\LibreFinance\PublicAPI\RegisterModuleFieldsEvent;
use OCA\LibreFinanceCoopLibreCode\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application as ProductionModule;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\L10N\IFactory;

/**
 * Adds to the LibreFinance records the fields only the LibreCode calculation
 * needs (core module fields, RegisterModuleFieldsEvent): the customer that
 * originated a cost (bills, their items and outgoing movements), the
 * customer a revenue belongs to (sales invoices, their items and incoming
 * movements) and a supplier's default for its new bills. A movement takes
 * at most one of the two customer fields, by its direction. Core shows them
 * in a section of their own; the calculation reads them
 * (RevenueDistributionModel).
 *
 * The fields belong to this app (listed only while it is enabled) and are
 * handled by the production module (moduleId: the id this app reads the core
 * with, ProductionContext::appId()). Labels are stored once per workspace,
 * so they are translated into the instance's language, not each user's.
 *
 * @template-implements IEventListener<RegisterModuleFieldsEvent>
 */
final class ModuleFieldsListener implements IEventListener {
	/** The customer that originated a cost: bill, bill item, outgoing movement. */
	public const COST_CUSTOMER = 'attributed_customer';
	/** The customer a revenue belongs to: sales invoice, its items, incoming movement. */
	public const REVENUE_CUSTOMER = 'attributed_revenue_customer';
	/** A supplier's default for COST_CUSTOMER on its new bills. */
	public const SUPPLIER_DEFAULT = 'default_attributed_customer';
	/** The module whose identity reads and writes the values. */
	public const MODULE = ProductionModule::APP_ID;

	public function __construct(
		private IFactory $l10n,
	) {
	}

	public function handle(Event $event): void {
		// The production module handles the values: no fields without it.
		if (!$event instanceof RegisterModuleFieldsEvent || !class_exists(ProductionModule::class)) {
			return;
		}
		$l = $this->l10n->get(Application::APP_ID, $this->l10n->findGenericLanguage(Application::APP_ID));
		$section = $l->t('Cooperative production (LibreCode)');
		$event->register(new ModuleFieldDescriptor(
			appId: Application::APP_ID, key: self::COST_CUSTOMER, entityKinds: ['bill', 'bill_line', 'journal'],
			type: 'contact', label: $l->t('Customer who originated the cost'),
			help: $l->t('Use it when this cost was incurred for a specific customer: the production calculation deducts it from that customer\'s revenue before dividing production among members. Leave empty for the cooperative\'s own costs. Does not change balances or accounting.'),
			sectionLabel: $section, appliesTo: ['journal' => 'outflow'],
			defaultFrom: ['entity' => 'contact', 'key' => self::SUPPLIER_DEFAULT], sortOrder: 10, moduleId: self::MODULE));
		$event->register(new ModuleFieldDescriptor(
			appId: Application::APP_ID, key: self::REVENUE_CUSTOMER,
			entityKinds: ['invoice', 'invoice_line', 'journal'],
			type: 'contact', label: $l->t('Customer this revenue belongs to'),
			help: $l->t('Use it when this revenue belongs to another customer than the invoice\'s, or on a receipt without an invoice: the production calculation counts it for that customer. Leave empty for the invoice\'s customer. Does not change balances or accounting.'),
			sectionLabel: $section, appliesTo: ['journal' => 'inflow'], sortOrder: 20, moduleId: self::MODULE));
		$event->register(new ModuleFieldDescriptor(
			appId: Application::APP_ID, key: self::SUPPLIER_DEFAULT, entityKinds: ['contact'],
			type: 'contact', label: $l->t('Default customer of this supplier\'s costs'),
			help: $l->t('New bills from this supplier start with this customer as the customer who originated the cost. Each bill can still be changed.'),
			sectionLabel: $section, sortOrder: 30, moduleId: self::MODULE));
	}
}
