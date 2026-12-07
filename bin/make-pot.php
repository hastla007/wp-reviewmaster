<?php
/**
 * Dependency-free POT generator (RC-034). Prefer `wp i18n make-pot` (bin/make-pot.sh) when WP-CLI is
 * available; this fallback scans PHP (and block editor JS) for gettext calls with the review-captain domain,
 * plus title, description and keywords of each blocks/NAME/block.json (contexts as in WordPress core).
 *
 * Usage: php bin/make-pot.php [output]
 */

$root = dirname( __DIR__ );
$out  = $argv[1] ?? $root . '/languages/review-captain.pot';
$dirs = array( 'review-captain.php', 'uninstall.php', 'src', 'templates', 'blocks' );

$entries = array();
$add     = static function ( string $msgid, ?string $plural, ?string $ctx, string $ref, ?string $comment ) use ( &$entries ): void {
	$key = ( $ctx ?? '' ) . "\x04" . $msgid;
	if ( ! isset( $entries[ $key ] ) ) {
		$entries[ $key ] = array( 'msgid' => $msgid, 'plural' => $plural, 'ctx' => $ctx, 'refs' => array(), 'comments' => array() );
	}
	$entries[ $key ]['refs'][] = $ref;
	if ( $comment ) {
		$entries[ $key ]['comments'][ $comment ] = true;
	}
};

$files = array();
foreach ( $dirs as $d ) {
	$path = $root . '/' . $d;
	if ( is_file( $path ) ) {
		$files[] = $path;
	} elseif ( is_dir( $path ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			if ( in_array( $f->getExtension(), array( 'php', 'js' ), true ) ) {
				$files[] = $f->getPathname();
			}
		}
	}
}
sort( $files );

$str = '\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"';
$fns = array(
	'single' => array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' ),
	'ctx'    => array( '_x', '_ex', 'esc_html_x', 'esc_attr_x' ),
	'plural' => array( '_n' ),
);
$unq = static fn( $m1, $m2 ) => stripcslashes( '' !== $m1 ? $m1 : $m2 );

/**
 * Translator comment for each call (R7-24, like `wp i18n make-pot`): the last `translators:` comment
 * in the same statement before the call, but after the previous gettext call of that statement unless
 * that call is on the same line (so a comment never carries over to a later line). PHP is tokenized;
 * JS uses the comment right before.
 *
 * @param string    $code    File contents.
 * @param bool      $is_php  PHP file.
 * @param list<int> $offsets Offsets of the gettext calls, ascending.
 * @return array<int, ?string> Offset => comment.
 */
$translators = static function ( string $code, bool $is_php, array $offsets ): array {
	$clean = static function ( string $comment ): ?string {
		if ( ! preg_match( '/translators:\s*(.*?)\s*(?:\*\/)?\s*$/s', $comment, $m ) ) {
			return null;
		}
		$text = trim( (string) preg_replace( '/\s*\n\s*\*?\s*/', ' ', $m[1] ) );
		return '' !== $text ? $text : null;
	};
	$out = array();
	if ( ! $is_php ) {
		foreach ( $offsets as $offset ) {
			$before         = substr( $code, max( 0, $offset - 300 ), min( 300, $offset ) );
			$out[ $offset ] = preg_match( '/translators:\s*([^\n*]+?)\s*(?:\*\/)?\s*$/s', $before, $m ) ? trim( $m[1] ) : null;
		}
		return $out;
	}
	$bounds   = array( 0 );
	$comments = array();
	$pos      = 0;
	foreach ( token_get_all( $code ) as $token ) {
		$text = is_array( $token ) ? $token[1] : $token;
		if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			if ( false !== strpos( $text, 'translators:' ) ) {
				$comments[] = array( $pos, $text );
			}
		} elseif ( is_array( $token ) ? in_array( $token[0], array( T_OPEN_TAG, T_CLOSE_TAG, T_OPEN_TAG_WITH_ECHO ), true ) : in_array( $text, array( ';', '{', '}' ), true ) ) {
			$bounds[] = $pos + strlen( $text );
		}
		$pos += strlen( $text );
	}
	$previous = -1;
	$line_of  = static fn( int $o ): int => substr_count( $code, "\n", 0, max( 0, $o ) );
	foreach ( $offsets as $offset ) {
		$start = 0;
		foreach ( $bounds as $b ) {
			if ( $b > $offset ) {
				break;
			}
			$start = $b;
		}
		$from    = $previous >= 0 && $line_of( $previous ) === $line_of( $offset ) ? $start : max( $start, $previous );
		$comment = null;
		foreach ( $comments as $c ) {
			if ( $c[0] >= $offset ) {
				break;
			}
			if ( $c[0] >= $from ) {
				$comment = $clean( $c[1] ) ?? $comment;
			}
		}
		$out[ $offset ] = $comment;
		$previous       = $offset;
	}
	return $out;
};

foreach ( $files as $file ) {
	$code = file_get_contents( $file );
	$rel  = ltrim( substr( $file, strlen( $root ) ), '/' );
	$line_of = static fn( int $offset ) => substr_count( $code, "\n", 0, $offset ) + 1;
	$hits    = array(); // [offset, msgid, plural, ctx], in scan order (keeps the POT order stable).
	foreach ( $fns['single'] as $fn ) {
		preg_match_all( '/(?<![\w>$])' . preg_quote( $fn, '/' ) . '\(\s*(?:' . $str . ')\s*,\s*[\'"]review-captain[\'"]\s*\)/', $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $m as $hit ) {
			$hits[] = array( $hit[0][1], $unq( $hit[1][0] ?? '', $hit[2][0] ?? '' ), null, null );
		}
	}
	foreach ( $fns['ctx'] as $fn ) {
		preg_match_all( '/(?<![\w>$])' . preg_quote( $fn, '/' ) . '\(\s*(?:' . $str . ')\s*,\s*(?:' . $str . ')\s*,\s*[\'"]review-captain[\'"]\s*\)/', $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $m as $hit ) {
			$hits[] = array( $hit[0][1], $unq( $hit[1][0] ?? '', $hit[2][0] ?? '' ), null, $unq( $hit[3][0] ?? '', $hit[4][0] ?? '' ) );
		}
	}
	preg_match_all( '/(?<![\w>$])_n\(\s*(?:' . $str . ')\s*,\s*(?:' . $str . ')\s*,[^,]+,\s*[\'"]review-captain[\'"]\s*\)/', $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $m as $hit ) {
		$hits[] = array( $hit[0][1], $unq( $hit[1][0] ?? '', $hit[2][0] ?? '' ), $unq( $hit[3][0] ?? '', $hit[4][0] ?? '' ), null );
	}
	$offsets = array_column( $hits, 0 );
	sort( $offsets );
	$notes = $translators( $code, str_ends_with( $file, '.php' ), $offsets );
	foreach ( $hits as $h ) {
		$add( $h[1], $h[2], $h[3], $rel . ':' . $line_of( $h[0] ), $notes[ $h[0] ] );
	}
}

// Plugin header: WordPress translates the description in the plugin list with the plugin's text domain.
if ( preg_match( '/^\s*\*\s*Description:\s*(.+)$/m', (string) file_get_contents( $root . '/review-captain.php' ), $header ) ) {
	$add( trim( $header[1] ), null, null, 'review-captain.php', 'Description of the plugin' );
}

// block.json fields, translated by WordPress with these contexts (register_block_type_from_metadata()).
foreach ( glob( $root . '/blocks/*/block.json' ) as $file ) {
	$rel  = ltrim( substr( $file, strlen( $root ) ), '/' );
	$meta = json_decode( (string) file_get_contents( $file ), true );
	if ( 'review-captain' !== ( $meta['textdomain'] ?? '' ) ) {
		continue;
	}
	foreach ( array( 'title' => 'block title', 'description' => 'block description' ) as $field => $ctx ) {
		if ( isset( $meta[ $field ] ) && '' !== $meta[ $field ] ) {
			$add( $meta[ $field ], null, $ctx, $rel, null );
		}
	}
	foreach ( $meta['keywords'] ?? array() as $keyword ) {
		$add( $keyword, null, 'block keyword', $rel, null );
	}
}

$esc = static fn( string $s ) => '"' . str_replace( array( '\\', '"', "\n", "\t" ), array( '\\\\', '\\"', '\\n', '\\t' ), $s ) . '"';
$pot = "# Copyright (C) Captain Suite\n# This file is distributed under the GPL-2.0-or-later.\nmsgid \"\"\nmsgstr \"\"\n"
	. "\"Project-Id-Version: Review Captain\\n\"\n\"Report-Msgid-Bugs-To: https://github.com/hastla007/wp-reviewmaster/issues\\n\"\n"
	. "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n"
	. "\"X-Domain: review-captain\\n\"\n\n";
foreach ( $entries as $e ) {
	foreach ( array_keys( $e['comments'] ) as $c ) {
		$pot .= ( 'Description of the plugin' === $c ? '#. ' : '#. translators: ' ) . $c . "\n";
	}
	$pot .= '#: ' . implode( ' ', array_slice( array_unique( $e['refs'] ), 0, 10 ) ) . "\n";
	if ( null !== $e['ctx'] ) {
		$pot .= 'msgctxt ' . $esc( $e['ctx'] ) . "\n";
	}
	$pot .= 'msgid ' . $esc( $e['msgid'] ) . "\n";
	if ( null !== $e['plural'] ) {
		$pot .= 'msgid_plural ' . $esc( $e['plural'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\n";
	} else {
		$pot .= "msgstr \"\"\n\n";
	}
}
if ( ! is_dir( dirname( $out ) ) ) {
	mkdir( dirname( $out ), 0775, true );
}
file_put_contents( $out, $pot );
fwrite( STDOUT, count( $entries ) . " strings → $out\n" );
