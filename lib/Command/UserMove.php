<?php

declare(strict_types=1);

namespace OCA\MarkdownNotes\Command;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * markdown_notes:user-move export|import|release <user> [file]
 *
 * Moving a user to another node (files_sharding:user:move): the Joplin index
 * (markdown_notes_joplin) and Joplin's own files (markdown_notes_jblob) are COPIED,
 * never rebuilt - a rebuilt index mints new ids for notebooks, tags and links, and
 * every Joplin client then deletes them, with the notes inside. Both tables are keyed
 * by user and path, not file id. release removes them from the old node.
 */
class UserMove extends Command {
	private const TABLES = ['markdown_notes_joplin', 'markdown_notes_jblob'];

	public function __construct(private IDBConnection $db) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('markdown_notes:user-move')
			->setDescription('Export, import or release a user\'s Joplin index (used by files_sharding:user:move)')
			->addArgument('action', InputArgument::REQUIRED, 'export | import | release')
			->addArgument('user', InputArgument::REQUIRED, 'User ID')
			->addArgument('file', InputArgument::OPTIONAL, 'JSON file to write (export) or read (import)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		$file = (string)$input->getArgument('file');
		switch ((string)$input->getArgument('action')) {
			case 'export':
				$d = [];
				foreach (self::TABLES as $t) {
					$d[$t] = [];
					$qb = $this->db->getQueryBuilder();
					$r = $qb->select('*')->from($t)->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))->executeQuery();
					while ($row = $r->fetch()) {
						unset($row['id']);
						if (array_key_exists('content', $row)) {
							$c = is_resource($row['content']) ? stream_get_contents($row['content']) : $row['content'];
							$row['content'] = $c === null ? null : base64_encode((string)$c);
						}
						$d[$t][] = $row;
					}
					$r->closeCursor();
				}
				file_put_contents($file, json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE));
				$output->writeln(count($d['markdown_notes_joplin']) . ' index entries, ' . count($d['markdown_notes_jblob']) . ' Joplin files');
				return 0;
			case 'import':
				$d = json_decode((string)file_get_contents($file), true);
				if (!is_array($d)) {
					$output->writeln('Unreadable file');
					return 1;
				}
				$this->db->beginTransaction();
				try {
					$this->release($uid);
					foreach (self::TABLES as $t) {
						foreach ($d[$t] ?? [] as $row) {
							$row['uid'] = $uid;
							$qb = $this->db->getQueryBuilder();
							$qb->insert($t);
							foreach ($row as $col => $val) {
								if ($col === 'content') {
									$qb->setValue($col, $qb->createNamedParameter($val === null ? null : base64_decode((string)$val), $val === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_LOB));
								} else {
									$qb->setValue($col, $qb->createNamedParameter($val, $val === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR));
								}
							}
							$qb->executeStatement();
						}
					}
					$this->db->commit();
				} catch (\Throwable $e) {
					$this->db->rollBack();
					throw $e;
				}
				$output->writeln(count($d['markdown_notes_joplin'] ?? []) . ' index entries, ' . count($d['markdown_notes_jblob'] ?? []) . ' Joplin files');
				return 0;
			case 'release':
				$output->writeln('removed ' . $this->release($uid) . ' index entries and Joplin files');
				return 0;
		}
		$output->writeln('Action must be export, import or release');
		return 1;
	}

	private function release(string $uid): int {
		$n = 0;
		foreach (self::TABLES as $t) {
			$qb = $this->db->getQueryBuilder();
			$n += $qb->delete($t)->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))->executeStatement();
		}
		return $n;
	}
}
