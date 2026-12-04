<?php

class DatabaseMigrationController {

	/*
		Class DatabaseMigrationController

		Executes automatic database schema upgrades.

		Every schema change is a SQL file in sql/migration, executed in the order of its file name
		(NNNN_<version>_<description>.sql). Executed files are recorded in the `schema_migration` table
		and are not executed again.
		Migration files must be idempotent (CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT EXISTS, ...)
		because on fresh installations (sql/SCHEMA.sql already contains all changes) and on installations
		upgraded before this table existed, all files are executed once.
	*/

	const MIGRATION_DIR = __DIR__.'/../sql/migration';

	protected $dbh;
	private $debug;

	function __construct($dbh, $debug=false) {
		$this->dbh = $dbh;
		$this->debug = $debug;
	}

	public function upgrade() {
		$upgraded = false;
		// Note: PDO::beginTransaction() is useless for schema changes in MySQL and corresponding commit() will throw an error since PHP 8, that's why no transactions are used here.

		$this->dbh->exec(
			'CREATE TABLE IF NOT EXISTS `schema_migration` (
			  `name` varchar(190) NOT NULL,
			  `executed` timestamp NOT NULL DEFAULT current_timestamp(),
			  PRIMARY KEY (`name`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
		);
		$executed = $this->dbh->query('SELECT name FROM schema_migration')->fetchAll(PDO::FETCH_COLUMN);

		foreach($this->getMigrationFiles() as $name => $path) {
			if(in_array($name, $executed)) continue;

			if($this->debug) echo 'Executing migration '.$name.'...'."\n";
			$sql = file_get_contents($path);
			if($sql === false) throw new Exception('Unable to read migration file '.$name);
			foreach(self::splitStatements($sql) as $statement) {
				try {
					// query() + closeCursor() instead of exec(): statements returning rows
					// would otherwise block the following statements (unbuffered result)
					$this->dbh->query($statement)->closeCursor();
				} catch(PDOException $e) {
					throw new Exception('Migration '.$name.' failed: '.$e->getMessage()."\n".$statement, 0, $e);
				}
			}

			$stmt = $this->dbh->prepare('INSERT INTO schema_migration (name) VALUES (:name)');
			$stmt->execute([':name' => $name]);
			$upgraded = true;
		}

		return $upgraded;
	}

	private function getMigrationFiles() {
		$files = [];
		foreach(glob(self::MIGRATION_DIR.'/*.sql') as $path) {
			$files[basename($path)] = $path;
		}
		ksort($files, SORT_STRING);
		return $files;
	}

	// split a SQL script into single statements at ";",
	// ignoring ";" inside quotes/identifiers and removing comments
	static function splitStatements(string $sql) {
		$statements = [];
		$current = '';
		$quote = null; // currently open quote char: ' " `
		$len = strlen($sql);
		for($i = 0; $i < $len; $i++) {
			$c = $sql[$i];
			$next = $sql[$i+1] ?? '';
			if($quote !== null) {
				$current .= $c;
				if($c === '\\' && $quote !== '`') {
					// escaped char inside string literal
					$current .= $next; $i++;
				} elseif($c === $quote) {
					$quote = null;
				}
			} elseif($c === "'" || $c === '"' || $c === '`') {
				$quote = $c;
				$current .= $c;
			} elseif($c === '#' || ($c === '-' && $next === '-' && in_array($sql[$i+2] ?? "\n", [' ', "\t", "\n", "\r"]))) {
				// line comment
				$end = strpos($sql, "\n", $i);
				$i = ($end === false ? $len : $end - 1);
			} elseif($c === '/' && $next === '*') {
				// block comment
				$end = strpos($sql, '*/', $i + 2);
				$i = ($end === false ? $len : $end + 1);
				$current .= ' ';
			} elseif($c === ';') {
				if(trim($current) !== '') $statements[] = trim($current);
				$current = '';
			} else {
				$current .= $c;
			}
		}
		if($quote !== null) throw new Exception('Unterminated quote in migration SQL');
		if(trim($current) !== '') $statements[] = trim($current);
		return $statements;
	}

}
