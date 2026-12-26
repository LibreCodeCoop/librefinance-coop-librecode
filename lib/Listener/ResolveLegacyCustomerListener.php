<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Listener;

use OCA\LibreFinance\PublicAPI\ResolveLegacyCustomerEvent;
use OCA\LibreFinanceCoopLibreCode\Domain\Production\LegacyFields;
use OCA\LibreFinanceCoopLibreCode\Service\SectorContactService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * While LibreFinance moves the legacy `customer_cnpj` and `sector` custom
 * fields to the native attributed customer, answers the sector contact of
 * the workspace (lfcl_sector_contacts) for the pair, normalized as the
 * calculation reads them today (LegacyFields::taxId and LegacyFields::sector),
 * so the migrated entry keeps the customer the calculation gave it. Without
 * a sector, or without a mapping, it does not answer (core then uses the
 * contact of the tax id). Only reads.
 *
 * @template-implements IEventListener<Event>
 */
final class ResolveLegacyCustomerListener implements IEventListener {
	public function __construct(private SectorContactService $sectors) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof ResolveLegacyCustomerEvent) {
			return;
		}
		$taxId = LegacyFields::taxId($event->taxId);
		$sector = LegacyFields::sector($event->sector);
		if ($taxId === null || $sector === null) {
			return;
		}
		$contact = $this->sectors->lookup($event->spaceId)[$taxId][$sector] ?? null;
		if ($contact !== null) {
			$event->answer((int)$contact);
		}
	}
}
