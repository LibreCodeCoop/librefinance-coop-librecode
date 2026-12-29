<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\Listener;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use OCA\LibreFinance\PublicAPI\RegisterModuleFieldsEvent;
use OCA\LibreFinanceCoopLibreCode\Listener\ModuleFieldsListener;
use OCP\EventDispatcher\Event;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

final class ModuleFieldsListenerTest extends TestCase {
	/** @var list<array{string, ?string}> */
	private array $requested = [];

	private function listener(): ModuleFieldsListener {
		// The app's own pt_BR translations, as Nextcloud would give them.
		$l10n = new class(self::translations()) implements IL10N {
			/** @param array<string, string> $translations */
			public function __construct(private array $translations) {
			}

			public function t(string $text, $parameters = []): string {
				return $this->translations[$text] ?? throw new \LogicException('Untranslated: ' . $text);
			}
		};
		$requested = &$this->requested;
		$factory = new class($l10n, $requested) implements IFactory {
			/** @param list<array{string, ?string}> $requested */
			public function __construct(private IL10N $l10n, private array &$requested) {
			}

			public function get($app, $lang = null, $locale = null) {
				$this->requested[] = [$app, $lang];
				return $this->l10n;
			}

			public function findGenericLanguage(?string $appId = null): string {
				return 'pt_BR';
			}
		};
		return new ModuleFieldsListener($factory);
	}

	/** @return array<string, string> */
	private static function translations(): array {
		$file = json_decode((string)file_get_contents(__DIR__ . '/../../../../l10n/pt_BR.json'), true);
		self::assertIsArray($file);
		return $file['translations'];
	}

	/** @return array<string, ModuleFieldDescriptor> by key */
	private function registered(): array {
		$event = new RegisterModuleFieldsEvent();
		$this->listener()->handle($event);
		$fields = [];
		foreach ($event->fields() as $field) {
			$fields[$field->key] = $field;
		}
		return $fields;
	}

	public function testDeclaresTheCustomerFieldsOfTheCalculationInItsOwnSection(): void {
		$fields = $this->registered();
		self::assertSame([ModuleFieldsListener::COST_CUSTOMER, ModuleFieldsListener::REVENUE_CUSTOMER,
			ModuleFieldsListener::SUPPLIER_DEFAULT], array_keys($fields));
		foreach ($fields as $field) {
			// This app's fields, handled by the production module (the id this app reads the core with).
			self::assertSame('librefinance_coop_librecode', $field->appId);
			self::assertSame('librefinance_coop_production', $field->moduleId);
			self::assertSame('contact', $field->type);
			self::assertSame('Produção cooperativista (LibreCode)', $field->sectionLabel);
			self::assertNotSame('', $field->help);
		}

		$cost = $fields['attributed_customer'];
		self::assertSame(['bill', 'bill_line', 'journal'], $cost->entityKinds);
		self::assertSame('outflow', $cost->scopeFor('journal'));
		self::assertSame(['entity' => 'contact', 'key' => 'default_attributed_customer'], $cost->defaultFor('bill'));
		self::assertSame('Cliente que originou o custo', $cost->label);
		self::assertStringContainsString('o desconta da receita desse cliente', $cost->help);

		$revenue = $fields['attributed_revenue_customer'];
		self::assertSame(['invoice', 'invoice_line', 'journal'], $revenue->entityKinds);
		// An outgoing movement takes the cost's customer, an incoming one the revenue's: never both.
		self::assertSame('inflow', $revenue->scopeFor('journal'));
		// A sales invoice never takes a supplier's default.
		self::assertNull($revenue->defaultFor('invoice'));
		self::assertSame('Cliente a quem esta receita pertence', $revenue->label);
		self::assertStringContainsString('num recebimento sem fatura', $revenue->help);

		$default = $fields['default_attributed_customer'];
		self::assertSame(['contact'], $default->entityKinds);
		self::assertSame('Cliente padrão dos custos deste fornecedor', $default->label);
		self::assertSame([10, 20, 30], [$cost->sortOrder, $revenue->sortOrder, $default->sortOrder]);
	}

	public function testLabelsAreInTheInstanceLanguageSoEveryUserStoresTheSameText(): void {
		$this->registered();
		self::assertSame([['librefinance_coop_librecode', 'pt_BR']], $this->requested);
	}

	public function testEveryTextIsTranslatedWithinTheCoreLimits(): void {
		$translations = self::translations();
		$source = (string)file_get_contents(__DIR__ . '/../../../../lib/Listener/ModuleFieldsListener.php');
		preg_match_all('/\$l->t\(\'((?:[^\'\\\\]|\\\\.)*)\'\)/', $source, $m);
		$texts = array_map('stripslashes', $m[1]);
		self::assertCount(7, $texts);
		foreach ($texts as $text) {
			self::assertLessThanOrEqual(255, mb_strlen($text), $text);
			self::assertArrayHasKey($text, $translations, $text);
			self::assertLessThanOrEqual(255, mb_strlen($translations[$text]), $text);
		}
	}

	public function testOtherEventsAreIgnored(): void {
		$this->listener()->handle(new Event());
		self::assertSame([], $this->requested);
	}
}
