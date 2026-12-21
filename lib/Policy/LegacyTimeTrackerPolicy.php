<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Policy;

use Closure;
use OCA\LibreFinanceCoopLibreCode\Domain\Hours\LegacyHoursRules;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerPolicy;

/**
 * The legacy LibreCode rules for the entries of a time tracker
 * ({@see LegacyHoursRules}): entries of the workspace's internal contacts
 * always count; entries of other contacts count only on projects with a time
 * budget that are active in the month; with $contracted, each external
 * contact is contracted the greatest of the month's worked time on its first
 * project, that project's budget and its customer's budget. Registered on the
 * module's RegisterProductionProvidersEvent, applied by its TimeTrackerRules
 * to the entries of the Kimai connector (or any time tracker connector).
 */
final class LegacyTimeTrackerPolicy implements TimeTrackerPolicy {
	public const ID = 'librecode';

	public function id(): string {
		return self::ID;
	}

	public function apply(int $spaceId, string $competence, array $entries, Closure $project, Closure $customer,
		bool $contracted, array $internal): array {
		$rows = array_map(static fn (array $e): array => $e + ['kimaiCustomerId' => $e['customerId']], $entries);
		$projects = [];
		foreach ($rows as $e) {
			if (!isset($internal[$e['contactId']]) && !isset($projects[$e['projectId']])) {
				$projects[$e['projectId']] = $project($e['projectId']);
			}
		}
		$countable = LegacyHoursRules::countable($rows, $internal, $projects, $competence);
		$contracts = null;
		if ($contracted) {
			$projectBudgets = array_map(static fn (array $p): int => LegacyHoursRules::budget($p['timeBudget'] ?? null), $projects);
			$customerBudgets = [];
			foreach ($countable['entries'] as $e) {
				if (!isset($internal[$e['contactId']]) && !isset($customerBudgets[$e['kimaiCustomerId']])) {
					$customerBudgets[$e['kimaiCustomerId']] = LegacyHoursRules::budget(
						$customer($e['kimaiCustomerId'])['timeBudget'] ?? null);
				}
			}
			$contracts = array_filter(LegacyHoursRules::contracts($countable['entries'], $internal, $projectBudgets,
				$customerBudgets), static fn (int $seconds): bool => $seconds > 0);
		}
		$kept = array_map(static function (array $e): array {
			unset($e['kimaiCustomerId']);
			return $e;
		}, $countable['entries']);
		return ['entries' => $kept, 'dropped' => $countable['dropped'], 'contracts' => $contracts];
	}
}
