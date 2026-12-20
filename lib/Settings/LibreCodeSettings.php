<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Settings;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\SettingsContribution;

/** The screens of this app: the entry overrides and the sector contacts of public customers. */
final class LibreCodeSettings implements SettingsContribution {
	public const KEY = 'librecode';
	public const SCREENS = ['overrides', 'sector_contacts'];

	public function key(): string {
		return self::KEY;
	}

	public function capabilities(int $spaceId): array {
		return self::SCREENS;
	}
}
