<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Domain\Production;

use OCA\LibreFinanceCoopLibreCode\Domain\Production\InputClassifier;
use OCA\LibreFinanceCoopLibreCode\Domain\Production\LegacyFields;
use OCA\LibreFinanceCoopLibreCode\Model\RevenueDistributionModel;
use OCA\LibreFinanceCoopLibreCode\Tests\Unit\Domain\Production\InputClassifierTest as C;
use PHPUnit\Framework\TestCase;

/**
 * The native attributed customer of documents, their lines and cash events
 * (a core with attributedCustomerId): the split of a document whose lines name
 * different customers, its rounding, and the documents that keep counting as
 * before. Synthetic documents and contacts only.
 */
final class LineAttributionTest extends TestCase {
	/**
	 * @param array<string, mixed> $document C::document()
	 * @param list<array{0: int, 1: ?int}> $lines totalMinor and attributedCustomerId of each line
	 * @return array<string, mixed>
	 */
	private static function attributed(array $document, ?int $contact, array $lines): array {
		$document['attributedCustomerId'] = $contact;
		$document['lines'] = [];
		foreach ($lines as $i => [$total, $lineContact]) {
			$document['lines'][] = ['lineNo' => $i + 1, 'description' => 'Synthetic', 'quantity' => 1,
				'unitPriceMinor' => $total, 'baseMinor' => $total, 'taxMinor' => 0, 'withheldMinor' => 0,
				'totalMinor' => $total, 'taxRuleId' => null, 'attributedCustomerId' => $lineContact, 'taxComponents' => []];
		}
		return $document;
	}

	/**
	 * Classified as the model does: the merged overrides with the native attributed customers.
	 *
	 * @param list<array<string, mixed>> $events
	 * @param list<array<string, mixed>> $documents
	 * @param list<array<string, mixed>> $due
	 * @param array<string, array<string, mixed>> $explicit
	 * @return array<string, mixed>
	 */
	private static function classify(array $events, array $documents, array $due = [], array $explicit = [],
		array $extra = []): array {
		$byId = array_column([...$documents, ...$due], null, 'id');
		$overrides = LegacyFields::merge($explicit, [], [], [], [], RevenueDistributionModel::attributedCustomers($events, $byId));
		foreach ($extra as $key => $values) {
			$overrides[$key] = $values + ($overrides[$key] ?? ['competence' => null, 'discountPercent' => null,
				'treatment' => null, 'customerContactId' => null]);
		}
		return (new InputClassifier())->classify(C::MONTH, $events, array_column($documents, null, 'id'), $due,
			C::categories(), C::roots(), $overrides, []);
	}

	/** @param array<string, mixed> $result @return array<string, string> customer → cost, to the cent */
	private static function costs(array $result): array {
		return array_map(static fn (string $v): string => bcadd($v, '0', 2), $result['customerCosts']);
	}

	/** @param array<string, mixed> $result @return array<string, array<string, mixed>> */
	private static function lines(array $result): array {
		return array_column($result['lines'], null, 'key');
	}

	public function testInvoicePaymentsAreSharedByTheLinesCustomers(): void {
		// Invoice 1 (100.00, contact 300) has line 2 (40.00) attributed to 401; 33.33 received in April:
		// 60 % is 19.998 (19.99) and 40 % 13.332 (13.33); the cent left goes to the largest share.
		$doc = self::attributed(C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 0, 'partially_paid', 3333),
			null, [[6000, null], [4000, 401]]);
		$result = self::classify([C::event('alloc:1', '2026-04-05', 'in', 3333, 1)], [$doc]);
		self::assertSame([], $result['blockers']);
		self::assertSame([
			['key' => 'document:1#300', 'customer' => '300', 'amount' => '20.00', 'gross' => '20.00000000000000000000',
				'general' => false, 'taxTotal' => '0.00000000000000000000'],
			['key' => 'document:1#401', 'customer' => '401', 'amount' => '13.33', 'gross' => '13.33000000000000000000',
				'general' => false, 'taxTotal' => '0.00000000000000000000'],
		], $result['receipts']);
		$lines = self::lines($result);
		self::assertSame(['document:1', 'document:1'], [$lines['document:1#300']['identity'], $lines['document:1#401']['identity']]);
		self::assertSame([10000, 10000], [$lines['document:1#300']['faceCents'], $lines['document:1#401']['faceCents']]);
		self::assertSame(['alloc:1'], $lines['document:1#401']['eventKeys']);
		self::assertSame(['attribution' => ['documentLines' => [2], 'linesMinor' => 4000, 'documentLinesMinor' => 10000]],
			$lines['document:1#401']['detail']);
		self::assertSame([['entity' => 'document:1', 'field' => 'customerContactId', 'source' => 'attributed_line',
			'value' => 401]], $lines['document:1#401']['adjustments']);
		// The part of the document's own customer lists nothing it did not have.
		self::assertArrayNotHasKey('adjustments', $lines['document:1#300']);
	}

	public function testBillPaymentsChargeEachCustomerItsShare(): void {
		// Bill 2 is attributed to 500, its line 2 to 501, equal lines; 10.01 paid in April: 5.005 each,
		// the cent left to the first of the largest shares (line order).
		$bill = self::attributed(C::document(2, 'bill', C::COSTS, '2026-04-20', 9000, 0, 'partially_paid', 1001, 0, 900),
			500, [[4500, null], [4500, 501]]);
		$result = self::classify([C::event('alloc:2', '2026-04-06', 'out', 1001, 2)], [$bill]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['500' => '5.01', '501' => '5.00'], self::costs($result));
		$lines = self::lines($result);
		self::assertSame(['customer_cost', 'customer_cost'], [$lines['document:2#500']['kind'], $lines['document:2#501']['kind']]);
		self::assertSame([501, 500], [$lines['document:2#500']['amountCents'], $lines['document:2#501']['amountCents']]);
		// The document's part shows the document's attribution, the other part its lines'.
		self::assertSame([['entity' => 'document:2', 'field' => 'customerContactId', 'source' => 'attributed_customer',
			'value' => 500]], $lines['document:2#500']['adjustments']);
		self::assertSame('attributed_line', $lines['document:2#501']['adjustments'][0]['source']);
	}

	public function testABillByItsCompetenceIsSplitAndAPartWithoutCustomerBlocks(): void {
		// Bill 3, never paid, counts by its competence: line 1 inherits a document without any customer.
		$bill = self::attributed(C::document(3, 'bill', C::COSTS, '2026-04-20', 10000, 0, 'issued', 0, 0, 900),
			null, [[3000, null], [7000, 501]]);
		$result = self::classify([], [], [$bill]);
		self::assertSame([['code' => 'customer_cost_without_customer', 'reference' => 'document-due:3#none']], $result['blockers']);
		self::assertSame(['501' => '70.00'], self::costs($result));
		// Every line naming its customer: nothing left for the document's customer.
		$bill = self::attributed($bill, null, [[3000, 502], [7000, 501]]);
		$result = self::classify([], [], [$bill]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['501' => '70.00', '502' => '30.00'], self::costs($result));
		// Parts in line order of their customers.
		self::assertSame(['document-due:3#502', 'document-due:3#501'], array_keys(self::lines($result)));
	}

	public function testAnExplicitDocumentCustomerIsNeverSplit(): void {
		$bill = self::attributed(C::document(2, 'bill', C::COSTS, '2026-04-20', 9000, 0, 'issued', 0, 0, 900),
			500, [[4500, null], [4500, 501]]);
		$result = self::classify([], [], [$bill], ['document:2' => ['competence' => null, 'discountPercent' => null,
			'treatment' => null, 'customerContactId' => 777]]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['777' => '90.00'], self::costs($result));
		self::assertSame(['document-due:2'], array_keys(self::lines($result)));
		self::assertSame('override', $result['lines'][0]['adjustments'][0]['source']);
	}

	public function testDocumentsWithoutLineAttributionsCountAsBefore(): void {
		$invoice = C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 0, 'paid', 10000);
		$invoice['lines'] = [['lineNo' => 1, 'totalMinor' => 6000], ['lineNo' => 2, 'totalMinor' => 4000]];
		$bill = C::document(2, 'bill', C::COSTS, '2026-04-20', 9000, 0, 'issued', 0, 0, 900);
		$events = [C::event('alloc:1', '2026-04-05', 'in', 10000, 1)];
		$extra = ['document:2' => ['customerContactId' => C::CUSTOMER, 'sources' => ['customerContactId' => 'custom_field']]];
		$before = self::classify($events, [$invoice], [$bill], [], $extra);
		self::assertSame([], $before['blockers']);
		// A core with the attribution, but none set: the very same result.
		$native = static fn (array $d): array => ['attributedCustomerId' => null,
			'lines' => array_map(static fn (array $l): array => $l + ['attributedCustomerId' => null], $d['lines'])] + $d;
		self::assertSame($before, self::classify($events, [$native($invoice)], [$native($bill)], [], $extra));
		// Lines naming the document's own customer are no split either.
		$same = self::attributed($invoice, 300, [[6000, 300], [4000, null]]);
		self::assertSame(['document:1'], array_keys(self::lines(self::classify($events, [$same]))));
	}

	public function testEveryLineNamingOneCustomerMakesItTheDocumentsCustomer(): void {
		$invoice = self::attributed(C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 0, 'paid', 10000),
			null, [[6000, 401], [4000, 401]]);
		$result = self::classify([C::event('alloc:1', '2026-04-05', 'in', 10000, 1)], [$invoice]);
		self::assertSame(['document:1'], array_keys(self::lines($result)));
		self::assertSame('401', $result['receipts'][0]['customer']);
		self::assertSame([['entity' => 'document:1', 'field' => 'customerContactId', 'source' => 'attributed_customer',
			'value' => 401]], $result['lines'][0]['adjustments']);
	}

	public function testLinesThatCannotBeSharedBlock(): void {
		// A credit line as large as the charge: no proportion to share the money by.
		$bill = self::attributed(C::document(4, 'bill', C::COSTS, '2026-04-20', 5000, 0, 'issued', 0, 0, 900),
			500, [[5000, null], [-5000, 501]]);
		$result = self::classify([], [], [$bill]);
		self::assertSame([['code' => 'line_attribution_unsplittable', 'reference' => 'document:4']], $result['blockers']);
		self::assertSame(['500' => '50.00'], self::costs($result));
	}

	public function testALegacyCustomerIssueOnlyBlocksWhenTheDocumentsCustomerIsNeeded(): void {
		$issue = ['code' => 'customer_cnpj_unknown', 'reference' => 'invoice:1|customer_cnpj'];
		$invoice = self::attributed(C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 0, 'paid', 10000),
			null, [[5000, 401], [5000, 402]]);
		$events = [C::event('alloc:1', '2026-04-05', 'in', 3333, 1)];
		$result = self::classify($events, [$invoice], [], [], ['document:1' => ['customerIssue' => $issue]]);
		self::assertSame([], $result['blockers']);
		// Equal shares of 33.33: the cent left goes to the first line's customer.
		self::assertSame([['401', '16.67'], ['402', '16.66']], array_map(static fn (array $r): array => [$r['customer'],
			$r['amount']], $result['receipts']));
		$partly = self::attributed($invoice, null, [[5000, 401], [5000, null]]);
		$result = self::classify($events, [$partly], [], [], ['document:1' => ['customerIssue' => $issue]]);
		self::assertSame([$issue], $result['blockers']);
	}

	public function testALineOfNoValueMakesNoPart(): void {
		// Invoice 1 has no customer of its own; its only line of value names 401, a line of 0.00 inherits.
		$invoice = self::attributed(C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 0, 'paid', 10000,
			0, null), null, [[10000, 401], [0, null]]);
		$issue = ['code' => 'customer_cnpj_unknown', 'reference' => 'invoice:1|customer_cnpj'];
		$result = self::classify([C::event('alloc:1', '2026-04-05', 'in', 10000, 1)], [$invoice], [], [],
			['document:1' => ['customerIssue' => $issue]]);
		self::assertSame([], $result['blockers']);
		// One customer left: the document counts unsplit, for it.
		self::assertSame(['document:1'], array_keys(self::lines($result)));
		self::assertSame([['key' => 'document:1', 'customer' => '401', 'amount' => '100.00',
			'gross' => '100.00000000000000000000', 'general' => false, 'taxTotal' => '0.00000000000000000000']],
			$result['receipts']);
		self::assertArrayNotHasKey('detail', $result['lines'][0]);
		self::assertSame([['entity' => 'document:1', 'field' => 'customerContactId', 'source' => 'attributed_line',
			'value' => 401]], $result['lines'][0]['adjustments']);

		// A bill by its competence: no customer_cost_without_customer for the line of no value.
		$bill = self::attributed(C::document(3, 'bill', C::COSTS, '2026-04-20', 7000, 0, 'issued', 0, 0, 900),
			null, [[0, null], [7000, 501]]);
		$result = self::classify([], [], [$bill]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['501' => '70.00'], self::costs($result));
		self::assertSame(['document-due:3'], array_keys(self::lines($result)));

		// A share below the cent is no part either: 0.01 between equal lines goes to the first.
		$bill = self::attributed(C::document(2, 'bill', C::COSTS, '2026-04-20', 9000, 0, 'partially_paid', 1, 0, 900),
			null, [[4500, 501], [4500, null]]);
		$result = self::classify([C::event('alloc:2', '2026-04-06', 'out', 1, 2)], [$bill]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['501' => '0.01'], self::costs($result));
		self::assertSame(['document:2'], array_keys(self::lines($result)));
	}

	public function testSharesAddUpToTheUnsplitGrossAndTaxes(): void {
		// Subtotal 100.00, 7.77 withheld (total 92.23); 33.33 received, split in three.
		$invoice = self::attributed(C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 777, 'partially_paid',
			3333), null, [[3000, null], [3000, 401], [3223, 402]]);
		$result = self::classify([C::event('alloc:1', '2026-04-05', 'in', 3333, 1)], [$invoice]);
		self::assertSame([], $result['blockers']);
		self::assertCount(3, $result['receipts']);
		$sum = static fn (string $field): string => array_reduce($result['receipts'],
			static fn (string $carry, array $r): string => bcadd($carry, $r[$field], 20), '0');
		self::assertSame('33.33000000000000000000', $sum('amount'));
		self::assertSame(bcdiv(bcmul('10000', '3333', 20), '922300', 20), $sum('gross'));
		self::assertSame(bcdiv(bcmul('777', '3333', 20), '922300', 20), $sum('taxTotal'));
		// The largest share (402) takes what the divisions leave; the others are their own proration.
		$byCustomer = array_column($result['receipts'], null, 'customer');
		self::assertSame(bcdiv(bcmul('10000', '1084', 20), '922300', 20), $byCustomer['300']['gross']);
		self::assertSame(bcdiv(bcmul('777', '1084', 20), '922300', 20), $byCustomer['401']['taxTotal']);
		self::assertSame('11.65', $byCustomer['402']['amount']);
	}

	public function testAPaymentTakesItsMovementsCustomerWhenTheDocumentHasNone(): void {
		// Invoice 1 (contact 300) has no attribution; its April payments: alloc:1 attributed to 401, alloc:2 not.
		$invoice = self::attributed(C::document(1, 'invoice', C::SERVICES, '2026-04-30', 10000, 0, 'partially_paid',
			5000), null, [[10000, null]]);
		$events = [C::event('alloc:1', '2026-04-05', 'in', 3000, 1) + ['attributedCustomerId' => 401],
			C::event('alloc:2', '2026-04-06', 'in', 2000, 1) + ['attributedCustomerId' => null]];
		$result = self::classify($events, [$invoice]);
		self::assertSame([], $result['blockers']);
		self::assertSame([['document:1#300', '300', '20.00'], ['document:1#401', '401', '30.00']],
			array_map(static fn (array $r): array => [$r['key'], $r['customer'], $r['amount']], $result['receipts']));
		$lines = self::lines($result);
		self::assertSame(['document:1', 'document:1'], [$lines['document:1#300']['identity'],
			$lines['document:1#401']['identity']]);
		self::assertSame(['alloc:1'], $lines['document:1#401']['eventKeys']);
		self::assertSame([['entity' => 'event:alloc:1', 'field' => 'customerContactId', 'source' => 'attributed_customer',
			'value' => 401]], $lines['document:1#401']['adjustments']);
		self::assertArrayNotHasKey('adjustments', $lines['document:1#300']);

		// Every payment of the month attributed to 401: one line, the document's key.
		$result = self::classify([$events[0]], [$invoice]);
		self::assertSame([['document:1', '401']], array_map(static fn (array $r): array => [$r['key'], $r['customer']],
			$result['receipts']));

		// An explicit customer of the document wins.
		$result = self::classify([$events[0]], [$invoice], [], ['document:1' => ['competence' => null,
			'discountPercent' => null, 'treatment' => null, 'customerContactId' => 777]]);
		self::assertSame(['777'], array_column($result['receipts'], 'customer'));

		// The document's own attribution wins, whole or by lines.
		$attributed = self::attributed($invoice, 500, [[10000, null]]);
		$result = self::classify([$events[0]], [$attributed]);
		self::assertSame(['500'], array_column($result['receipts'], 'customer'));
		$byLines = self::attributed($invoice, null, [[5000, 402], [5000, 403]]);
		$result = self::classify([$events[0]], [$byLines]);
		self::assertSame(['402', '403'], array_column($result['receipts'], 'customer'));

		// A bill without any customer: its payment's movement names the customer of the cost.
		$bill = self::attributed(C::document(2, 'bill', C::COSTS, '2026-04-20', 9000, 0, 'partially_paid', 1000, 0, 900),
			null, [[9000, null]]);
		$result = self::classify([C::event('alloc:2', '2026-04-06', 'out', 1000, 2) + ['attributedCustomerId' => 501]],
			[$bill]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['501' => '10.00'], self::costs($result));
		self::assertSame(['document:2'], array_keys(self::lines($result)));
	}

	public function testAttributedCustomersOfTheModel(): void {
		$doc = static fn (int $id, ?int $contact, array $lines): array => ['id' => $id, 'attributedCustomerId' => $contact,
			'lines' => array_map(static fn (?int $c): array => ['attributedCustomerId' => $c], $lines)];
		$event = static fn (string $key, ?int $document, ?int $contact): array => ['eventKey' => $key,
			'documentId' => $document, 'attributedCustomerId' => $contact];
		$documents = [1 => $doc(1, 401, [null, 402]), 2 => $doc(2, null, [403, 403]), 3 => $doc(3, null, [403, 404]),
			4 => $doc(4, null, [null, 405]), 5 => ['id' => 5, 'lines' => []]];
		$events = [$event('alloc:1', 1, 401), $event('alloc:2', 2, null), $event('alloc:3', 3, 406),
			$event('journal:7', null, 407), $event('journal:8', null, null), ['eventKey' => 'journal:9', 'documentId' => null]];
		self::assertSame(['document:1' => 401, 'document:2' => 403, 'event:alloc:1' => 401, 'event:alloc:2' => 403,
			'event:alloc:3' => 406, 'event:journal:7' => 407], RevenueDistributionModel::attributedCustomers($events, $documents));
	}
}
