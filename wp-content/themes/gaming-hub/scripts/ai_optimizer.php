<?php
/**
 * CLI: EcoFlow AI daily optimizer (Gemini → strategy_config.json + mail).
 *
 * Usage:
 *   docker exec gaming-site-wp php /var/www/html/wp-content/themes/gaming-hub/scripts/ai_optimizer.php
 *   … --dry-run
 *   … --skip-gemini   (heuristic plan; for offline / API-key-less tests)
 *
 * Cron example (daily ~20:30 JST):
 *   30 20 * * * docker exec gaming-site-wp php …/scripts/ai_optimizer.php
 *
 * @package Gaming_Hub
 */

if ( php_sapi_name() !== 'cli' ) {
	exit( 1 );
}

require '/var/www/html/wp-load.php';

if ( ! function_exists( 'gaming_hub_ai_optimizer_run' ) ) {
	fwrite( STDERR, "ai optimizer not loaded\n" );
	exit( 1 );
}

$dry         = in_array( '--dry-run', $argv, true );
$skip_gemini = in_array( '--skip-gemini', $argv, true );

$out = gaming_hub_ai_optimizer_run( $dry, $skip_gemini );
fwrite( STDOUT, wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n" );
exit( ! empty( $out['ok'] ) ? 0 : 1 );
