<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud suite, first part: run from apps/librefinance_coop_librecode with LibreFinance and
// the cooperative production module 0.8 installed and THIS APP NOT YET ENABLED. The module calculates
// revenue distribution runs with its own model, overrides and sector contacts (as before this app
// existed); after upgrading the module to 0.9 and enabling the app, tests/integration.php checks that
// the app's model keeps their hashes and results.
// Synthetic data only.
if (!defined('OC_CONSOLE')) {
	define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$module = 'librefinance_coop_production';
$tag = bin2hex(random_bytes(4));
$checkDigits = static function (string $body): string {
	for ($round = 0; $round < 2; $round++) {
		$sum = 0;
		$length = strlen($body);
		for ($i = 0; $i < $length; $i++) {
			$weight = $length < 11 ? $length + 1 - $i : (($length - 1 - $i) % 8) + 2;
			$sum += (ord($body[$i]) - 48) * $weight;
		}
		$rest = $sum % 11;
		$body .= (string)($rest < 2 ? 0 : 11 - $rest);
	}
	return $body;
};
$seed = (string)random_int(10000000, 99999999);
$cpf = $checkDigits('9' . $seed);
$cnpj = $checkDigits($seed . '0001');
$publicTax = $checkDigits($seed . '0002');
$publicTaxInput = substr($publicTax, 0, 2) . '.' . substr($publicTax, 2, 3) . '.' . substr($publicTax, 5, 3) . '/'
	. substr($publicTax, 8, 4) . '-' . substr($publicTax, 12);

$space = $t->check('create synthetic cooperative workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic LibreCode model ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$t->check('enable cooperative production', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
$t->checkModule('without the app the module offers its own revenue model and none of its screens', $a, $module, 'GET',
	$base . '/capabilities', null, 200,
	static fn (array $v): bool => ($v['models'] ?? null) === ['revenue_distribution', 'valued_entries'] && !in_array('librecode', array_column($v['settings'] ?? [], 'key'), true));

$contact = static fn (string $name, string $kind) => (int)($t->check('create synthetic ' . $name . ' contact', $a, 'POST',
	$base . '/contacts', ['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => $kind], 201)['id'] ?? 0);
$internal = $contact('cooperative', 'customer');
$cA = $contact('customer A', 'customer');
$north = $contact('north sector customer', 'customer');
$person = $contact('member', 'vendor');
$company = $contact('member company', 'vendor');
$chart = [];
foreach ($t->check('read synthetic chart of accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'] ?? [] as $acc) {
	$chart[(string)$acc['code']] = (int)$acc['id'];
}
$category = static fn (string $code, string $kind, string $account) => (int)($t->check('create synthetic category ' . $code,
	$a, 'POST', $base . '/categories', ['code' => 'LFCL' . $code . strtoupper($tag), 'name' => 'Synthetic ' . $code . ' ' . $tag,
		'kind' => $kind, 'color' => '#336699', 'accountId' => $chart[$account]], 201)['id'] ?? 0);
$income = $category('I', 'income', '4000');
$intExp = $category('D', 'expense', '5000');
$custCost = $category('C', 'expense', '5000');
$capital = $category('K', 'income', '4000');
$settings = ['referencePercent' => '30', 'capMultiplier' => '2.5', 'hoursPerDay' => 6, 'frraDivisor' => 12,
	'allowancePercent' => '20', 'internalContactIds' => [$internal], 'productionCategoryIds' => [$income], 'paymentDay' => 10,
	'customerCostCategoryIds' => [$custCost], 'internalExpenseCategoryIds' => [$intExp], 'surplusCategoryIds' => [],
	'capitalCategoryIds' => [$capital]];
$t->checkModule('save the production settings', $a, $module, 'PUT', $base . '/settings', $settings, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true);
$memberId = (int)($t->checkModule('register a CPF member', $a, $module, 'POST', $base . '/members',
	['contactId' => $person, 'taxId' => $cpf, 'weight' => '1.25', 'contractedHours' => 160, 'activeFrom' => '2026-01',
		'dependents' => 1, 'capitalDeductionMinor' => 5000], 201)['member']['id'] ?? 0);
$cnpjMemberId = (int)($t->checkModule('register a CNPJ member', $a, $module, 'POST', $base . '/members',
	['contactId' => $company, 'taxId' => $cnpj, 'weight' => '1', 'contractedHours' => 120, 'activeFrom' => '2026-01',
		'dependents' => 0], 201)['member']['id'] ?? 0);

$fields = [];
foreach (['customer_cnpj', 'sector'] as $key) {
	$fields[$key] = (string)(int)($t->check('core journal custom field ' . $key, $a, 'POST', $base . '/custom-fields/journal',
		['key' => $key, 'label' => 'Synthetic ' . $key, 'type' => 'text'], 201)['id'] ?? 0);
}
$journal = static function (string $label, string $date, int $debit, int $credit, int $minor, int $category,
	array $custom = []) use ($t, $a, $base, $tag): int {
	return (int)($t->check('post synthetic journal ' . $label, $a, 'POST', $base . '/journals', ['debitId' => $debit,
		'creditId' => $credit, 'amountMinor' => $minor, 'date' => $date, 'memo' => 'Synthetic ' . $label,
		'externalKey' => 'lfcl:' . str_replace(' ', '-', $label) . ':' . $tag, 'categoryId' => $category]
		+ ($custom === [] ? [] : ['customFields' => $custom]), 201)['id'] ?? 0);
};
$hours = $base . '/hours';

// June 2026, paid in July: overrides name the customers, a sector contact the customer of a public receipt.
$t->checkModule('hours of June', $a, $module, 'POST', $hours . '/2026-06/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$memberId,$cA,2026-06,360000\n"
		. "$cnpjMemberId,$north,2026-06,180000\n$memberId,$internal,2026-06,36000\n"], 201);
$receipt = $journal('receipt of customer A', '2026-07-10', $chart['1000'], $chart['4000'], 2000000, $income);
$sector = $journal('receipt of the north sector', '2026-07-11', $chart['1000'], $chart['4000'], 800000, $income,
	[$fields['customer_cnpj'] => $publicTaxInput, $fields['sector'] => 'Synthetic North']);
$journal('capital', '2026-07-12', $chart['1000'], $chart['4000'], 300000, $capital);
$journal('internal expense', '2026-07-13', $chart['5000'], $chart['1000'], 300000, $intExp);
$cost = $journal('customer cost', '2026-07-14', $chart['5000'], $chart['1000'], 50000, $custCost);
$t->checkModule('module override: customer of the receipt', $a, $module, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $receipt, 'customerContactId' => $cA, 'discountPercent' => '2.5'], 200);
$t->checkModule('module override: customer of the cost', $a, $module, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $cost, 'customerContactId' => $cA], 200);
$t->checkModule('module sector contact of the public customer', $a, $module, 'PUT', $base . '/settings/sector-contacts',
	['sectorContacts' => [['taxId' => $publicTaxInput, 'sector' => 'Synthetic North', 'contactId' => $north]]], 200);
$june = $t->checkModule('the module calculates June', $a, $module, 'POST', $base . '/competences/2026-06/runs', [], 201,
	static function (array $v) use ($sector, $north): bool {
		$line = array_values(array_filter($v['lines'] ?? [], static fn (array $l): bool => $l['key'] === 'journal:' . $sector))[0] ?? [];
		return ($v['run']['status'] ?? null) === 'calculated' && count($v['members'] ?? []) === 2
			&& ($line['contactId'] ?? null) === $north;
	});
$t->checkModule('approve June', $a, $module, 'POST', '/spaces/' . (int)$space['id'] . '/runs/' . (int)($june['run']['id'] ?? 0)
	. '/approve', [], 200, static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');

// September 2026, paid in October: an override with a discount, another naming the customer, a calculated run left open.
$t->checkModule('hours of September', $a, $module, 'POST', $hours . '/2026-09/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$memberId,$cA,2026-09,288000\n"
		. "$cnpjMemberId,$cA,2026-09,144000\n$cnpjMemberId,$north,2026-09,72000\n$memberId,$internal,2026-09,36000\n"], 201);
$october = $journal('october receipt of customer A', '2026-10-09', $chart['1000'], $chart['4000'], 1500000, $income);
$octoberNorth = $journal('october receipt of the north customer', '2026-10-10', $chart['1000'], $chart['4000'], 900000, $income);
$t->checkModule('module override: customer of the second October receipt', $a, $module, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $octoberNorth, 'customerContactId' => $north], 200);
$journal('october internal expense', '2026-10-13', $chart['5000'], $chart['1000'], 200000, $intExp);
$t->checkModule('module override: customer and discount of the October receipt', $a, $module, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $october, 'customerContactId' => $cA, 'discountPercent' => '10'], 200);
$september = $t->checkModule('the module calculates September', $a, $module, 'POST', $base . '/competences/2026-09/runs', [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'calculated' && count($v['members'] ?? []) === 2);

$overrides = $t->checkModule('module overrides', $a, $module, 'GET', $base . '/overrides', null, 200,
	static fn (array $v): bool => count($v['overrides'] ?? []) === 4);
$sectorContacts = $t->checkModule('module sector contacts', $a, $module, 'GET', $base . '/settings/sector-contacts', null, 200,
	static fn (array $v): bool => count($v['sectorContacts'] ?? []) === 1);
$runOf = static fn (array $run): array => ['id' => (int)($run['run']['id'] ?? 0), 'inputHash' => (string)($run['run']['inputHash'] ?? '')];
file_put_contents(sys_get_temp_dir() . '/lfcl-integration.json', json_encode([
	'spaceId' => (int)$space['id'], 'memberId' => $memberId, 'tag' => $tag,
	'contacts' => ['internal' => $internal, 'cA' => $cA, 'north' => $north],
	'journals' => ['receipt' => $receipt, 'sector' => $sector, 'cost' => $cost, 'october' => $october],
	'publicTax' => $publicTax, 'publicTaxInput' => $publicTaxInput,
	'runs' => ['2026-06' => $runOf($june), '2026-09' => $runOf($september)],
	'overrides' => $overrides['overrides'] ?? [], 'sectorContacts' => $sectorContacts['sectorContacts'] ?? [],
], JSON_THROW_ON_ERROR));
$t->finish();
