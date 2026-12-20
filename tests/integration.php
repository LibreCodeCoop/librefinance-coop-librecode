<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud suite, second part: run from apps/librefinance_coop_librecode after
// tests/integration-setup.php and after enabling this app. Synthetic data only.
if (!defined('OC_CONSOLE')) {
	define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinanceCoopLibreCode\Migration\CopyFromProductionModule;
use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContexts;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionOutcome;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel as ModuleRevenueModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCP\Migration\IOutput;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_coop_librecode';
$module = 'librefinance_coop_production';
$state = json_decode((string)file_get_contents(sys_get_temp_dir() . '/lfcl-integration.json'), true, 16, JSON_THROW_ON_ERROR);
$spaceId = (int)$state['spaceId'];
$base = '/spaces/' . $spaceId;
$runs = $state['runs'];
$journals = $state['journals'];
$contacts = $state['contacts'];

// The app's model replaces the module's own, and its screens are listed.
$t->checkModule('capabilities list the app\'s settings screens', $a, $module, 'GET', $base . '/capabilities', null, 200,
	static fn (array $v): bool => ($v['models'] ?? null) === ['revenue_distribution', 'valued_entries']
		&& in_array(['key' => 'librecode', 'capabilities' => ['overrides', 'sector_contacts']], $v['settings'] ?? [], true));
$registered = \OCP\Server::get(ProviderRegistry::class)->model('revenue_distribution');
$t->record('the registered revenue model is the app\'s', $registered instanceof RevenueDistributionModel
	&& \OCP\Server::get(ProviderRegistry::class)->revenueFromApp(), 'registry');

// What enabling the app copied from the module, in the module's order.
$withoutId = static fn (array $rows): array => array_map(static function (array $r): array {
	unset($r['id']);
	return $r;
}, $rows);
$copied = $t->checkModule('overrides copied', $a, $app, 'GET', $base . '/overrides', null, 200,
	static fn (array $v): bool => $withoutId($v['overrides'] ?? []) === $withoutId($state['overrides']));
$t->checkModule('sector contacts copied', $a, $app, 'GET', $base . '/sector-contacts', null, 200,
	static fn (array $v): bool => ($v['sectorContacts'] ?? null) === $state['sectorContacts']);

// The app's model reads the same inputs and calculates the same results as the module's own.
// A script has no request: act as the workspace's manager, as the app's routes do after the gate.
\OCP\Server::get(\OCP\IUserSession::class)->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
$context = \OCP\Server::get(ProductionContexts::class)->of($spaceId);
$ours = \OCP\Server::get(RevenueDistributionModel::class);
$theirs = \OCP\Server::get(ModuleRevenueModel::class);
$inputOf = static fn (ProductionInput $i): string => json_encode([$i->revenueCompetence, $i->lines, $i->blockers,
	$i->warnings, $i->members, $i->hashHead, $i->deductions, $i->hashTail, $i->approvalDigest, $i->payload],
	JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$outcomeOf = static fn (ProductionOutcome $o): string => json_encode([$o->members, $o->memory, $o->memoryAfter,
	$o->deductionTotals, $o->lineDetails], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
foreach (array_keys($runs) as $competence) {
	$mine = $ours->assemble($context, $competence);
	$moduleInput = $theirs->assemble($context, $competence);
	$t->record('the app assembles ' . $competence . ' as the module did', $mine->blockers === []
		&& $inputOf($mine) === $inputOf($moduleInput) && $ours->kernelVersion() === $theirs->kernelVersion(), 'model');
	$t->record('the app calculates ' . $competence . ' as the module did',
		$outcomeOf($ours->calculate($context, $mine)) === $outcomeOf($theirs->calculate($context, $moduleInput)), 'model');
	$t->record('the approval digest of ' . $competence . ' is the module\'s',
		$ours->approvalDigest($context, $competence) === $theirs->approvalDigest($context, $competence)
		&& $ours->approvalDigest($context, $competence) === $mine->approvalDigest, 'model');
}
// Through the module's runs: the same inputs hash the same, so the stored runs are returned unchanged.
foreach ($runs as $competence => $run) {
	$t->checkModule('recalculating ' . $competence . ' with the app returns the module\'s run', $a, $module, 'POST',
		$base . '/competences/' . $competence . '/runs', [], 200,
		static fn (array $v): bool => ($v['run']['id'] ?? null) === $run['id'] && ($v['run']['inputHash'] ?? null) === $run['inputHash']);
}

// The module leaves these inputs to the app; it still reads its own rows.
$managed = static fn (array $v): bool => ($v['error'] ?? null) === 'librecode_managed_by_app';
$t->checkModule('the module refuses to save an override', $a, $module, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $journals['october'], 'discountPercent' => '1'], 409, $managed);
$t->checkModule('the module refuses to remove an override', $a, $module, 'DELETE',
	$base . '/overrides/' . (int)($state['overrides'][0]['id'] ?? 0), null, 409, $managed);
$t->checkModule('the module refuses to change sector contacts', $a, $module, 'PUT', $base . '/settings/sector-contacts',
	['sectorContacts' => []], 409, $managed);
$t->checkModule('the module refuses to remove a sector contact', $a, $module, 'DELETE',
	$base . '/settings/sector-contacts?taxId=' . $state['publicTax'] . '&sector=' . rawurlencode('synthetic north'), null, 409, $managed);
$t->checkModule('the module still lists its sector contacts', $a, $module, 'GET', $base . '/settings/sector-contacts', null, 200,
	static fn (array $v): bool => ($v['sectorContacts'] ?? null) === $state['sectorContacts']);
$t->checkModule('the module still lists its overrides', $a, $module, 'GET', $base . '/overrides', null, 200,
	static fn (array $v): bool => count($v['overrides'] ?? []) === 4);

// The app's own routes, read by the module's runs.
$t->checkModule('an override of an entry the approved June run read is refused', $a, $app, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $journals['receipt'], 'discountPercent' => '5'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->checkModule('an override naming an unknown customer is refused', $a, $app, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $journals['october'], 'customerContactId' => 99999999], 404);
$t->checkModule('an unknown treatment is refused', $a, $app, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $journals['october'], 'treatment' => 'unknown'], 422);
$october = ['entityKind' => 'event', 'entityKey' => 'journal:' . $journals['october'], 'customerContactId' => $contacts['cA']];
$t->checkModule('change the discount of the October receipt', $a, $app, 'PUT', $base . '/overrides',
	$october + ['discountPercent' => '5'], 200, static fn (array $v): bool => ($v['discountPercent'] ?? null) === '5');
$changed = $t->checkModule('the module calculates September with the app\'s override', $a, $module, 'POST',
	$base . '/competences/2026-09/runs', [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'calculated' && ($v['run']['inputHash'] ?? null) !== $runs['2026-09']['inputHash']);
$t->checkModule('restore the discount of the October receipt', $a, $app, 'PUT', $base . '/overrides',
	$october + ['discountPercent' => '10'], 200);
$restored = $t->checkModule('with the module\'s inputs again September hashes as the module\'s run', $a, $module, 'POST',
	$base . '/competences/2026-09/runs', [], 201,
	static fn (array $v): bool => ($v['run']['inputHash'] ?? null) === $runs['2026-09']['inputHash']
		&& ($v['run']['id'] ?? 0) > ($changed['run']['id'] ?? 0));
$t->checkModule('approve September with the app\'s approval digest', $a, $module, 'POST',
	$base . '/runs/' . (int)($restored['run']['id'] ?? 0) . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('an override of an entry the approved September run read is refused', $a, $app, 'PUT', $base . '/overrides',
	$october + ['discountPercent' => '7'], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$open = $t->checkModule('an override of an entry no approved run read', $a, $app, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:99999998', 'competence' => '2026-12'], 200);
$t->checkModule('remove it', $a, $app, 'DELETE', $base . '/overrides/' . (int)($open['id'] ?? 0), null, 200);
$t->checkModule('a removed override is gone', $a, $app, 'DELETE', $base . '/overrides/' . (int)($open['id'] ?? 0), null, 404);

$north = ['taxId' => $state['publicTax'], 'sector' => 'synthetic north', 'contactId' => $contacts['north']];
$t->checkModule('map another sector', $a, $app, 'PUT', $base . '/sector-contacts',
	['sectorContacts' => [$north, ['taxId' => $state['publicTaxInput'], 'sector' => ' Synthetic SOUTH ', 'contactId' => $contacts['cA']]]],
	200, static fn (array $v): bool => array_column($v['sectorContacts'] ?? [], 'sector') === ['synthetic north', 'synthetic south']);
$t->checkModule('a sector given twice is refused', $a, $app, 'PUT', $base . '/sector-contacts',
	['sectorContacts' => [$north, $north]], 422, static fn (array $v): bool => ($v['error'] ?? null) === 'duplicate_sector_contact');
$t->checkModule('remove the other sector', $a, $app, 'DELETE',
	$base . '/sector-contacts?taxId=' . $state['publicTax'] . '&sector=' . rawurlencode('synthetic south'), null, 200);
$t->checkModule('the sector contacts are the module\'s again', $a, $app, 'GET', $base . '/sector-contacts', null, 200,
	static fn (array $v): bool => array_map(static fn (array $r): array => [$r['taxId'], $r['sector'], $r['contactId']],
		$v['sectorContacts'] ?? []) === [[$north['taxId'], $north['sector'], $north['contactId']]]);

// Running the copy again changes nothing: it ran once, at the installation.
$output = new class implements IOutput {
	public function debug(string $message): void {
	}

	public function info($message): void {
	}

	public function warning($message): void {
	}

	public function startProgress($max = 0): void {
	}

	public function advance($step = 1, $description = ''): void {
	}

	public function finishProgress(): void {
	}
};
$t->checkModule('the app\'s overrides before copying again', $a, $app, 'DELETE',
	$base . '/overrides/' . (int)($copied['overrides'][1]['id'] ?? 0), null, 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
\OCP\Server::get(CopyFromProductionModule::class)->run($output);
$t->checkModule('copying again keeps the app\'s overrides', $a, $app, 'GET', $base . '/overrides', null, 200,
	static fn (array $v): bool => array_column($v['overrides'] ?? [], 'id') === array_column($copied['overrides'] ?? [], 'id')
		&& (array_column($v['overrides'] ?? [], 'discountPercent', 'entityKey')['journal:' . $journals['october']] ?? null) === '10');

// Access: the module's gate (manager role, module enabled, workspace member).
$t->checkModule('unknown workspace', $a, $app, 'GET', '/spaces/99999999/overrides', null, 404);
$t->checkModule('non-member cannot see the overrides', $b, $app, 'GET', $base . '/overrides', null, 404);
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot read the overrides', $b, $app, 'GET', $base . '/overrides', null, 403);
$t->checkModule('viewer cannot read the sector contacts', $b, $app, 'GET', $base . '/sector-contacts', null, 403);
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('operator cannot save an override', $b, $app, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:99999997'], 403);
$t->checkModule('operator cannot remove an override', $b, $app, 'DELETE', $base . '/overrides/1', null, 403);
$t->checkModule('operator cannot map sectors', $b, $app, 'PUT', $base . '/sector-contacts', ['sectorContacts' => [$north]], 403);
$t->checkModule('operator cannot remove a sector', $b, $app, 'DELETE',
	$base . '/sector-contacts?taxId=' . $north['taxId'] . '&sector=north', null, 403);
$t->check('disable cooperative production', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => false], 200);
$t->checkModule('disabled module denies the overrides', $a, $app, 'GET', $base . '/overrides', null, 403);
$t->checkModule('disabled module denies the sector contacts', $a, $app, 'PUT', $base . '/sector-contacts',
	['sectorContacts' => [$north]], 403);
$t->check('reactivate cooperative production', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
$t->checkModule('reactivated module allows the overrides', $a, $app, 'GET', $base . '/overrides', null, 200);
$t->finish();
