<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCoopLibreCode\Command;

use DomainException;
use OCA\LibreFinanceCoopLibreCode\Service\ModuleFieldCopy;
use OCP\IUserManager;
use OCP\IUserSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * TRANSITIONAL, remove with ModuleFieldCopy: copies LibreFinance's native
 * attributed customers into this app's module fields of one workspace, as
 * the given user (a manager of the workspace with the production module).
 * Dry run unless --apply; never changes a module field that has a value.
 * Journals go to the field of their direction; one with none (a transfer
 * between own accounts, no bank legs) is listed as refused, in a dry run
 * too. Any refusal makes the command fail.
 */
final class CopyModuleFieldsFromCore extends Command {
	public function __construct(
		private ModuleFieldCopy $copy,
		private IUserManager $users,
		private IUserSession $session,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('librefinance-coop-librecode:module-fields:copy-from-core')
			->setDescription('Copy the native attributed customers of LibreFinance into the module fields of this app')
			->addArgument('spaceId', InputArgument::REQUIRED, 'Workspace id')
			->addArgument('user', InputArgument::REQUIRED, 'Nextcloud user id of a manager of the workspace')
			->addOption('apply', null, InputOption::VALUE_NONE, 'Write the values (without it: dry run)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$spaceId = (string)$input->getArgument('spaceId');
		if (preg_match('/^[1-9][0-9]*$/D', $spaceId) !== 1) {
			$output->writeln('<error>Invalid workspace id</error>');
			return self::INVALID;
		}
		$user = $this->users->get((string)$input->getArgument('user'));
		if ($user === null || !$user->isEnabled()) {
			$output->writeln('<error>Unknown or disabled user</error>');
			return self::INVALID;
		}
		$apply = (bool)$input->getOption('apply');
		$previous = $this->session->getUser();
		$this->session->setUser($user);
		try {
			$report = $this->copy->run((int)$spaceId, $apply);
		} catch (DomainException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		} finally {
			$this->session->setUser($previous);
		}
		$output->writeln($apply ? 'Applied:' : 'Dry run (use --apply to write):');
		$output->writeln(sprintf('%-13s %-28s %7s %8s %13s %9s %8s %8s', 'kind', 'field', 'native', 'to_copy',
			'already_same', 'conflict', 'written', 'refused'));
		$failed = false;
		foreach ($report as $row) {
			$output->writeln(sprintf('%-13s %-28s %7d %8d %13d %9d %8s %8s', $row['kind'], $row['key'], $row['native'],
				$row['toCopy'], $row['alreadySame'], count($row['conflicts']), $apply ? (string)$row['written'] : '-',
				$apply || $row['refused'] !== [] ? (string)count($row['refused']) : '-'));
		}
		foreach ($report as $row) {
			if ($row['conflicts'] !== []) {
				$output->writeln(sprintf('%s %s conflicts (module field kept): %s', $row['kind'], $row['key'],
					implode(', ', $row['conflicts'])));
			}
			foreach ($row['refused'] as $id => $code) {
				$failed = true;
				$output->writeln(sprintf('%s %d refused (%s): %s', $row['kind'], $id, $row['key'], $code));
			}
		}
		return $failed ? self::FAILURE : self::SUCCESS;
	}
}
