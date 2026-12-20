<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Tests\Unit\AppInfo;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every class this app imports from itself or from the production module
 * exists: the unit tests do not build the controllers, and Nextcloud would
 * only fail when a route is called.
 */
final class ImportsTest extends TestCase {
	public function testImportedClassesOfTheAppAndTheModuleExist(): void {
		$loaders = array_values(ClassLoader::getRegisteredLoaders());
		$missing = [];
		$checked = 0;
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/lib'));
		foreach ($files as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}
			preg_match_all('/^use (OCA\\\\LibreFinanceCoop[A-Za-z\\\\]+);$/m', (string)file_get_contents($file->getPathname()), $m);
			foreach ($m[1] as $class) {
				$checked++;
				$found = array_filter($loaders, static fn (ClassLoader $l): bool => $l->findFile($class) !== false);
				if ($found === []) {
					$missing[] = basename($file->getPathname()) . ': ' . $class;
				}
			}
		}
		self::assertGreaterThan(20, $checked);
		self::assertSame([], $missing);
	}
}
