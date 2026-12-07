#!/usr/bin/env bash
# RC-106: Suite-E2E-Lauf (Core + Pro + WooCommerce + Voucher/Pass/Form/Affiliate Captain) in einer eigenen Instanz.
#
#   E2E_DIR=/tmp/claude-0/wp-e2e/suite tests/e2e/suite-e2e.sh setup   # WordPress 7.x, Plugins, Testlizenz, Basis-Snapshot
#   E2E_DIR=/tmp/claude-0/wp-e2e/suite tests/e2e/suite-e2e.sh run     # Snapshot zurückspielen, alle Szenarien
#   … suite-e2e.sh run pass                                            # nur ausgewählte Szenarien (Namen wie in run())
#
# Datenbank: Standard SQLite (Basis-Snapshot = Kopie von .ht.sqlite nach base.sqlite). Mit E2E_DB=mysql und
# E2E_DB_HOST/E2E_DB_NAME/E2E_DB_USER/E2E_DB_PASS (env.sh) gegen echtes MySQL/MariaDB; der Basis-Snapshot ist
# dann die Datenbank E2E_DB_SNAPSHOT (tests/e2e/php/db-tool.php, serverseitige Kopie). Jeder Aufruf von run
# spielt den Snapshot zurück. Innerhalb eines Laufs bauen die Szenarien aufeinander auf (affiliate zählt die
# Woo-Bestellungen aus woo, optout nutzt frühere Einladungen, missing die Pass-/Voucher-/Woo-Daten); eine
# Auswahl ist daher nur für unabhängige Szenarien (voucher, pass, woo, form) aussagekräftig.
# Exit-Code 1 bei FAIL oder ohne PASS (für die CI, Job suite-e2e in ci.yml).
#
# Quellen: WooCommerce-ZIP (E2E_WOO_ZIP, offizielles GitHub-Release, da downloads.wordpress.org gesperrt ist),
# Suite-Kerne per git archive (E2E_SUITE_REF, Standard origin/main) aus E2E_SUITE_SRC (deploy-suite.sh).
# Unter PHP < 8.5 werden nur in den Testkopien der Header "Requires PHP" und die harten PHP-8.5-Prüfungen der
# Suite-Plugins gesenkt; der Core nutzt seinen Testschalter REVIEW_CAPTAIN_DEV_IGNORE_PHP_MIN (wp-config.e2e.php).
# Mit E2E_DB=mysql geschieht das nur auf ausdrücklichen Wunsch (E2E_LOWER_PHP_MIN=1), sonst bricht setup unter
# PHP < 8.5 ab; der GET_LOCK-Nachtrag für Pass Captain entfällt dort (echtes GET_LOCK), sein Schema wird geprüft.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
source tests/e2e/env.sh
PL="$E2E_WP/wp-content/plugins"
OUT="$E2E_DIR/results-suite.txt"
E2E_WOO_ZIP="${E2E_WOO_ZIP:-$E2E_DIR/dl/woocommerce-11.3.0.zip}"
E2E_WOO_URL="${E2E_WOO_URL:-https://github.com/woocommerce/woocommerce/releases/download/11.3.0/woocommerce.zip}"
export E2E_SUITE_REF="${E2E_SUITE_REF:-origin/main}"

php85() { php -r 'exit(version_compare(PHP_VERSION,"8.5",">=")?0:1);'; }

lower_php_min() {
	local l f
	l="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
	php85 && return 0
	if is_mysql && [ "${E2E_LOWER_PHP_MIN:-}" != 1 ]; then
		echo "E2E_DB=mysql unter PHP $l: PHP-Minimum wird nicht gesenkt (PHP 8.5 nutzen oder E2E_LOWER_PHP_MIN=1)"; exit 1
	fi
	for f in review-captain-pro/review-captain-pro.php form-captain/form-captain.php pass-captain/pass-captain.php voucher-captain/voucher-captain.php affiliate-captain/affiliate-captain.php; do
		[ -f "$PL/$f" ] || continue
		sed -i -E "s/^( \* Requires PHP: +)8\.5$/\1$l/; s/version_compare\( PHP_VERSION, '8\.5', '<' \)/version_compare( PHP_VERSION, '$l', '<' )/; s/define\( 'FORM_CAPTAIN_MIN_PHP', '8\.5' \)/define( 'FORM_CAPTAIN_MIN_PHP', '$l' )/" "$PL/$f"
	done
	echo "Hinweis: Testkopien mit PHP-Minimum $l (lokal kein PHP 8.5)"
}

snapshot_save() {
	if is_mysql; then db_tool snapshot || exit 1; else cp "$(dbfile)" "$E2E_DIR/base.sqlite"; echo "Basis-Snapshot: $E2E_DIR/base.sqlite"; fi
}
snapshot_exists() { if is_mysql; then db_tool has-snapshot; else [ -f "$E2E_DIR/base.sqlite" ]; fi; }
snapshot_restore() {
	if is_mysql; then db_tool restore >/dev/null || exit 1; else cp "$E2E_DIR/base.sqlite" "$(dbfile)"; fi
}

setup() {
	if is_mysql && ! php85 && [ "${E2E_LOWER_PHP_MIN:-}" != 1 ]; then
		echo "E2E_DB=mysql braucht PHP 8.5 (lokal: E2E_LOWER_PHP_MIN=1 senkt das Minimum nur in den Testkopien)"; exit 1
	fi
	WP_CONSTRAINT="${WP_CONSTRAINT:-^7.0}" tests/e2e/setup.sh --fresh || exit 1
	mkdir -p "$E2E_DIR/dl"
	[ -f "$E2E_WOO_ZIP" ] || curl -sSLf -o "$E2E_WOO_ZIP" "$E2E_WOO_URL" || exit 1
	rm -rf "$PL/woocommerce"; ( cd "$PL" && unzip -q "$E2E_WOO_ZIP" )
	tests/e2e/deploy-suite.sh
	lower_php_min
	mkdir -p "$E2E_WP/wp-content/mu-plugins"
	cp tests/e2e/mu-plugins/e2e-trace.php tests/e2e/mu-plugins/e2e-license-fake.php tests/e2e/mu-plugins/e2e-mail-capture.php "$E2E_WP/wp-content/mu-plugins/"
	printf "<?php\n// Offline-Sandbox: keine externen HTTP-Aufrufe (WordPress.org gesperrt).\ndefine( 'WP_HTTP_BLOCK_EXTERNAL', true );\n" >"$E2E_WP/wp-config-e2e-extra.php"
	wp plugin activate woocommerce review-captain review-captain-pro >/dev/null
	wp transient delete _wc_activation_redirect >/dev/null 2>&1 || true # WP-CLI 3: sonst beendet Woos Einrichtungs-Umleitung den nächsten wp-Befehl still
	wp eval '\ReviewCaptainPro\addon()->license()->activate("E2E-TEST-KEY-0001","production");'
	wp plugin activate voucher-captain pass-captain form-captain affiliate-captain >/dev/null
	if is_mysql; then
		# Echtes GET_LOCK: Pass Captain muss sein Schema bei der Aktivierung selbst angelegt haben.
		wp eval 'echo "Pass Captain Schema: ", (string) get_option( "wpcap_db_version", "" ), "\n"; exit( "" === (string) get_option( "wpcap_db_version", "" ) ? 1 : 0 );' || { echo "FAIL Pass Captain hat sein Schema nicht angelegt"; exit 1; }
	else
		# Pass Captain legt sein Schema hinter GET_LOCK an; die SQLite-Emulation kennt GET_LOCK nicht → nachholen.
		wp eval 'if ( "" === (string) get_option( "wpcap_db_version", "" ) ) { var_dump( PassCaptain\Installer::install() ); }'
	fi
	wp eval '\ReviewCaptainPro\Requests\Schema::maybe_install(); do_action( "admin_init" );' --user=admin >/dev/null 2>&1
	wp plugin list --fields=name,status,version
	snapshot_save
}

run() {
	local all=(voucher pass woo form affiliate optout missing) sel s
	sel=("$@"); [ "${#sel[@]}" -gt 0 ] || sel=("${all[@]}")
	for s in "${sel[@]}"; do [[ " ${all[*]} " == *" $s "* ]] || { echo "unbekanntes Szenario: $s (${all[*]})"; exit 2; }; done
	snapshot_exists || { echo "erst: $0 setup"; exit 1; }
	snapshot_restore; : >"$(debuglog)"; : >"$OUT"
	echo "DB: $E2E_DB$(is_mysql && echo " ($(db_tool info))"), PHP $(php -r 'echo PHP_VERSION;'), WordPress $(wp core version)" | tee -a "$OUT"
	server_start
	step() { echo "== $*" | tee -a "$OUT"; wp eval-file "tests/e2e/php/suite/$1.php" --user=admin 2>&1 | grep -v 'wp_update_plugins' | tee -a "$OUT"; }
	for s in "${sel[@]}"; do
		if [ "$s" = missing ]; then scenario_missing; else step "$s"; fi
	done
	echo "== debug.log (Meldungen, gezählt)" | tee -a "$OUT"
	grep -E '^\[' "$(debuglog)" | sed -E 's/^\[[^]]+\] //' | cut -c1-240 | sort | uniq -c | sort -rn | head -40 | tee -a "$OUT"
	local pass fail
	pass="$(grep -c '^PASS' "$OUT")"; fail="$(grep -c '^FAIL' "$OUT")"
	echo "Ergebnis: $pass PASS, $fail FAIL → $OUT"
	[ "$fail" = 0 ] && [ "$pass" -gt 0 ]
}

scenario_missing() {
	# S7: Suite-Plugins deaktiviert, dann fehlend (Ordner entfernt), dann wieder da.
	E2E_PHASE=prepare step missing prepare
	wp plugin deactivate voucher-captain pass-captain form-captain affiliate-captain woocommerce >/dev/null 2>&1
	E2E_PHASE=check E2E_LABEL=deaktiviert step missing check-deaktiviert
	wp plugin activate woocommerce voucher-captain pass-captain form-captain affiliate-captain >/dev/null 2>&1
	wp transient delete _wc_activation_redirect >/dev/null 2>&1 || true # WP-CLI 3: sonst beendet Woos Einrichtungs-Umleitung den nächsten wp-Befehl still
	mkdir -p "$E2E_DIR/parked"; for p in voucher-captain pass-captain form-captain affiliate-captain; do mv "$PL/$p" "$E2E_DIR/parked/"; done
	E2E_PHASE=check E2E_LABEL=fehlt step missing check-fehlt
	curl -s -o /dev/null -w "Startseite ohne Suite-Ordner: HTTP %{http_code}\n" "$E2E_URL/" | tee -a "$OUT"
	for p in voucher-captain pass-captain form-captain affiliate-captain; do mv "$E2E_DIR/parked/$p" "$PL/"; done
	E2E_PHASE=resume step missing resume
}

pro() {
	# Nur Pro neu bauen und in die Instanz kopieren (Arbeitsstand von $E2E_PRO_SRC), Basis-Snapshot bleibt.
	rm -rf "$E2E_DIR/dist"
	( cd "$E2E_PRO_SRC" && php build/build.php --addon=review-captain-pro --out="$E2E_DIR/dist" ) >"$E2E_DIR/pro-build.log" 2>&1 || { cat "$E2E_DIR/pro-build.log"; exit 1; }
	rm -rf "$PL/review-captain-pro"; ( cd "$PL" && unzip -q "$E2E_DIR"/dist/review-captain-pro-*.zip )
	lower_php_min
	# Laufender php -S behält sonst alten Opcode-Cache der ersetzten Dateien.
	pkill -f "S 127.0.0.1:$E2E_PORT" 2>/dev/null; sleep 1; server_start
	echo "Pro: $(cd "$E2E_PRO_SRC" && git rev-parse --short HEAD)$(cd "$E2E_PRO_SRC" && git diff --quiet || echo ' + Arbeitsstand')"
}

case "${1:-run}" in
	setup) setup ;;
	run) shift; run "$@" ;;
	pro) pro ;;
	*) echo "Aufruf: $0 setup|run|pro"; exit 2 ;;
esac
