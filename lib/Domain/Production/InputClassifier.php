<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Domain\Production;

use DateTimeImmutable;
use OCA\LibreFinanceCoopLibreCode\Domain\Calculation\Decimal;

/**
 * Pure classification of the realized money of one revenue month, read from
 * the LibreFinance core (FinanceApi::cashEvents / documents / categoryTree),
 * into the kernel inputs: customer receipts and general income, customer cost
 * pools, internal expenses and surplus invoices. Reproduces the selection of
 * the legacy `Movimentacao::loadMovimentacao` (see docs/CALCULATION.md,
 * "Inputs from LibreFinance"): payments count in their own competence (an
 * event override, which for a document payment includes the competence
 * inherited from the document's custom field), else, for a document
 * payment, the document's competence, else the booking month (eventMonth), a
 * document's payments of the month are grouped, a paid document without any
 * payment and an expense document without any payment count by the
 * document's competence, "include pending" adds the unpaid remainder of a
 * customer invoice, "ignore" and capital contributions never count, and the
 * appropriation of earlier approved runs is never distributed twice.
 * Conditions worth a look that do not change the money are warnings.
 *
 * Every line read is kept in the output (counted or excluded with a reason),
 * so the calculation memory traces each number to its core ids; a line whose
 * entities carry overrides lists them in 'adjustments' (field, value and
 * source: an explicit module override or a core custom field, see
 * LegacyFields). Problems that
 * make the month unsafe to calculate are blockers (stable codes), never
 * silently dropped money.
 *
 * A bill or invoice whose lines carry different attributed customers
 * (FinanceApi::documents line attributedContactId, else the document's) is
 * split: its customer receipts and customer costs (its payments of the
 * month, or the document by its competence) count one part per customer,
 * in proportion to the lines' totals (splitByLines). Documents whose lines
 * all inherit count as before, line for line. A payment of a document
 * without any attribution of its own and without an explicit customer
 * counts for the cash event's attributed customer (paymentCustomer): the
 * core's precedence is the document's attribution, else the journal's.
 */
final class InputClassifier {
	public const KIND_RECEIPT = 'receipt';
	public const KIND_GENERAL = 'general_income';
	public const KIND_CUSTOMER_COST = 'customer_cost';
	public const KIND_INTERNAL_EXPENSE = 'internal_expense';
	public const KIND_SURPLUS = 'surplus';
	public const KIND_EXCLUDED = 'excluded';
	/** Booking-date distance within which an unlinked journal may be the same cash. */
	public const DUPLICATE_DAYS = 3;

	/** @var array<int, array{kind: string, parentId: ?int}> */
	private array $categories = [];
	/** @var array<string, array<int, true>> role → category ids carrying it (memo) */
	private array $roleMemo = [];
	/** @var array<string, list<int>> */
	private array $roots = [];
	/** @var array<string, array<string, mixed>> */
	private array $overrides = [];
	/** @var array<string, true> override keys whose entity was read for the month */
	private array $seen = [];
	/** @var list<array<string, mixed>> */
	private array $lines = [];
	/** @var list<array{code: string, reference: string}> */
	private array $blockers = [];
	/** @var array<string, array{code: string, reference: string}> by code|reference */
	private array $warnings = [];
	/** @var list<array<string, mixed>> receipts and general income waiting for the appropriation */
	private array $pending = [];
	/** @var array<int, array<string, mixed>> documents read (of the events and due), by id */
	private array $documentsById = [];

	/**
	 * @param string $competence revenue competence YYYY-MM
	 * @param list<array<string, mixed>> $events FinanceApi::cashEvents events of the window
	 * @param array<int, array<string, mixed>> $documents FinanceApi::documents of the events, by id
	 * @param list<array<string, mixed>> $dueDocuments FinanceApi::documents due in the window
	 * @param array<int, array{kind: string, parentId: ?int}> $categories category tree by id
	 * @param array{production: list<int>, customerCost: list<int>, internalExpense: list<int>, surplus: list<int>, capital: list<int>,
	 *     liquidDiscount?: list<int>, memberAdvance?: list<int>} $roots (the deduction roles only pair duplicate cash)
	 * @param array<string, array<string, mixed>> $overrides keyed 'event:<eventKey>' or 'document:<id>': competence,
	 *     discountPercent, treatment, customerContactId; optional 'sources' (field → LegacyFields::SOURCE_*),
	 *     'issues' (blockers when the entry is read for the month) and 'customerIssue' (blocker when its
	 *     customer is needed and none is known)
	 * @param array<string, int> $appropriated cents already appropriated by approved runs of other competences, per identity
	 * @return array{receipts: list<array<string, mixed>>, customerCosts: array<string, string>, internalExpenses: string,
	 *     surplus: string, lines: list<array<string, mixed>>, blockers: list<array{code: string, reference: string}>,
	 *     warnings: list<array{code: string, reference: string}>}
	 */
	public function classify(string $competence, array $events, array $documents, array $dueDocuments,
		array $categories, array $roots, array $overrides, array $appropriated): array {
		$this->categories = $categories;
		$this->roots = $roots;
		$this->roleMemo = [];
		$this->overrides = $overrides;
		$this->seen = [];
		$this->lines = [];
		$this->blockers = [];
		$this->warnings = [];
		$this->pending = [];
		$this->documentsById = [];
		foreach ([...array_values($documents), ...$dueDocuments] as $document) {
			$this->documentsById[(int)$document['id']] ??= $document;
		}
		$this->duplicates($competence, $events, $documents, $dueDocuments);

		$payments = [];
		foreach ($events as $event) {
			$eventKey = (string)$event['eventKey'];
			$override = $this->override('event:' . $eventKey);
			if ($this->eventMonth($event) !== $competence) {
				continue;
			}
			$this->seen['event:' . $eventKey] = true;
			$cents = (int)$event['amountMinor'] * ($event['direction'] === 'in' ? 1 : -1);
			$base = ['key' => $eventKey, 'identity' => null, 'eventKeys' => [$eventKey],
				'documentId' => $event['documentId'] === null ? null : (int)$event['documentId'],
				'journalId' => $event['journalId'] === null ? null : (int)$event['journalId'],
				'categoryId' => $event['categoryId'] === null ? null : (int)$event['categoryId'],
				'contactId' => null, 'bookedOn' => (string)$event['bookedOn'], 'amountCents' => $cents];
			// A reversed journal and its reversal cancel out; neither is money of the month.
			if (($event['reversed'] ?? false) === true || ($event['reversalOfJournalId'] ?? null) !== null) {
				$this->exclude($base, 'reversed');
				continue;
			}
			$documentId = $base['documentId'];
			if ($documentId === null) {
				if (($override['treatment'] ?? null) === 'ignore') {
					$this->exclude($base, 'ignored');
					continue;
				}
				$this->journal($base, $override);
				continue;
			}
			$document = $documents[$documentId] ?? null;
			if ($document === null) {
				$this->blocker('document_not_found', (string)$documentId);
				continue;
			}
			$documentOverride = $this->override('document:' . $documentId);
			$this->seen['document:' . $documentId] = true;
			$base['categoryId'] = $document['categoryId'] === null ? null : (int)$document['categoryId'];
			if (in_array('ignore', [$override['treatment'] ?? null, $documentOverride['treatment'] ?? null], true)) {
				$this->exclude($base, 'ignored');
				continue;
			}
			if (($document['archived'] ?? false) === true) {
				$this->exclude($base, 'archived');
				continue;
			}
			// Payments of one document count together, per customer of their own (paymentCustomer).
			$customer = $this->paymentCustomer($override, $document, $documentOverride);
			$group = $customer === null ? '' : 'c' . $customer;
			$payments[$documentId][$group] ??= ['cents' => 0, 'eventKeys' => [], 'bookedOn' => $base['bookedOn'],
				'journalIds' => [], 'customer' => $customer];
			$payments[$documentId][$group]['cents'] += $cents;
			$payments[$documentId][$group]['eventKeys'][] = $eventKey;
			if ($base['journalId'] !== null) {
				$payments[$documentId][$group]['journalIds'][] = $base['journalId'];
			}
		}

		ksort($payments);
		$paidOf = [];
		foreach ($payments as $documentId => $groups) {
			$document = $documents[$documentId];
			ksort($groups, SORT_STRING);
			foreach ($groups as $paid) {
				$paidOf[$documentId] = ($paidOf[$documentId] ?? 0) + $paid['cents'];
				$key = 'document:' . $documentId;
				if (count($groups) > 1) {
					// Payments of different customers: one line per customer ('#none': the document's, unknown).
					$contact = $paid['customer'] ?? $this->documentCustomer($document,
						$this->override('document:' . $documentId));
					$key .= '#' . ($contact ?? 'none');
				}
				$line = ['key' => $key, 'identity' => 'document:' . $documentId,
					'eventKeys' => $paid['eventKeys'], 'documentId' => $documentId,
					'journalId' => $paid['journalIds'][0] ?? null,
					'categoryId' => $document['categoryId'] === null ? null : (int)$document['categoryId'],
					'contactId' => null, 'bookedOn' => $paid['bookedOn'], 'amountCents' => $paid['cents']];
				if ($paid['customer'] !== null) {
					$line['eventCustomer'] = $paid['customer'];
				}
				$this->documentLine($line, $document, $paid['cents']);
			}
		}

		// Documents counted by their own competence (due month unless overridden).
		$seenDocuments = [];
		foreach ($dueDocuments as $document) {
			$documentId = (int)$document['id'];
			if (isset($seenDocuments[$documentId])) {
				continue;
			}
			$seenDocuments[$documentId] = true;
			$override = $this->override('document:' . $documentId);
			if (self::documentMonthOf($document, $override) !== $competence) {
				continue;
			}
			$this->seen['document:' . $documentId] = true;
			$this->dueDocument($document, $override, $paidOf[$documentId] ?? null);
		}

		$issued = [];
		foreach ($this->overrides as $key => $override) {
			if (($override['competence'] ?? null) === $competence && !isset($this->seen[$key])) {
				$this->blocker('override_outside_window', $key);
			}
			if (isset($this->seen[$key])) {
				// Adjustments that cannot be read safely block the month the entry is read for
				// (once: a payment inherits its document's issues).
				foreach ($override['issues'] ?? [] as $issue) {
					if (!isset($issued[$issue['code'] . '|' . $issue['reference']])) {
						$issued[$issue['code'] . '|' . $issue['reference']] = true;
						$this->blocker($issue['code'], $issue['reference']);
					}
				}
			}
		}

		$this->appropriate($this->pending, $appropriated);

		$kernelReceipts = [];
		$customerCosts = [];
		$expenses = '0';
		$surplus = '0';
		foreach ($this->lines as $line) {
			$amount = Decimal::fromCents($line['amountCents']);
			switch ($line['kind']) {
				case self::KIND_RECEIPT:
				case self::KIND_GENERAL:
					$kernelReceipts[] = array_filter([
						'key' => $line['key'],
						'customer' => $line['kind'] === self::KIND_RECEIPT ? (string)$line['contactId'] : '',
						'amount' => $amount,
						'gross' => $line['gross'] ?? $amount,
						'fixedDiscountPercent' => $line['fixedDiscountPercent'] ?? null,
						'general' => $line['kind'] === self::KIND_GENERAL,
						'taxTotal' => $line['taxTotal'] ?? '0',
					], static fn (mixed $v): bool => $v !== null);
					break;
				case self::KIND_CUSTOMER_COST:
					$customer = (string)$line['contactId'];
					$customerCosts[$customer] = Decimal::add($customerCosts[$customer] ?? '0', $amount);
					break;
				case self::KIND_INTERNAL_EXPENSE:
					$expenses = Decimal::add($expenses, $amount);
					break;
				case self::KIND_SURPLUS:
					$surplus = Decimal::add($surplus, $amount);
					break;
			}
		}
		ksort($customerCosts, SORT_STRING);
		$lines = $this->lines;
		foreach ($lines as &$line) {
			unset($line['gross'], $line['taxTotal']);
		}
		unset($line);

		return [
			'receipts' => $kernelReceipts,
			'customerCosts' => $customerCosts,
			'internalExpenses' => $expenses,
			'surplus' => $surplus,
			'lines' => $lines,
			'blockers' => $this->blockers,
			'warnings' => array_values($this->warnings),
		];
	}

	/**
	 * Standalone journal (no document): general income, customer receipt when
	 * an override names the customer of a production category, or an expense.
	 *
	 * @param array<string, mixed> $line
	 * @param array<string, mixed>|null $override
	 */
	private function journal(array $line, ?array $override): void {
		$category = $line['categoryId'];
		if ($category === null) {
			$this->exclude($line, 'uncategorized');
			return;
		}
		$kind = $this->categories[$category]['kind'] ?? null;
		if ($kind === null) {
			$this->blocker('category_not_found', (string)$category);
			return;
		}
		if ($this->hasRole($category, 'capital')) {
			$this->exclude($line, 'capital');
			return;
		}
		$cents = $line['amountCents'];
		if ($kind === 'income') {
			if ($cents <= 0) {
				$this->exclude($line, 'income_outflow');
				return;
			}
			$line['identity'] = 'event:' . $line['key'];
			$customer = $override['customerContactId'] ?? null;
			if ($customer === null && isset($override['customerIssue']) && $this->hasRole($category, 'production')) {
				// A customer was named but is not known: never general income by accident.
				$this->blocker($override['customerIssue']['code'], $override['customerIssue']['reference']);
				return;
			}
			if ($customer !== null && $this->hasRole($category, 'production')) {
				$line['contactId'] = $customer;
				$line['fixedDiscountPercent'] = $override['discountPercent'] ?? null;
				$this->pending[] = $line + ['pendingKind' => self::KIND_RECEIPT];
				return;
			}
			// Legacy: standalone income without a contract customer is general income.
			$this->pending[] = $line + ['pendingKind' => self::KIND_GENERAL];
			return;
		}
		$line['amountCents'] = -$cents;
		$this->expense($line, $override);
	}

	/**
	 * A document's payments of the month, grouped as the legacy 'invoice_transaction' rows.
	 *
	 * @param array<string, mixed> $line
	 * @param array<string, mixed> $document
	 */
	private function documentLine(array $line, array $document, int $cents): void {
		$override = $this->override('document:' . $line['documentId']);
		$category = $line['categoryId'];
		if ($document['kind'] === 'bill') {
			$line['amountCents'] = -$cents;
			if ($line['amountCents'] <= 0) {
				$this->exclude($line, 'refund');
				return;
			}
			$this->expense($line, $override);
			return;
		}
		if ($cents <= 0) {
			$this->exclude($line, 'refund');
			return;
		}
		if ($category === null) {
			$this->exclude($line, 'uncategorized');
		} elseif ($this->hasRole($category, 'capital')) {
			$this->exclude($line, 'capital');
		} elseif ($this->hasRole($category, 'surplus')) {
			// Surplus invoices count by their own competence and face value.
			$this->exclude($line, 'surplus_by_document');
		} elseif ($this->hasRole($category, 'production')) {
			$this->pending[] = $this->receipt($line, $document, $override, $cents);
		} else {
			$this->exclude($line, 'not_classified');
		}
	}

	/**
	 * A document whose own competence is the month: surplus invoice, paid
	 * customer invoice without any payment row, "include pending" remainder,
	 * or expense document without any payment (legacy 'invoice' and
	 * 'invoice_forecast' rows).
	 *
	 * @param array<string, mixed> $document
	 * @param array<string, mixed>|null $override
	 */
	private function dueDocument(array $document, ?array $override, ?int $paidThisMonth): void {
		$documentId = (int)$document['id'];
		$category = $document['categoryId'] === null ? null : (int)$document['categoryId'];
		$status = (string)$document['status'];
		$total = (int)$document['totalMinor'];
		$paidSoFar = (int)$document['paidMinor'] + (int)$document['historicalPaymentsMinor'];
		$neverPaid = $paidSoFar === 0 && $paidThisMonth === null;
		$line = ['key' => 'document-due:' . $documentId, 'identity' => 'document:' . $documentId, 'eventKeys' => [],
			'documentId' => $documentId, 'journalId' => null, 'categoryId' => $category, 'contactId' => null,
			'bookedOn' => null, 'amountCents' => $total];
		if (($document['archived'] ?? false) === true || $category === null) {
			return;
		}
		$classified = $document['kind'] === 'bill' ? $this->isExpense($category) : $this->isIncomeRole($category);
		// Legacy parity: a draft customer invoice of a production category whose
		// treatment is include_pending counts like an issued unpaid one (its
		// unpaid remainder by its competence). Every other draft, and every
		// cancelled document, never counts.
		$draftPending = $status === 'draft' && $document['kind'] !== 'bill'
			&& ($override['treatment'] ?? null) === 'include_pending' && $this->hasRole($category, 'production')
			&& !$this->hasRole($category, 'capital') && !$this->hasRole($category, 'surplus');
		if (!$draftPending && in_array($status, ['draft', 'cancelled'], true)) {
			// Never money: kept in the memory so the manager sees why it is absent.
			if ($classified) {
				$this->exclude($line, $status);
			}
			return;
		}
		if (!$draftPending && !in_array($status, ['issued', 'partially_paid', 'paid'], true)) {
			return;
		}
		if (($override['treatment'] ?? null) === 'ignore') {
			if ($document['kind'] === 'bill' ? ($neverPaid && $classified) : $classified) {
				$this->exclude($line, 'ignored');
			}
			return;
		}
		if ($document['kind'] === 'bill') {
			if ($neverPaid && $total > 0 && $classified) {
				$this->expense($line, $override);
			}
			return;
		}
		if ($this->hasRole($category, 'capital')) {
			return;
		}
		if ($this->hasRole($category, 'surplus')) {
			if ($total > 0) {
				$line['key'] = 'surplus:' . $documentId;
				$line['identity'] = null;
				$line['contactId'] = $document['contactId'] === null ? null : (int)$document['contactId'];
				$this->count($line, self::KIND_SURPLUS);
			}
			return;
		}
		if (!$this->hasRole($category, 'production')) {
			return;
		}
		if ($status === 'paid' && $neverPaid && $total > 0) {
			$line['key'] = 'document-paid:' . $documentId;
			$this->pending[] = $this->receipt($line, $document, $override, $total);
			return;
		}
		if ($status === 'paid') {
			return;
		}
		// The unpaid remainder is what no payment covers yet, whichever month
		// the payments count in (an event override may move one elsewhere):
		// total − native allocations − imported payments.
		$remainder = $total - $paidSoFar;
		if ($remainder <= 0) {
			return;
		}
		$line['amountCents'] = $remainder;
		if (($override['treatment'] ?? null) !== 'include_pending') {
			$line['key'] = 'document-unpaid:' . $documentId;
			$this->exclude($line, 'unpaid');
			return;
		}
		$line['key'] = 'document-pending:' . $documentId;
		$this->pending[] = $this->receipt($line, $document, $override, $remainder);
	}

	/**
	 * Known core overlap (FinanceApi::cashEvents): an imported document
	 * payment whose cash journal was never posted comes as a
	 * 'historical_payment' with journalId null, and the same cash imported as
	 * an unlinked bank movement comes as a standalone 'journal' event; an
	 * imported document 'paid' without any payment row (counted at face by
	 * its competence) may have its bank movement as a standalone journal too.
	 * Each such entry is paired with at most one standalone journal of the
	 * same direction and amount booked within DUPLICATE_DAYS (closest date
	 * first, then event key: deterministic; best effort, the core has no
	 * link to compare). Only journals whose category would count are
	 * candidates (income inflows, expense-role movements and outflows on a
	 * member deduction role, which MemberDeductions counts beside the paid
	 * bill; never capital, uncategorized, unknown or unclassified
	 * categories). The pair blocks the
	 * month (possible_duplicate_cash, reference '<key>|<journal key>') when
	 * either side counts in it, until the manager overrides one side with
	 * 'ignore' (that side is not counted) or 'distinct' (both are distinct
	 * money: only the pairing is acknowledged, warning
	 * duplicate_cash_acknowledged, counting unchanged).
	 *
	 * @param list<array<string, mixed>> $events
	 * @param array<int, array<string, mixed>> $documents
	 * @param list<array<string, mixed>> $dueDocuments
	 */
	private function duplicates(string $competence, array $events, array $documents, array $dueDocuments): void {
		$sources = [];
		$journals = [];
		foreach ($events as $event) {
			if (($event['reversed'] ?? false) === true || ($event['reversalOfJournalId'] ?? null) !== null) {
				continue;
			}
			$key = (string)$event['eventKey'];
			$override = $this->override('event:' . $key);
			$entry = ['key' => $key, 'direction' => (string)$event['direction'], 'amount' => (int)$event['amountMinor'],
				'date' => (string)$event['bookedOn'],
				'month' => $this->eventMonth($event),
				'ignored' => ($override['treatment'] ?? null) === 'ignore',
				'distinct' => ($override['treatment'] ?? null) === 'distinct'];
			if (($event['source'] ?? null) === 'historical_payment' && $event['journalId'] === null) {
				if (($documents[(int)$event['documentId']]['archived'] ?? false) === true) {
					continue;
				}
				$documentOverride = $event['documentId'] === null ? null : $this->override('document:' . (int)$event['documentId']);
				$entry['ignored'] = $entry['ignored'] || ($documentOverride['treatment'] ?? null) === 'ignore';
				$entry['distinct'] = $entry['distinct'] || ($documentOverride['treatment'] ?? null) === 'distinct';
				$sources[] = $entry;
			} elseif ($event['documentId'] === null && $event['journalId'] !== null && $this->journalCounts($event)) {
				$journals[] = $entry;
			}
		}
		$seen = [];
		foreach ($dueDocuments as $document) {
			$id = (int)$document['id'];
			if (isset($seen[$id]) || (string)$document['status'] !== 'paid' || ($document['archived'] ?? false) === true
				|| (int)$document['paidMinor'] !== 0 || (int)$document['historicalPaymentsMinor'] !== 0
				|| (int)$document['totalMinor'] <= 0) {
				continue;
			}
			$seen[$id] = true;
			$override = $this->override('document:' . $id);
			$sources[] = ['key' => 'document:' . $id, 'direction' => $document['kind'] === 'bill' ? 'out' : 'in',
				'amount' => (int)$document['totalMinor'], 'date' => (string)$document['dueOn'],
				'month' => self::documentMonthOf($document, $override),
				'ignored' => ($override['treatment'] ?? null) === 'ignore',
				'distinct' => ($override['treatment'] ?? null) === 'distinct'];
		}
		if ($sources === [] || $journals === []) {
			return;
		}
		$order = static fn (array $a, array $b): int => [$a['date'], $a['key']] <=> [$b['date'], $b['key']];
		usort($sources, $order);
		usort($journals, $order);
		$used = [];
		foreach ($sources as $source) {
			$best = null;
			$bestDays = null;
			foreach ($journals as $i => $journal) {
				if (isset($used[$i]) || $journal['direction'] !== $source['direction'] || $journal['amount'] !== $source['amount']) {
					continue;
				}
				$days = self::days($source['date'], $journal['date']);
				if ($days <= self::DUPLICATE_DAYS && ($bestDays === null || $days < $bestDays)) {
					$best = $i;
					$bestDays = $days;
				}
			}
			if ($best === null) {
				continue;
			}
			$used[$best] = true;
			$journal = $journals[$best];
			if ($source['ignored'] || $journal['ignored']
				|| ($source['month'] !== $competence && $journal['month'] !== $competence)) {
				continue;
			}
			$reference = $source['key'] . '|' . $journal['key'];
			if ($source['distinct'] || $journal['distinct']) {
				$this->warning('duplicate_cash_acknowledged', $reference);
				continue;
			}
			$this->blocker('possible_duplicate_cash', $reference);
		}
	}

	/**
	 * Whether a standalone journal would count (journal()): an inflow on an
	 * income category, or a movement on an expense-role category; or as a
	 * member deduction (MemberDeductions): an outflow on a liquid discount or
	 * member advance category; never capital, uncategorized, unknown or
	 * unclassified categories.
	 *
	 * @param array<string, mixed> $event
	 */
	private function journalCounts(array $event): bool {
		$category = $event['categoryId'] === null ? null : (int)$event['categoryId'];
		if ($category === null || !isset($this->categories[$category]) || $this->hasRole($category, 'capital')) {
			return false;
		}
		if ($this->categories[$category]['kind'] === 'income') {
			return $event['direction'] === 'in';
		}
		// A deduction-role outflow counts in MemberDeductions once its customer is a member.
		return $this->isExpense($category) || ($event['direction'] === 'out'
			&& ($this->hasRole($category, 'liquidDiscount') || $this->hasRole($category, 'memberAdvance')));
	}

	private static function days(string $a, string $b): int {
		return (int)(new DateTimeImmutable(substr($a, 0, 10)))->diff(new DateTimeImmutable(substr($b, 0, 10)))->days;
	}

	/**
	 * @param array<string, mixed> $line
	 * @param array<string, mixed> $document
	 * @param array<string, mixed>|null $override
	 * @return array<string, mixed> pending receipt line (counted after the appropriation)
	 */
	private function receipt(array $line, array $document, ?array $override, int $cents): array {
		// A payment's own attributed customer (paymentCustomer) comes before the document's.
		if (($override['customerContactId'] ?? null) === null && isset($override['customerIssue'])
			&& !isset($line['eventCustomer']) && $this->needsDocumentCustomer((int)$line['documentId'])) {
			// The entry names another customer that is not known: never the document's contact by accident.
			$this->blocker($override['customerIssue']['code'], $override['customerIssue']['reference']);
		}
		$line['contactId'] = $line['eventCustomer'] ?? $this->documentCustomer($document, $override);
		$line['amountCents'] = $cents;
		$line['fixedDiscountPercent'] = $override['discountPercent'] ?? null;
		$total = (int)$document['totalMinor'];
		// Gross before taxes and the taxes withheld by the customer, prorated
		// to the amount received (legacy `bruto` and item_taxes proration).
		$line['documentTotalCents'] = $total;
		$line['documentSubtotalCents'] = (int)$document['subtotalMinor'];
		$line['documentWithheldCents'] = (int)$document['withheldMinor'];
		$line['pendingKind'] = self::KIND_RECEIPT;
		return $line;
	}

	/**
	 * The customer of a document's money without a payment's own: the
	 * document override's (explicit, native attribution or custom field),
	 * else an invoice's contact (a bill's contact is its supplier, never the
	 * customer of a cost: expense()).
	 *
	 * @param array<string, mixed> $document
	 * @param array<string, mixed>|null $override
	 */
	private function documentCustomer(array $document, ?array $override): ?int {
		$customer = $override['customerContactId']
			?? ($document['kind'] === 'bill' ? null : ($document['contactId'] ?? null));
		return $customer === null ? null : (int)$customer;
	}

	/**
	 * A document payment's own customer: the cash event's native attributed
	 * customer (source attributed_customer: FinanceApi::cashEvents, the
	 * document's, else the movement's) when the document has no attribution
	 * of its own (neither the document nor any of its lines names a customer)
	 * and no explicit override of its customer. The core's precedence for a
	 * cash event is the document's attribution, else the journal's. Null:
	 * the payment counts for the document's customer, as without
	 * attributions (also when the event's customer is the document's).
	 *
	 * @param array<string, mixed>|null $override the cash event's merged override
	 * @param array<string, mixed> $document
	 * @param array<string, mixed>|null $documentOverride
	 */
	private function paymentCustomer(?array $override, array $document, ?array $documentOverride): ?int {
		if (($override['customerContactId'] ?? null) === null
			|| ($override['sources']['customerContactId'] ?? null) !== LegacyFields::SOURCE_ATTRIBUTED) {
			return null;
		}
		if (($documentOverride['customerContactId'] ?? null) !== null && in_array(
			$documentOverride['sources']['customerContactId'] ?? null,
			[null, LegacyFields::SOURCE_OVERRIDE, LegacyFields::SOURCE_ATTRIBUTED], true)) {
			return null;
		}
		if (($document['attributedContactId'] ?? null) !== null) {
			return null;
		}
		foreach ($document['lines'] ?? [] as $line) {
			if (($line['attributedContactId'] ?? null) !== null) {
				return null;
			}
		}
		$customer = (int)$override['customerContactId'];
		return $customer === $this->documentCustomer($document, $documentOverride) ? null : $customer;
	}

	/**
	 * Appropriation (legacy IncomeAppropriationLedger::remaining): a receipt
	 * identity is never distributed beyond its face value across approved
	 * runs of other competences and this run. When other runs already
	 * distributed the face value or more, the line is excluded
	 * (already_appropriated; above the face also warning
	 * over_appropriated_prior); only this run's own share beyond what
	 * remains blocks (over_appropriated).
	 *
	 * @param list<array<string, mixed>> $receipts
	 * @param array<string, int> $appropriated
	 */
	private function appropriate(array $receipts, array $appropriated): void {
		$thisRun = [];
		foreach ($receipts as $line) {
			$kind = $line['pendingKind'];
			unset($line['pendingKind']);
			$identity = (string)$line['identity'];
			$total = $line['documentTotalCents'] ?? null;
			$face = $total ?? $line['amountCents'];
			$prior = $appropriated[$identity] ?? 0;
			if ($prior >= $face) {
				// Already distributed in full by other approved runs; more than
				// the face (imported appropriations, a reduced document total)
				// is shown, never blocks this month forever.
				if ($prior > $face) {
					$this->warning('over_appropriated_prior', $identity);
				}
				$this->exclude($line, 'already_appropriated');
				continue;
			}
			$remaining = $face - $prior - ($thisRun[$identity] ?? 0);
			if ($remaining < 0) {
				// This run's own share would exceed what remains.
				$this->blocker('over_appropriated', $identity);
				continue;
			}
			if ($remaining === 0) {
				$this->exclude($line, 'already_appropriated');
				continue;
			}
			$cents = min($line['amountCents'], $remaining);
			$line['amountCents'] = $cents;
			$line['faceCents'] = $face;
			$thisRun[$identity] = ($thisRun[$identity] ?? 0) + $cents;
			// A document whose lines name different customers counts one share per customer
			// (the appropriation above stays the document's: one identity, its face value).
			$parts = ($kind === self::KIND_RECEIPT ? $this->splitByLines($line) : null) ?? [$line];
			if ($total !== null && $total > 0) {
				$parts = self::prorated($parts, $line, $total);
			}
			foreach ($parts as $part) {
				if ($kind === self::KIND_RECEIPT && $part['contactId'] === null) {
					$this->blocker('receipt_without_customer', $part['key']);
					continue;
				}
				$this->count($part, $kind);
			}
		}
	}

	/**
	 * Gross before taxes and the taxes withheld, prorated to the amount
	 * received: the line's own (subtotal or withheld × amount ÷ total), and
	 * for a split document each part's by its amount, the units left by the
	 * division going to the part that took the cents left of the amount
	 * (splitByLines 'remainder', else the first), so the parts add up to the
	 * unsplit values exactly.
	 *
	 * @param non-empty-list<array<string, mixed>> $parts
	 * @param array<string, mixed> $line the unsplit line
	 * @return non-empty-list<array<string, mixed>>
	 */
	private static function prorated(array $parts, array $line, int $total): array {
		$divisor = (string)($total * 100);
		$of = static fn (string $field, int $cents): string =>
			Decimal::div(Decimal::mul((string)$line[$field], (string)$cents), $divisor);
		$gross = $of('documentSubtotalCents', (int)$line['amountCents']);
		$tax = $of('documentWithheldCents', (int)$line['amountCents']);
		$last = 0;
		foreach ($parts as $i => $part) {
			if ($part['remainder'] ?? false) {
				$last = $i;
			}
		}
		foreach ($parts as $i => &$part) {
			if ($i === $last) {
				continue;
			}
			$part['gross'] = $of('documentSubtotalCents', (int)$part['amountCents']);
			$part['taxTotal'] = $of('documentWithheldCents', (int)$part['amountCents']);
			$gross = Decimal::sub($gross, $part['gross']);
			$tax = Decimal::sub($tax, $part['taxTotal']);
		}
		unset($part);
		$parts[$last]['gross'] = $gross;
		$parts[$last]['taxTotal'] = $tax;
		return $parts;
	}

	/**
	 * The effective attributed customer groups of a document's lines (a
	 * line's attributedContactId, else the document's; null: the document's
	 * customer as without attribution), with each group's weight (the sum of
	 * its lines' totalMinor) and line numbers, in line order of first
	 * appearance. Null when the document is not split: unknown, read from a
	 * core without line attribution, fewer than two groups, or its customer
	 * set by an explicit override (the person chose the customer of the
	 * whole document).
	 *
	 * @return list<array{contactId: ?int, weight: int, lines: list<int>, own: bool}>|null own: every line
	 *     of the group names the customer itself
	 */
	private function lineGroups(int $documentId): ?array {
		$document = $this->documentsById[$documentId] ?? null;
		if ($document === null || !array_key_exists('attributedContactId', $document)) {
			return null;
		}
		$override = $this->override('document:' . $documentId);
		if (($override['customerContactId'] ?? null) !== null
			&& in_array($override['sources']['customerContactId'] ?? null, [null, LegacyFields::SOURCE_OVERRIDE], true)) {
			return null;
		}
		$documentContact = $document['attributedContactId'] === null ? null : (int)$document['attributedContactId'];
		$groups = [];
		foreach ($document['lines'] ?? [] as $i => $line) {
			$own = ($line['attributedContactId'] ?? null) === null ? null : (int)$line['attributedContactId'];
			$contact = $own ?? $documentContact;
			$key = $contact === null ? '' : (string)$contact;
			$groups[$key] ??= ['contactId' => $contact, 'weight' => 0, 'lines' => [], 'own' => true];
			$groups[$key]['weight'] += (int)($line['totalMinor'] ?? 0);
			$groups[$key]['lines'][] = (int)($line['lineNo'] ?? $i + 1);
			$groups[$key]['own'] = $groups[$key]['own'] && $own !== null;
		}
		return count($groups) < 2 ? null : array_values($groups);
	}

	/**
	 * Whether some money of the document still takes the document's own
	 * customer (it is not split away entirely: lines of no value inheriting
	 * the document's take none).
	 */
	private function needsDocumentCustomer(int $documentId): bool {
		$groups = $this->lineGroups($documentId);
		if ($groups === null) {
			return true;
		}
		$total = 0;
		foreach ($groups as $group) {
			if ($group['weight'] < 0) {
				return true;
			}
			$total += $group['weight'];
		}
		if ($total <= 0) {
			// Unsplittable: the document counts unsplit, for its own customer.
			return true;
		}
		foreach ($groups as $group) {
			if (!$group['own'] && $group['weight'] !== 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A document line (payments of the month or the document itself) split
	 * between the customers its lines name (lineGroups): one part per
	 * customer, key '<key>#<contact id>' ('#none' for a part without a
	 * customer), the same identity, document and events. A group without
	 * an attribution of its own takes the line's customer (the document's,
	 * as without attribution); groups that end with the same customer are
	 * one part. Each part gets the amount × its weight ÷ the total weight of
	 * the lines, truncated to the cent; the cents left go to the part of
	 * the largest weight (the first of them in line order), so the parts add
	 * up to the amount exactly (that part is marked 'remainder': prorated).
	 * A part whose share is zero (lines of no value, or less than a cent) is
	 * left out; when one part is left, the line counts unsplit for its
	 * customer (one line, its own key, attributed_line when its lines name
	 * it). Null when the document is not split (also
	 * when every group ends with the same customer). Lines whose totals do
	 * not add up to a positive amount, or with a negative group, cannot be
	 * shared: blocker line_attribution_unsplittable (reference the
	 * document) and the line counts unsplit.
	 *
	 * @param array<string, mixed> $line
	 * @return list<array<string, mixed>>|null
	 */
	private function splitByLines(array $line): ?array {
		if ($line['documentId'] === null) {
			return null;
		}
		$groups = $this->lineGroups((int)$line['documentId']);
		if ($groups === null) {
			return null;
		}
		$parts = [];
		foreach ($groups as $group) {
			$contact = $group['contactId'] ?? $line['contactId'];
			$own = $group['own'] && $contact !== $line['contactId'];
			$key = $contact === null ? '' : (string)$contact;
			if (isset($parts[$key])) {
				$parts[$key]['weight'] += $group['weight'];
				$parts[$key]['lines'] = [...$parts[$key]['lines'], ...$group['lines']];
				$parts[$key]['own'] = $parts[$key]['own'] && $own;
				continue;
			}
			$parts[$key] = ['contactId' => $contact, 'weight' => $group['weight'], 'lines' => $group['lines'], 'own' => $own];
		}
		if (count($parts) < 2) {
			return null;
		}
		$total = 0;
		foreach ($parts as $part) {
			if ($part['weight'] < 0) {
				$total = 0;
				break;
			}
			$total += $part['weight'];
		}
		if ($total <= 0) {
			$this->blocker('line_attribution_unsplittable', 'document:' . $line['documentId']);
			return null;
		}
		$amount = (int)$line['amountCents'];
		$shares = [];
		$largest = null;
		foreach ($parts as $key => $part) {
			$shares[$key] = (int)bcdiv(bcmul((string)$amount, (string)$part['weight'], 0), (string)$total, 0);
			if ($largest === null || $part['weight'] > $parts[$largest]['weight']) {
				$largest = $key;
			}
		}
		$shares[$largest] += $amount - array_sum($shares);
		$out = [];
		foreach ($parts as $key => $part) {
			if ($shares[$key] === 0) {
				// No money of the month for this customer (a line of no value, or less than a cent): no part.
				continue;
			}
			sort($part['lines']);
			$out[] = ['key' => $line['key'] . '#' . ($part['contactId'] ?? 'none'), 'contactId' => $part['contactId'],
				'amountCents' => $shares[$key], 'attributedLine' => $part['own'], 'remainder' => $key === $largest,
				'detail' => ['attribution' => ['documentLines' => $part['lines'], 'linesMinor' => $part['weight'],
					'documentLinesMinor' => $total]]] + $line;
		}
		if ($out === []) {
			return null;
		}
		if (count($out) === 1) {
			// One customer takes all the money: the document counts unsplit, for that customer.
			return [['contactId' => $out[0]['contactId'], 'attributedLine' => $out[0]['attributedLine']] + $line];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $line
	 * @param array<string, mixed>|null $override
	 */
	private function expense(array $line, ?array $override): void {
		$category = $line['categoryId'];
		// A payment's own attributed customer (paymentCustomer) comes before the document's.
		$customer = $line['eventCustomer'] ?? $override['customerContactId'] ?? null;
		if ($category !== null && $this->hasRole($category, 'customerCost')) {
			$line['contactId'] = $customer;
			// A bill whose lines name different customers charges each its share.
			$parts = $this->splitByLines($line) ?? [$line];
			foreach ($parts as $part) {
				if ($part['contactId'] === null) {
					$issue = $override['customerIssue'] ?? ['code' => 'customer_cost_without_customer', 'reference' => $part['key']];
					$this->blocker($issue['code'], $issue['reference']);
					continue;
				}
				$this->count($part, self::KIND_CUSTOMER_COST);
			}
		} elseif ($category !== null && $this->hasRole($category, 'internalExpense')) {
			$this->count($line, self::KIND_INTERNAL_EXPENSE);
		} else {
			$this->exclude($line, 'not_classified');
		}
	}

	private function isExpense(int $category): bool {
		return $this->hasRole($category, 'customerCost') || $this->hasRole($category, 'internalExpense');
	}

	private function isIncomeRole(int $category): bool {
		return $this->hasRole($category, 'production') || $this->hasRole($category, 'surplus');
	}

	/** Whether the category or one of its ancestors is a root of the role. */
	private function hasRole(int $category, string $role): bool {
		$this->roleMemo[$role] ??= self::withRole($this->categories, $this->roots[$role] ?? []);
		return isset($this->roleMemo[$role][$category]);
	}

	/**
	 * The categories carrying a role: its roots and every descendant of one.
	 *
	 * @param array<int, array{kind: string, parentId: ?int}> $categories category tree by id
	 * @param list<int> $roots
	 * @return array<int, true>
	 */
	public static function withRole(array $categories, array $roots): array {
		$roots = array_fill_keys($roots, true);
		$out = [];
		foreach (array_keys($categories) as $id) {
			$seen = [];
			for ($cursor = $id; $cursor !== null && !isset($seen[$cursor]); $cursor = $categories[$cursor]['parentId'] ?? null) {
				$seen[$cursor] = true;
				if (isset($roots[$cursor])) {
					$out[$id] = true;
					break;
				}
			}
		}
		foreach (array_keys($roots) as $root) {
			$out[$root] = true;
		}
		return $out;
	}

	/**
	 * The month a cash event counts in: its own competence (explicit
	 * override, else its journal's custom field, else the document's custom
	 * field it inherits), else, for a document payment, its document's
	 * competence (explicit override, else custom field: a payment counts by
	 * its document's values, as in the legacy), else its booking month.
	 *
	 * @param array<string, mixed> $event
	 */
	private function eventMonth(array $event): string {
		return self::eventMonthOf($event, $this->overrides);
	}

	/**
	 * eventMonth under the given merged overrides (LegacyFields::merge), for
	 * callers that need the month an event would count in without
	 * classifying (OverrideService).
	 *
	 * @param array<string, mixed> $event
	 * @param array<string, array<string, mixed>> $overrides merged overrides
	 */
	public static function eventMonthOf(array $event, array $overrides): string {
		$own = $overrides['event:' . (string)$event['eventKey']]['competence'] ?? null;
		if ($own !== null) {
			return (string)$own;
		}
		$document = $event['documentId'] === null ? null : ($overrides['document:' . (int)$event['documentId']] ?? null);
		return (string)($document['competence'] ?? substr((string)$event['bookedOn'], 0, 7));
	}

	/**
	 * The month a document counts in by its own competence: its competence
	 * (explicit override, else custom field), else its due month.
	 *
	 * @param array<string, mixed> $document
	 * @param array<string, mixed>|null $override merged override of the document
	 */
	public static function documentMonthOf(array $document, ?array $override): string {
		return (string)($override['competence'] ?? substr((string)$document['dueOn'], 0, 7));
	}

	/** @return array<string, mixed>|null */
	private function override(string $key): ?array {
		return $this->overrides[$key] ?? null;
	}

	/** @param array<string, mixed> $line */
	private function count(array $line, string $kind): void {
		unset($line['documentTotalCents'], $line['documentSubtotalCents'], $line['documentWithheldCents']);
		$this->lines[] = $this->adjusted(self::shape($line, $kind, null), (bool)($line['attributedLine'] ?? false),
			isset($line['eventCustomer']));
	}

	/** @param array<string, mixed> $line */
	private function exclude(array $line, string $reason): void {
		$this->lines[] = $this->adjusted(self::shape($line, self::KIND_EXCLUDED, $reason));
	}

	/**
	 * The overrides of the line's document and cash events, with their source
	 * (only when there is one: lines without adjustments keep their shape).
	 *
	 * A part of a split document whose customer its lines name (attributedLine)
	 * lists that customer, source attributed_line, instead of the document's;
	 * payments counted for their own attributed customer (paymentCustomer)
	 * list it on each of their events, source attributed_customer.
	 *
	 * @param array<string, mixed> $line
	 * @return array<string, mixed>
	 */
	private function adjusted(array $line, bool $attributedLine = false, bool $eventCustomer = false): array {
		$keys = $line['documentId'] === null ? [] : ['document:' . $line['documentId']];
		foreach ($line['eventKeys'] as $eventKey) {
			$keys[] = 'event:' . $eventKey;
		}
		$adjustments = LegacyFields::adjustments($keys, $this->overrides);
		if ($line['documentId'] !== null) {
			// A document's money takes its discount and customer from the document (receipt(), expense()):
			// a payment's own discount or customer is not applied, so the memory does not list it. Values
			// the payment inherited from the document's custom field are the document's and stay.
			$adjustments = array_values(array_filter($adjustments, static fn (array $a): bool =>
				!str_starts_with($a['entity'], 'event:') || in_array($a['source'], LegacyFields::INHERITED_SOURCES, true)
				|| !in_array($a['field'], ['discountPercent', 'customerContactId'], true)));
		}
		if ($attributedLine) {
			$adjustments = array_values(array_filter($adjustments,
				static fn (array $a): bool => $a['field'] !== 'customerContactId'));
			$adjustments[] = ['entity' => 'document:' . $line['documentId'], 'field' => 'customerContactId',
				'source' => LegacyFields::SOURCE_ATTRIBUTED_LINE, 'value' => $line['contactId']];
		} elseif ($eventCustomer) {
			$adjustments = array_values(array_filter($adjustments,
				static fn (array $a): bool => $a['field'] !== 'customerContactId'));
			foreach ($line['eventKeys'] as $eventKey) {
				$adjustments[] = ['entity' => 'event:' . $eventKey, 'field' => 'customerContactId',
					'source' => LegacyFields::SOURCE_ATTRIBUTED, 'value' => $line['contactId']];
			}
		}
		if ($adjustments !== []) {
			$line['adjustments'] = $adjustments;
		}
		return $line;
	}

	/**
	 * @param array<string, mixed> $line
	 * @return array<string, mixed>
	 */
	private static function shape(array $line, string $kind, ?string $reason): array {
		$shaped = [
			'kind' => $kind,
			'key' => (string)$line['key'],
			'identity' => $kind === self::KIND_RECEIPT || $kind === self::KIND_GENERAL ? $line['identity'] : null,
			'eventKeys' => $line['eventKeys'],
			'documentId' => $line['documentId'],
			'journalId' => $line['journalId'],
			'categoryId' => $line['categoryId'],
			'contactId' => $line['contactId'],
			'bookedOn' => $line['bookedOn'],
			'amountCents' => (int)$line['amountCents'],
			'fixedDiscountPercent' => $line['fixedDiscountPercent'] ?? null,
			'reason' => $reason,
		];
		if (isset($line['faceCents']) && $shaped['identity'] !== null) {
			$shaped['faceCents'] = (int)$line['faceCents'];
		}
		if (isset($line['gross'])) {
			$shaped['gross'] = $line['gross'];
			$shaped['taxTotal'] = $line['taxTotal'];
		}
		if (isset($line['detail'])) {
			// The share of a split document (splitByLines): only those lines carry it.
			$shaped['detail'] = $line['detail'];
		}
		return $shaped;
	}

	private function blocker(string $code, string $reference): void {
		$this->blockers[] = ['code' => $code, 'reference' => $reference];
	}

	private function warning(string $code, string $reference): void {
		$this->warnings[$code . '|' . $reference] = ['code' => $code, 'reference' => $reference];
	}
}
