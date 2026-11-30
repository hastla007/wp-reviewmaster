<?php
/**
 * RC-106: Datenbankhilfen für E2E-Läufe gegen echtes MySQL/MariaDB (E2E_DB=mysql), nur mysqli.
 *
 *   php tests/e2e/php/db-tool.php recreate   # E2E_DB_NAME leeren (DROP + CREATE DATABASE)
 *   php tests/e2e/php/db-tool.php snapshot   # E2E_DB_NAME → E2E_DB_SNAPSHOT (Tabellen, Daten, AUTO_INCREMENT)
 *   php tests/e2e/php/db-tool.php restore    # E2E_DB_SNAPSHOT → E2E_DB_NAME (vorher DROP + CREATE)
 *   php tests/e2e/php/db-tool.php info       # Serverversion, Tabellenzahl
 *
 * Kopiert wird serverseitig (CREATE TABLE … LIKE + INSERT … SELECT), daher kein mysqldump/mysql-Client
 * nötig und unabhängig von Client-/Serverversion. Generierte Spalten werden ausgelassen, Fremdschlüssel
 * beim Kopieren nicht geprüft. Views, Trigger und Prozeduren werden nicht kopiert (die Suite nutzt keine;
 * snapshot bricht ab, falls doch welche existieren).
 */

mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );

$action = $argv[1] ?? '';
$env    = static fn( string $k, string $d ) => ( false !== getenv( $k ) && '' !== getenv( $k ) ) ? (string) getenv( $k ) : $d;
$name   = $env( 'E2E_DB_NAME', 'wp_e2e' );
$snap   = $env( 'E2E_DB_SNAPSHOT', $name . '_base' );
$host   = $env( 'E2E_DB_HOST', '127.0.0.1:3306' );
$port   = 3306;
if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
	$host = $m[1];
	$port = (int) $m[2];
}
foreach ( array( $name, $snap ) as $db ) {
	if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $db ) ) {
		fwrite( STDERR, "db-tool: ungültiger Datenbankname {$db}\n" );
		exit( 2 );
	}
}
if ( $name === $snap ) {
	fwrite( STDERR, "db-tool: E2E_DB_SNAPSHOT darf nicht E2E_DB_NAME sein\n" );
	exit( 2 );
}

try {
	$db = new mysqli( $host, $env( 'E2E_DB_USER', 'root' ), $env( 'E2E_DB_PASS', 'root' ), '', $port );
	$db->set_charset( 'utf8mb4' );
	$db->query( "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'NO_AUTO_VALUE_ON_ZERO'), SESSION foreign_key_checks = 0, SESSION unique_checks = 0" );
	// MySQL 8+: information_schema.TABLES.AUTO_INCREMENT sonst aus dem Statistik-Cache.
	if ( $db->query( "SHOW VARIABLES LIKE 'information_schema_stats_expiry'" )->num_rows ) {
		$db->query( 'SET SESSION information_schema_stats_expiry = 0' );
	}

	$recreate = static function ( string $d ) use ( $db ): void {
		$db->query( "DROP DATABASE IF EXISTS `{$d}`" );
		$db->query( "CREATE DATABASE `{$d}` CHARACTER SET utf8mb4" );
	};
	$tables   = static function ( string $d ) use ( $db ): array {
		$r = $db->query( "SELECT TABLE_NAME, TABLE_TYPE, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$d}' ORDER BY TABLE_NAME" );
		return $r->fetch_all( MYSQLI_ASSOC );
	};
	$copy     = static function ( string $from, string $to ) use ( $db, $recreate, $tables ): int {
		$list = $tables( $from );
		foreach ( $list as $t ) {
			if ( 'BASE TABLE' !== $t['TABLE_TYPE'] ) {
				throw new RuntimeException( "{$from}.{$t['TABLE_NAME']} ist {$t['TABLE_TYPE']} (nicht unterstützt)" );
			}
		}
		$n = $db->query( "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$from}'" )->fetch_row()[0]
			+ $db->query( "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '{$from}'" )->fetch_row()[0];
		if ( $n > 0 ) {
			throw new RuntimeException( "{$from} enthält Trigger/Routinen (nicht unterstützt)" );
		}
		$recreate( $to );
		foreach ( $list as $t ) {
			$tn   = $t['TABLE_NAME'];
			$cols = $db->query( "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '{$from}' AND TABLE_NAME = '" . $db->real_escape_string( $tn ) . "' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION" )->fetch_all();
			$cl   = implode( ', ', array_map( static fn( $c ) => '`' . str_replace( '`', '``', $c[0] ) . '`', $cols ) );
			$q    = '`' . str_replace( '`', '``', $tn ) . '`';
			$db->query( "CREATE TABLE `{$to}`.{$q} LIKE `{$from}`.{$q}" );
			$db->query( "INSERT INTO `{$to}`.{$q} ({$cl}) SELECT {$cl} FROM `{$from}`.{$q}" );
			if ( null !== $t['AUTO_INCREMENT'] ) {
				// Zähler wie im Original (CREATE TABLE … LIKE übernimmt ihn nicht).
				$db->query( "ALTER TABLE `{$to}`.{$q} AUTO_INCREMENT = " . (int) $t['AUTO_INCREMENT'] );
			}
		}
		return count( $list );
	};

	switch ( $action ) {
		case 'recreate':
			$recreate( $name );
			echo "DB {$name} neu angelegt\n";
			break;
		case 'snapshot':
			echo 'Snapshot ', $copy( $name, $snap ), " Tabellen {$name} → {$snap}\n";
			break;
		case 'restore':
			if ( ! $tables( $snap ) ) {
				throw new RuntimeException( "kein Snapshot in {$snap} (erst: suite-e2e.sh setup)" );
			}
			echo 'Restore ', $copy( $snap, $name ), " Tabellen {$snap} → {$name}\n";
			break;
		case 'info':
			echo 'Server ', $db->server_info, ', ', count( $tables( $name ) ), " Tabellen in {$name}, ", count( $tables( $snap ) ), " in {$snap}\n";
			break;
		case 'has-snapshot':
			exit( $tables( $snap ) ? 0 : 1 );
		case 'drop':
			$db->query( "DROP DATABASE IF EXISTS `{$name}`" );
			$db->query( "DROP DATABASE IF EXISTS `{$snap}`" );
			echo "DB {$name} und {$snap} gelöscht\n";
			break;
		default:
			fwrite( STDERR, "Aufruf: db-tool.php recreate|snapshot|restore|has-snapshot|info|drop\n" );
			exit( 2 );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'db-tool ' . $action . ': ' . $e->getMessage() . "\n" );
	exit( 1 );
}
