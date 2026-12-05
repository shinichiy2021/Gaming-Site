<?php
/**
 * EcoFlow AI daily optimizer — Gemini Structured Outputs → strategy_config.json.
 *
 * Collects 7–14d energy history, Open-Meteo Tajimi irradiance, and Looop
 * tomorrow 48-slot prices; asks Gemini for next-day control params; validates
 * strictly; atomically writes strategy_config.json; emails shinichi.y2020@gmail.com.
 *
 * Does NOT rewrite live PHP controllers. Hard pack limits (maxChg 100% /
 * minDsg 5%) are never included in the JSON.
 *
 * CLI: wp-content/themes/gaming-hub/scripts/ai_optimizer.php
 *
 * @package Gaming_Hub
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Only recipient for optimizer mail. */
define( 'GAMING_HUB_AI_OPTIMIZER_MAIL_TO', 'shinichi.y2020@gmail.com' );

/**
 * Gemini model id (override with GEMINI_MODEL).
 * New AI Studio keys reject gemini-2.5-flash; prefer 3.5 flash-lite.
 */
function gaming_hub_ai_optimizer_gemini_model() {
	$env = getenv( 'GEMINI_MODEL' );
	if ( is_string( $env ) && '' !== trim( $env ) ) {
		return trim( $env );
	}

	return 'gemini-3.5-flash-lite';
}

/**
 * Gemini generateContent URL (key appended at call time).
 */
function gaming_hub_ai_optimizer_gemini_url() {
	$model = rawurlencode( gaming_hub_ai_optimizer_gemini_model() );

	return 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';
}

/**
 * Absolute path to strategy_config.json (ecoflow-cache).
 */
function gaming_hub_ai_optimizer_config_path() {
	$dir = function_exists( 'gaming_hub_ecoflow_bridge_cache_dir' )
		? gaming_hub_ecoflow_bridge_cache_dir()
		: ( WP_CONTENT_DIR . '/ecoflow-cache' );

	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}

	return trailingslashit( $dir ) . 'strategy_config.json';
}

/**
 * Directory for ai_insights_YYYY-MM.jsonl.
 */
function gaming_hub_ai_optimizer_logs_dir() {
	$dir = function_exists( 'gaming_hub_ecoflow_bridge_cache_dir' )
		? trailingslashit( gaming_hub_ecoflow_bridge_cache_dir() ) . 'logs'
		: ( WP_CONTENT_DIR . '/ecoflow-cache/logs' );

	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}

	return $dir;
}

/**
 * Default strategy when no prior file exists (matches current hard-coded windows).
 *
 * @param string $target_date Y-m-d tomorrow.
 * @return array<string, mixed>
 */
function gaming_hub_ai_optimizer_default_config( $target_date = '' ) {
	$target = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $target_date )
		? (string) $target_date
		: wp_date( 'Y-m-d', strtotime( '+1 day' ) );

	return array(
		'target_date'             => $target,
		'updated_at'              => wp_date( 'c' ),
		'location'                => 'Tajimi, Gifu',
		'forecast_pv_kwh'         => 0.0,
		'afternoon_pv_kwh'        => 0.0,
		'price_spread'            => 0.0,
		'price_spread_threshold'  => 15.0,
		'ai_reasoning'            => '初期デフォルト設定（AI未実行）。Pro 13:30–15:00 補充電 / 15:00–22:00 ピーク放電、Delta 最安3時間充電。',
		'pro'                     => array(
			'charge_start' => '13:30',
			'charge_end'   => '15:00',
			'target_soc'   => 80,
			'peak_start'   => '15:00',
			'peak_end'     => '22:00',
		),
		'd1500'                   => array(
			'charge_hours' => 3,
			'target_soc'   => 100,
			'peak_start'   => '15:00',
			'peak_end'     => '22:00',
		),
	);
}

/**
 * Read existing strategy_config.json or null.
 *
 * @return array<string, mixed>|null
 */
function gaming_hub_ai_optimizer_read_config() {
	$path = gaming_hub_ai_optimizer_config_path();
	if ( ! is_readable( $path ) ) {
		return null;
	}

	$raw = file_get_contents( $path );
	if ( false === $raw || '' === trim( $raw ) ) {
		return null;
	}

	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : null;
}

/**
 * Atomically write strategy_config.json via temp + rename.
 *
 * @param array<string, mixed> $config Validated config.
 * @return true|WP_Error
 */
function gaming_hub_ai_optimizer_write_config_atomic( array $config ) {
	$path = gaming_hub_ai_optimizer_config_path();
	$dir  = dirname( $path );
	if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
		return new WP_Error( 'ai_opt_mkdir', 'Cannot create ecoflow-cache directory.' );
	}

	$json = wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( ! is_string( $json ) || '' === $json ) {
		return new WP_Error( 'ai_opt_encode', 'Failed to encode strategy_config.json.' );
	}

	$tmp = $path . '.' . uniqid( 'tmp_', true );
	if ( false === file_put_contents( $tmp, $json . "\n", LOCK_EX ) ) {
		return new WP_Error( 'ai_opt_write', 'Failed to write temporary strategy_config.' );
	}

	if ( ! rename( $tmp, $path ) ) {
		@unlink( $tmp );
		return new WP_Error( 'ai_opt_rename', 'Failed to rename strategy_config into place.' );
	}

	return true;
}

/**
 * Append one JSONL insight line.
 *
 * @param array<string, mixed> $row Insight row.
 */
function gaming_hub_ai_optimizer_append_insight( array $row ) {
	$ym   = wp_date( 'Y-m' );
	$path = trailingslashit( gaming_hub_ai_optimizer_logs_dir() ) . 'ai_insights_' . $ym . '.jsonl';
	$line = wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( ! is_string( $line ) ) {
		return;
	}
	file_put_contents( $path, $line . "\n", FILE_APPEND | LOCK_EX );
}

/**
 * HH:MM → minutes since midnight, or null.
 *
 * @param mixed $value Time string.
 * @return int|null
 */
function gaming_hub_ai_optimizer_parse_hhmm( $value ) {
	if ( ! is_string( $value ) || ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $m ) ) {
		return null;
	}
	return ( (int) $m[1] * 60 ) + (int) $m[2];
}

/**
 * Strict validation of Gemini / strategy JSON.
 * Rejects hard-limit keys; clamps ranges; requires start < end for time windows.
 *
 * @param mixed $data Raw decoded JSON.
 * @return array<string, mixed>|WP_Error
 */
function gaming_hub_ai_optimizer_validate_config( $data ) {
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'ai_opt_schema', 'Response is not a JSON object.' );
	}

	$forbidden = array( 'maxChgSoc', 'minDsgSoc', 'max_chg_soc', 'min_dsg_soc', 'hard_limit', 'maxChg', 'minDsg' );
	foreach ( $forbidden as $key ) {
		if ( array_key_exists( $key, $data )
			|| ( isset( $data['pro'] ) && is_array( $data['pro'] ) && array_key_exists( $key, $data['pro'] ) )
			|| ( isset( $data['d1500'] ) && is_array( $data['d1500'] ) && array_key_exists( $key, $data['d1500'] ) )
		) {
			return new WP_Error( 'ai_opt_forbidden', 'Response includes hard-limit field: ' . $key );
		}
	}

	$pro = isset( $data['pro'] ) && is_array( $data['pro'] ) ? $data['pro'] : null;
	$d15 = isset( $data['d1500'] ) && is_array( $data['d1500'] ) ? $data['d1500'] : null;
	if ( ! $pro || ! $d15 ) {
		return new WP_Error( 'ai_opt_schema', 'Missing pro or d1500 object.' );
	}

	$threshold = isset( $data['price_spread_threshold'] ) ? (float) $data['price_spread_threshold'] : null;
	if ( null === $threshold || $threshold < 10.0 || $threshold > 30.0 ) {
		return new WP_Error( 'ai_opt_threshold', 'price_spread_threshold must be 10.0–30.0.' );
	}

	$pro_soc = isset( $pro['target_soc'] ) ? (int) round( (float) $pro['target_soc'] ) : null;
	$d_soc   = isset( $d15['target_soc'] ) ? (int) round( (float) $d15['target_soc'] ) : null;
	if ( null === $pro_soc || $pro_soc < 70 || $pro_soc > 100 ) {
		return new WP_Error( 'ai_opt_soc', 'pro.target_soc must be 70–100.' );
	}
	if ( null === $d_soc || $d_soc < 70 || $d_soc > 100 ) {
		return new WP_Error( 'ai_opt_soc', 'd1500.target_soc must be 70–100.' );
	}

	$charge_hours = isset( $d15['charge_hours'] ) ? (int) round( (float) $d15['charge_hours'] ) : null;
	if ( null === $charge_hours || $charge_hours < 1 || $charge_hours > 5 ) {
		return new WP_Error( 'ai_opt_hours', 'd1500.charge_hours must be 1–5.' );
	}

	$time_pairs = array(
		array( 'pro', 'charge_start', 'charge_end' ),
		array( 'pro', 'peak_start', 'peak_end' ),
		array( 'd1500', 'peak_start', 'peak_end' ),
	);
	$times = array();
	foreach ( $time_pairs as $pair ) {
		$obj  = 'pro' === $pair[0] ? $pro : $d15;
		$start = gaming_hub_ai_optimizer_parse_hhmm( $obj[ $pair[1] ] ?? null );
		$end   = gaming_hub_ai_optimizer_parse_hhmm( $obj[ $pair[2] ] ?? null );
		if ( null === $start || null === $end || $start >= $end ) {
			return new WP_Error(
				'ai_opt_time',
				sprintf( '%s.%s / %s must be HH:MM with start < end.', $pair[0], $pair[1], $pair[2] )
			);
		}
		$times[ $pair[0] . '.' . $pair[1] ] = sprintf( '%02d:%02d', intdiv( $start, 60 ), $start % 60 );
		$times[ $pair[0] . '.' . $pair[2] ] = sprintf( '%02d:%02d', intdiv( $end, 60 ), $end % 60 );
	}

	$reasoning = isset( $data['ai_reasoning'] ) ? trim( (string) $data['ai_reasoning'] ) : '';
	if ( '' === $reasoning ) {
		return new WP_Error( 'ai_opt_reasoning', 'ai_reasoning is required.' );
	}
	// Soft length: allow slightly outside 200–400 but reject empty/tiny.
	if ( mb_strlen( $reasoning ) < 80 ) {
		return new WP_Error( 'ai_opt_reasoning', 'ai_reasoning too short.' );
	}
	if ( mb_strlen( $reasoning ) > 800 ) {
		$reasoning = mb_substr( $reasoning, 0, 800 );
	}

	$target_date = isset( $data['target_date'] ) ? (string) $data['target_date'] : wp_date( 'Y-m-d', strtotime( '+1 day' ) );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $target_date ) ) {
		$target_date = wp_date( 'Y-m-d', strtotime( '+1 day' ) );
	}

	return array(
		'target_date'            => $target_date,
		'updated_at'             => wp_date( 'c' ),
		'location'               => 'Tajimi, Gifu',
		'forecast_pv_kwh'        => round( max( 0.0, (float) ( $data['forecast_pv_kwh'] ?? 0 ) ), 2 ),
		'afternoon_pv_kwh'       => round( max( 0.0, (float) ( $data['afternoon_pv_kwh'] ?? 0 ) ), 2 ),
		'price_spread'           => round( max( 0.0, (float) ( $data['price_spread'] ?? 0 ) ), 2 ),
		'price_spread_threshold' => round( $threshold, 2 ),
		'ai_reasoning'           => $reasoning,
		'pro'                    => array(
			'charge_start' => $times['pro.charge_start'],
			'charge_end'   => $times['pro.charge_end'],
			'target_soc'   => $pro_soc,
			'peak_start'   => $times['pro.peak_start'],
			'peak_end'     => $times['pro.peak_end'],
		),
		'd1500'                  => array(
			'charge_hours' => $charge_hours,
			'target_soc'   => $d_soc,
			'peak_start'   => $times['d1500.peak_start'],
			'peak_end'     => $times['d1500.peak_end'],
		),
	);
}

/**
 * Collect daily history for the last N days (prefer 14, use what exists ≥1).
 *
 * @param int $days Lookback (7–14).
 * @return array{days: array<int, array<string, mixed>>, cumulative_loss_rate: float, sum_in_kwh: float, sum_loss_kwh: float}
 */
function gaming_hub_ai_optimizer_collect_history( $days = 14 ) {
	$days = max( 7, min( 14, (int) $days ) );
	$out  = array();
	$sum_in   = 0.0;
	$sum_loss = 0.0;

	for ( $i = $days; $i >= 1; $i-- ) {
		$date = wp_date( 'Y-m-d', strtotime( '-' . $i . ' day' ) );
		$ym   = substr( $date, 0, 7 );
		$log  = function_exists( 'gaming_hub_ecoflow_energy_month_days' )
			? gaming_hub_ecoflow_energy_month_days( $ym )
			: array();
		$row  = isset( $log[ $date ] ) && is_array( $log[ $date ] ) ? $log[ $date ] : null;
		if ( ! $row ) {
			continue;
		}

		$balance = gaming_hub_ecoflow_energy_day_balance( $row );
		$raw     = isset( $row['saved_yen'] ) && is_numeric( $row['saved_yen'] ) ? (float) $row['saved_yen'] : null;
		$display = gaming_hub_ecoflow_energy_display_enrich( $balance, $raw );

		$soc_pro   = null;
		$soc_delta = null;
		$hours     = is_array( $row['hours'] ?? null ) ? $row['hours'] : array();
		$h22       = isset( $hours[22] ) && is_array( $hours[22] ) ? $hours[22] : null;
		if ( $h22 ) {
			if ( isset( $h22['soc'] ) && is_numeric( $h22['soc'] ) ) {
				$soc_pro = round( (float) $h22['soc'], 1 );
			}
			if ( isset( $h22['delta_soc'] ) && is_numeric( $h22['delta_soc'] ) ) {
				$soc_delta = round( (float) $h22['delta_soc'], 1 );
			}
		}
		// Fallback: last known SOC at/before 22.
		if ( null === $soc_pro || null === $soc_delta ) {
			for ( $h = 22; $h >= 0; $h-- ) {
				$hr = isset( $hours[ $h ] ) && is_array( $hours[ $h ] ) ? $hours[ $h ] : null;
				if ( ! $hr ) {
					continue;
				}
				if ( null === $soc_pro && isset( $hr['soc'] ) && is_numeric( $hr['soc'] ) ) {
					$soc_pro = round( (float) $hr['soc'], 1 );
				}
				if ( null === $soc_delta && isset( $hr['delta_soc'] ) && is_numeric( $hr['delta_soc'] ) ) {
					$soc_delta = round( (float) $hr['delta_soc'], 1 );
				}
				if ( null !== $soc_pro && null !== $soc_delta ) {
					break;
				}
			}
		}

		$in_kwh   = null !== ( $balance['input_kwh'] ?? null ) ? (float) $balance['input_kwh'] : 0.0;
		$loss_kwh = null !== ( $balance['loss_kwh'] ?? null ) ? (float) $balance['loss_kwh'] : 0.0;
		$sum_in  += $in_kwh;
		$sum_loss += $loss_kwh;

		$out[] = array(
			'date'              => $date,
			'grid_in_kwh'       => $display['grid_in_kwh'],
			'pv_kwh'            => $balance['solar_kwh'],
			'out_kwh'           => $balance['output_kwh'],
			'store_kwh'         => $balance['stored_kwh'],
			'effective_save'    => $display['effective_saved_yen'],
			'saved_yen'         => $display['saved_yen'],
			'soc22_pro'         => $soc_pro,
			'soc22_delta'       => $soc_delta,
			'loss_kwh'          => $balance['loss_kwh'],
		);
	}

	$rate = function_exists( 'gaming_hub_ecoflow_energy_loss_rate' )
		? gaming_hub_ecoflow_energy_loss_rate( $sum_loss, $sum_in )
		: ( $sum_in > 0 ? round( ( $sum_loss / $sum_in ) * 100, 1 ) : 0.0 );

	return array(
		'days'                  => $out,
		'cumulative_loss_rate'  => (float) $rate,
		'sum_in_kwh'            => round( $sum_in, 2 ),
		'sum_loss_kwh'          => round( $sum_loss, 2 ),
	);
}

/**
 * Today's review metrics for the email body.
 *
 * @param array<string, mixed>|null $prior_config Yesterday's strategy (for PV forecast vs actual).
 * @return array<string, mixed>
 */
function gaming_hub_ai_optimizer_today_review( $prior_config = null ) {
	$today = wp_date( 'Y-m-d' );
	$ym    = substr( $today, 0, 7 );
	$log   = function_exists( 'gaming_hub_ecoflow_energy_month_days' )
		? gaming_hub_ecoflow_energy_month_days( $ym )
		: array();
	$row   = isset( $log[ $today ] ) && is_array( $log[ $today ] ) ? $log[ $today ] : null;

	$balance = gaming_hub_ecoflow_energy_day_balance( $row );
	$raw     = $row && isset( $row['saved_yen'] ) && is_numeric( $row['saved_yen'] ) ? (float) $row['saved_yen'] : null;
	$display = gaming_hub_ecoflow_energy_display_enrich( $balance, $raw );

	$pv_actual = null !== ( $balance['solar_kwh'] ?? null ) ? (float) $balance['solar_kwh'] : 0.0;
	$pv_pred   = null;
	if ( is_array( $prior_config ) && (string) ( $prior_config['target_date'] ?? '' ) === $today ) {
		$pv_pred = isset( $prior_config['forecast_pv_kwh'] ) ? (float) $prior_config['forecast_pv_kwh'] : null;
	}

	$ach = null;
	if ( null !== $pv_pred && $pv_pred > 0.01 ) {
		$ach = round( ( $pv_actual / $pv_pred ) * 100, 1 );
	}

	$peak_hours = range( 15, 21 );
	$peak       = function_exists( 'gaming_hub_ecoflow_selfpowered_sum_hours_actual' )
		? gaming_hub_ecoflow_selfpowered_sum_hours_actual( $today, $peak_hours )
		: array( 'out_kwh' => 0.0 );

	$soc_pro   = null;
	$soc_delta = null;
	$hours     = is_array( $row['hours'] ?? null ) ? $row['hours'] : array();
	for ( $h = 22; $h >= 0; $h-- ) {
		$hr = isset( $hours[ $h ] ) && is_array( $hours[ $h ] ) ? $hours[ $h ] : null;
		if ( ! $hr ) {
			continue;
		}
		if ( null === $soc_pro && isset( $hr['soc'] ) && is_numeric( $hr['soc'] ) ) {
			$soc_pro = (int) round( (float) $hr['soc'] );
		}
		if ( null === $soc_delta && isset( $hr['delta_soc'] ) && is_numeric( $hr['delta_soc'] ) ) {
			$soc_delta = (int) round( (float) $hr['delta_soc'] );
		}
		if ( null !== $soc_pro && null !== $soc_delta ) {
			break;
		}
	}

	return array(
		'date'           => $today,
		'pv_kwh'         => round( $pv_actual, 2 ),
		'pv_forecast'    => null !== $pv_pred ? round( $pv_pred, 2 ) : null,
		'pv_achievement' => $ach,
		'grid_in_kwh'    => null !== ( $display['grid_in_kwh'] ?? null ) ? round( (float) $display['grid_in_kwh'], 2 ) : 0.0,
		'peak_out_kwh'   => round( (float) ( $peak['out_kwh'] ?? 0 ), 2 ),
		'effective_save' => null !== ( $display['effective_saved_yen'] ?? null ) ? (int) round( (float) $display['effective_saved_yen'] ) : 0,
		'cashflow_save'  => null !== ( $display['saved_yen'] ?? null ) ? (int) round( (float) $display['saved_yen'] ) : 0,
		'soc22_pro'      => $soc_pro,
		'soc22_delta'    => $soc_delta,
	);
}

/**
 * Fetch Open-Meteo shortwave for Tajimi; compute day / afternoon PV kWh (1.5 kW × 0.75).
 *
 * @param string|null $target_date Y-m-d (default: tomorrow).
 * @return array{forecast_pv_kwh: float, afternoon_pv_kwh: float, target_date: string, hours: array<int, float>}|WP_Error
 */
function gaming_hub_ai_optimizer_fetch_pv_forecast( $target_date = null ) {
	$target = is_string( $target_date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $target_date )
		? $target_date
		: wp_date( 'Y-m-d', strtotime( '+1 day' ) );
	$bases  = function_exists( 'gaming_hub_tajimi_open_meteo_forecast_urls' )
		? gaming_hub_tajimi_open_meteo_forecast_urls()
		: array( 'https://api.open-meteo.com/v1/forecast', 'https://previous-runs-api.open-meteo.com/v1/forecast' );

	// Include past_days so same-day catch-up still sees today's irradiance curve.
	$query = array(
		'latitude'      => 35.3328,
		'longitude'     => 137.1286,
		'hourly'        => 'shortwave_radiation,cloud_cover',
		'timezone'      => 'Asia/Tokyo',
		'past_days'     => 1,
		'forecast_days' => 2,
	);

	$last_error = null;
	$body       = null;
	foreach ( $bases as $base ) {
		$url      = add_query_arg( $query, $base );
		$response = wp_remote_get( $url, array( 'timeout' => 12 ) );
		if ( is_wp_error( $response ) ) {
			$last_error = $response;
			continue;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$last_error = new WP_Error( 'open_meteo_http', 'Open-Meteo HTTP ' . $code );
			continue;
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || empty( $decoded['hourly']['time'] ) ) {
			$last_error = new WP_Error( 'open_meteo_invalid', 'Open-Meteo response invalid.' );
			continue;
		}
		$body = $decoded;
		break;
	}

	if ( ! is_array( $body ) ) {
		return $last_error instanceof WP_Error
			? $last_error
			: new WP_Error( 'open_meteo_unreachable', 'Open-Meteo unreachable.' );
	}

	$times = $body['hourly']['time'];
	$sw    = $body['hourly']['shortwave_radiation'] ?? array();
	$day_sum = 0.0;
	$pm_sum  = 0.0;
	$hours   = array();

	foreach ( $times as $i => $ts ) {
		if ( ! is_string( $ts ) || 0 !== strpos( $ts, $target ) ) {
			continue;
		}
		$hour = (int) substr( $ts, 11, 2 );
		if ( $hour < 6 || $hour > 17 ) {
			continue;
		}
		$w = isset( $sw[ $i ] ) && is_numeric( $sw[ $i ] ) ? max( 0.0, (float) $sw[ $i ] ) : 0.0;
		$hours[ $hour ] = $w;
		if ( $hour >= 6 && $hour <= 17 ) {
			$day_sum += $w;
		}
		if ( $hour >= 13 && $hour <= 16 ) {
			$pm_sum += $w;
		}
	}

	// (Σ W/m² / 1000) * 1.5 kW * 0.75 PR — per user formula.
	$day_kwh = round( ( $day_sum / 1000.0 ) * 1.5 * 0.75, 2 );
	$pm_kwh  = round( ( $pm_sum / 1000.0 ) * 1.5 * 0.75, 2 );

	return array(
		'forecast_pv_kwh'  => $day_kwh,
		'afternoon_pv_kwh' => $pm_kwh,
		'target_date'      => $target,
		'hours'            => $hours,
	);
}

/**
 * Looop 48-slot price stats for a plan day + breakeven spread.
 * Prefers tomorrow; when unpublished (common before ~evening), falls back to today.
 *
 * @param float $cumulative_loss_rate Loss % from history.
 * @return array<string, mixed>|WP_Error
 */
function gaming_hub_ai_optimizer_looop_tomorrow( $cumulative_loss_rate ) {
	$forecast = gaming_hub_get_looop_forecast( true );
	if ( is_wp_error( $forecast ) ) {
		return $forecast;
	}

	$today    = wp_date( 'Y-m-d' );
	$tomorrow = wp_date( 'Y-m-d', strtotime( '+1 day' ) );

	$tomorrow_slots = array();
	if ( ! empty( $forecast['days']['tomorrow']['slots'] ) && is_array( $forecast['days']['tomorrow']['slots'] ) ) {
		$tomorrow_slots = $forecast['days']['tomorrow']['slots'];
	} elseif ( ! empty( $forecast['tomorrow']['slots'] ) && is_array( $forecast['tomorrow']['slots'] ) ) {
		$tomorrow_slots = $forecast['tomorrow']['slots'];
	}
	if ( empty( $tomorrow_slots ) ) {
		$raw = gaming_hub_ai_optimizer_looop_tomorrow_slots_raw();
		if ( ! is_wp_error( $raw ) && ! empty( $raw ) ) {
			$tomorrow_slots = $raw;
		}
	}

	$today_slots = array();
	if ( ! empty( $forecast['days']['today']['slots'] ) && is_array( $forecast['days']['today']['slots'] ) ) {
		$today_slots = $forecast['days']['today']['slots'];
	}

	$slot_source = 'tomorrow';
	$target_date = $tomorrow;
	$slots       = $tomorrow_slots;
	if ( count( $tomorrow_slots ) < 10 ) {
		// Morning / pre-publish: plan for today so the dashboard is not stuck on defaults.
		if ( count( $today_slots ) >= 10 ) {
			$slots       = $today_slots;
			$target_date = $today;
			$slot_source = 'today_fallback';
		} else {
			return new WP_Error( 'looop_no_slots', 'Looop slots unavailable for today and tomorrow.' );
		}
	}

	$prices  = array();
	$daytime = array();
	foreach ( $slots as $slot ) {
		if ( ! is_array( $slot ) ) {
			continue;
		}
		$p = isset( $slot['total_price'] ) ? (float) $slot['total_price'] : null;
		if ( null === $p || $p <= 0 ) {
			continue;
		}
		$prices[] = $p;
		$h        = isset( $slot['hour'] ) ? (int) $slot['hour'] : null;
		if ( null === $h && ! empty( $slot['datetime'] ) ) {
			$h = (int) substr( (string) $slot['datetime'], 11, 2 );
		}
		if ( null !== $h && $h >= 10 && $h <= 14 ) {
			$daytime[] = $p;
		}
	}

	if ( count( $prices ) < 10 ) {
		return new WP_Error( 'looop_sparse', 'Looop price slots too sparse (' . count( $prices ) . ').' );
	}

	$min         = min( $prices );
	$max         = max( $prices );
	$spread      = round( $max - $min, 2 );
	$avg_daytime = ! empty( $daytime )
		? round( array_sum( $daytime ) / count( $daytime ), 2 )
		: round( array_sum( $prices ) / count( $prices ), 2 );

	$loss      = max( 0.0, (float) $cumulative_loss_rate );
	$breakeven = round(
		$avg_daytime * ( ( 1.0 / max( 0.5, 1.0 - ( $loss / 100.0 ) ) ) - 1.0 ),
		2
	);

	$cheap_window = gaming_hub_ai_optimizer_cheapest_window( $slots, 5, 6 ); // 2.5–3.0 h

	return array(
		'target_date'       => $target_date,
		'slot_source'       => $slot_source,
		'slot_count'        => count( $prices ),
		'min_price'         => round( $min, 2 ),
		'max_price'         => round( $max, 2 ),
		'price_spread'      => $spread,
		'avg_daytime_price' => $avg_daytime,
		'breakeven_spread'  => $breakeven,
		'cheapest_window'   => $cheap_window,
		'slots_sample'      => array_slice(
			array_map(
				static function ( $s ) {
					return array(
						'time'  => $s['datetime'] ?? ( ( $s['hour'] ?? '?' ) . ':' . sprintf( '%02d', $s['minute'] ?? 0 ) ),
						'price' => round( (float) ( $s['total_price'] ?? 0 ), 2 ),
					);
				},
				$slots
			),
			0,
			48
		),
	);
}

/**
 * Pull tomorrow slots via Gaming_Hub_Looop_Api internals / forecast rebuild.
 *
 * @return array<int, array<string, mixed>>|WP_Error
 */
function gaming_hub_ai_optimizer_looop_tomorrow_slots_raw() {
	if ( ! class_exists( 'Gaming_Hub_Looop_Api' ) ) {
		return new WP_Error( 'looop_missing', 'Looop API class missing.' );
	}

	$api = new Gaming_Hub_Looop_Api();
	// Prefer public get_forecast then reflect private days if exposed.
	$forecast = $api->get_forecast( true );
	if ( is_wp_error( $forecast ) ) {
		return $forecast;
	}

	// Newer payloads may include tomorrow at top after we patch — try reflection on cached body.
	if ( ! empty( $forecast['tomorrow']['slots'] ) && is_array( $forecast['tomorrow']['slots'] ) ) {
		return $forecast['tomorrow']['slots'];
	}

	// Rebuild from CSV the same way the class does.
	if ( ! method_exists( $api, 'get_forecast' ) ) {
		return new WP_Error( 'looop_no_method', 'Cannot fetch Looop forecast.' );
	}

	// Use reflection to call private fetch + build if tomorrow isn't exposed.
	try {
		$ref = new ReflectionClass( $api );
		if ( $ref->hasMethod( 'fetch_chubu_slots' ) && $ref->hasMethod( 'build_forecast_payload' ) ) {
			$fetch = $ref->getMethod( 'fetch_chubu_slots' );
			$fetch->setAccessible( true );
			$slots = $fetch->invoke( $api );
			if ( is_wp_error( $slots ) ) {
				return $slots;
			}
			$build = $ref->getMethod( 'build_forecast_payload' );
			$build->setAccessible( true );
			// build_forecast_payload returns public fields without tomorrow — call build_day_data.
			if ( $ref->hasMethod( 'build_day_data' ) ) {
				$by_date = array();
				foreach ( $slots as $slot ) {
					$d = $slot['date'] ?? substr( (string) ( $slot['datetime'] ?? '' ), 0, 10 );
					if ( ! isset( $by_date[ $d ] ) ) {
						$by_date[ $d ] = array();
					}
					$by_date[ $d ][] = $slot;
				}
				$tomorrow = wp_date( 'Y-m-d', strtotime( '+1 day' ) );
				$day_fn   = $ref->getMethod( 'build_day_data' );
				$day_fn->setAccessible( true );
				$is_hol = $ref->hasMethod( 'is_weekend_or_holiday' )
					? $ref->getMethod( 'is_weekend_or_holiday' )
					: null;
				if ( $is_hol ) {
					$is_hol->setAccessible( true );
				}
				$holiday = $is_hol ? (bool) $is_hol->invoke( $api, $tomorrow ) : false;
				$day     = $day_fn->invoke( $api, $tomorrow, $by_date, $slots, $holiday );
				if ( is_array( $day ) && ! empty( $day['slots'] ) ) {
					return $day['slots'];
				}
			}
		}
	} catch ( ReflectionException $e ) {
		return new WP_Error( 'looop_reflect', $e->getMessage() );
	}

	return new WP_Error( 'looop_no_tomorrow', 'Could not resolve tomorrow Looop slots.' );
}

/**
 * Cheapest contiguous half-hour window (default 5–6 slots = 2.5–3 h).
 *
 * @param array<int, array<string, mixed>> $slots Day slots.
 * @param int                              $min_n Min half-hour slots.
 * @param int                              $max_n Max half-hour slots.
 * @return array{start: string, end: string, hours: float, avg: float}|null
 */
function gaming_hub_ai_optimizer_cheapest_window( array $slots, $min_n = 5, $max_n = 6 ) {
	$seq = array();
	foreach ( $slots as $slot ) {
		if ( ! is_array( $slot ) || ! isset( $slot['total_price'] ) ) {
			continue;
		}
		$dt = (string) ( $slot['datetime'] ?? '' );
		if ( '' === $dt && isset( $slot['hour'] ) ) {
			$dt = sprintf( '1970-01-01 %02d:%02d:00', (int) $slot['hour'], (int) ( $slot['minute'] ?? 0 ) );
		}
		$seq[] = array(
			'dt'    => $dt,
			'price' => (float) $slot['total_price'],
			'label' => substr( $dt, 11, 5 ),
		);
	}
	$n = count( $seq );
	if ( $n < $min_n ) {
		return null;
	}

	$best = null;
	for ( $len = $min_n; $len <= $max_n; $len++ ) {
		for ( $i = 0; $i <= $n - $len; $i++ ) {
			$sum = 0.0;
			for ( $j = 0; $j < $len; $j++ ) {
				$sum += $seq[ $i + $j ]['price'];
			}
			$avg = $sum / $len;
			if ( null === $best || $avg < $best['avg'] ) {
				$end_idx = $i + $len - 1;
				$end_lbl = $seq[ $end_idx ]['label'];
				// End is exclusive +30m for display.
				$end_m = gaming_hub_ai_optimizer_parse_hhmm( $end_lbl );
				if ( null !== $end_m ) {
					$end_m += 30;
					if ( $end_m >= 24 * 60 ) {
						$end_m = ( 24 * 60 ) - 1;
					}
					$end_lbl = sprintf( '%02d:%02d', intdiv( $end_m, 60 ), $end_m % 60 );
				}
				$best = array(
					'start' => $seq[ $i ]['label'],
					'end'   => $end_lbl,
					'hours' => round( $len * 0.5, 1 ),
					'avg'   => round( $avg, 2 ),
				);
			}
		}
	}

	return $best;
}

/**
 * Gemini responseSchema for Structured Outputs.
 *
 * @return array<string, mixed>
 */
function gaming_hub_ai_optimizer_response_schema() {
	$time = array(
		'type'        => 'STRING',
		'description' => 'HH:MM 24h Asia/Tokyo',
	);
	$soc  = array(
		'type'        => 'INTEGER',
		'description' => 'Target SOC percent 70-100',
	);

	return array(
		'type'       => 'OBJECT',
		'properties' => array(
			'target_date'            => array( 'type' => 'STRING' ),
			'updated_at'             => array( 'type' => 'STRING' ),
			'location'               => array( 'type' => 'STRING' ),
			'forecast_pv_kwh'        => array( 'type' => 'NUMBER' ),
			'afternoon_pv_kwh'       => array( 'type' => 'NUMBER' ),
			'price_spread'           => array( 'type' => 'NUMBER' ),
			'price_spread_threshold' => array( 'type' => 'NUMBER' ),
			'ai_reasoning'           => array(
				'type'        => 'STRING',
				'description' => 'Japanese reasoning 200-400 chars',
			),
			'pro'                    => array(
				'type'       => 'OBJECT',
				'properties' => array(
					'charge_start' => $time,
					'charge_end'   => $time,
					'target_soc'   => $soc,
					'peak_start'   => $time,
					'peak_end'     => $time,
				),
				'required'   => array( 'charge_start', 'charge_end', 'target_soc', 'peak_start', 'peak_end' ),
			),
			'd1500'                  => array(
				'type'       => 'OBJECT',
				'properties' => array(
					'charge_hours' => array( 'type' => 'INTEGER' ),
					'target_soc'   => $soc,
					'peak_start'   => $time,
					'peak_end'     => $time,
				),
				'required'   => array( 'charge_hours', 'target_soc', 'peak_start', 'peak_end' ),
			),
		),
		'required'   => array(
			'target_date',
			'location',
			'forecast_pv_kwh',
			'afternoon_pv_kwh',
			'price_spread',
			'price_spread_threshold',
			'ai_reasoning',
			'pro',
			'd1500',
		),
	);
}

/**
 * Build Gemini user prompt from collected context.
 *
 * @param array<string, mixed> $ctx Context bundle.
 */
function gaming_hub_ai_optimizer_build_prompt( array $ctx ) {
	$history_json = wp_json_encode( $ctx['history']['days'] ?? array(), JSON_UNESCAPED_UNICODE );
	$looop_json   = wp_json_encode(
		array(
			'min'              => $ctx['looop']['min_price'] ?? null,
			'max'              => $ctx['looop']['max_price'] ?? null,
			'spread'           => $ctx['looop']['price_spread'] ?? null,
			'avg_daytime'      => $ctx['looop']['avg_daytime_price'] ?? null,
			'breakeven_spread' => $ctx['looop']['breakeven_spread'] ?? null,
			'cheapest_window'  => $ctx['looop']['cheapest_window'] ?? null,
			'slots'            => $ctx['looop']['slots_sample'] ?? array(),
		),
		JSON_UNESCAPED_UNICODE
	);

	$pv_day = (float) ( $ctx['pv']['forecast_pv_kwh'] ?? 0 );
	$pv_pm  = (float) ( $ctx['pv']['afternoon_pv_kwh'] ?? 0 );
	$loss   = (float) ( $ctx['history']['cumulative_loss_rate'] ?? 0 );
	$be     = (float) ( $ctx['looop']['breakeven_spread'] ?? 0 );
	$target = (string) ( $ctx['pv']['target_date'] ?? wp_date( 'Y-m-d', strtotime( '+1 day' ) ) );

	$soc22_note = '';
	$high_soc   = 0;
	$total      = 0;
	foreach ( $ctx['history']['days'] ?? array() as $d ) {
		if ( isset( $d['soc22_pro'] ) && is_numeric( $d['soc22_pro'] ) ) {
			$total++;
			if ( (float) $d['soc22_pro'] >= 15 ) {
				$high_soc++;
			}
		}
	}
	if ( $total > 0 && ( $high_soc / $total ) >= 0.5 ) {
		$soc22_note = '過去実績で22:00残SOCが15%以上余る傾向あり → peak_start を 14:30 等へ前倒し検討。';
	}

	return <<<PROMPT
あなたは岐阜県多治見市の家庭用蓄電池（EcoFlow DELTA 3 Pro + DELTA 3 1500）の翌日運転計画オプティマイザです。
ハード充電上限100%・放電下限5%は変更禁止（JSONに含めない）。制御PHPは書き換えず、パラメータのみ返す。

【対象日】{$target}
【場所】Tajimi, Gifu
【累計ロス率】{$loss} %
【損益分岐単価差 breakeven_spread】{$be} 円
【翌日予想PV】1日 {$pv_day} kWh / 午後(13-16時) {$pv_pm} kWh
【注記】{$soc22_note}

【判断ルール】
1) price_spread_threshold = breakeven_spread + 安全マージン 5.0〜8.0円。必ず 10.0〜30.0 の範囲。
2) 天候・PV別:
   - 晴天・高PV（1日≥3.5 kWh または 午後≥0.8 kWh）: pro.target_soc=80〜85、pro.charge_start=13:30〜14:00、charge_endは開始より後（目安15:00前後）。
   - 薄曇り・中PV（1.5〜3.4 kWh）: pro.target_soc≈90、pro.charge_start=13:30。
   - 雨天・低PV（1日<1.5 または 午後<0.3）: 13:30固定にせず、翌日48コマで最安の連続2.5〜3時間へ Pro 充電帯を前倒し。pro.target_soc=95〜100。
3) d1500.charge_hours は 1〜5（通常3）。d1500.target_soc は 70〜100（通常100に近い）。
4) peak_end は通常 22:00。peak_start は通常 15:00、残SOC余り傾向なら前倒し。
5) ai_reasoning は日本語200〜400文字。変更理由を具体的に。
6) forecast_pv_kwh / afternoon_pv_kwh / price_spread は入力値をそのまま反映。
7) location は必ず "Tajimi, Gifu"。updated_at は ISO8601。

【過去実績（直近）】
{$history_json}

【翌日Looop単価】
{$looop_json}
PROMPT;
}

/**
 * Call Gemini generateContent with JSON schema.
 *
 * @param string               $prompt User prompt.
 * @param array<string, mixed> $ctx    Context (for echoing numeric fields if model omits).
 * @return array<string, mixed>|WP_Error
 */
function gaming_hub_ai_optimizer_call_gemini( $prompt, array $ctx ) {
	$key = getenv( 'GEMINI_API_KEY' );
	if ( ! is_string( $key ) || '' === trim( $key ) ) {
		return new WP_Error( 'gemini_no_key', 'GEMINI_API_KEY is not set.' );
	}

	$url  = gaming_hub_ai_optimizer_gemini_url() . '?key=' . rawurlencode( trim( $key ) );
	$body = array(
		'contents'         => array(
			array(
				'role'  => 'user',
				'parts' => array(
					array( 'text' => $prompt ),
				),
			),
		),
		'generationConfig' => array(
			'temperature'        => 0.2,
			'responseMimeType'   => 'application/json',
			'responseSchema'     => gaming_hub_ai_optimizer_response_schema(),
		),
	);

	$response = wp_remote_post(
		$url,
		array(
			'timeout' => 90,
			'headers' => array(
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$raw  = wp_remote_retrieve_body( $response );
	if ( $code < 200 || $code >= 300 ) {
		return new WP_Error( 'gemini_http', 'Gemini HTTP ' . $code . ': ' . mb_substr( (string) $raw, 0, 400 ) );
	}

	$decoded = json_decode( $raw, true );
	if ( ! is_array( $decoded ) ) {
		return new WP_Error( 'gemini_decode', 'Gemini response not JSON.' );
	}

	$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
	if ( ! is_string( $text ) || '' === trim( $text ) ) {
		$block = $decoded['promptFeedback']['blockReason'] ?? ( $decoded['candidates'][0]['finishReason'] ?? 'empty' );
		return new WP_Error( 'gemini_empty', 'Gemini returned no content (' . $block . ').' );
	}

	$json = json_decode( $text, true );
	if ( ! is_array( $json ) ) {
		return new WP_Error( 'gemini_json', 'Gemini text is not valid JSON.' );
	}

	// Fill numeric fields from measured context if model drifts.
	$json['forecast_pv_kwh']  = (float) ( $ctx['pv']['forecast_pv_kwh'] ?? $json['forecast_pv_kwh'] ?? 0 );
	$json['afternoon_pv_kwh'] = (float) ( $ctx['pv']['afternoon_pv_kwh'] ?? $json['afternoon_pv_kwh'] ?? 0 );
	$json['price_spread']     = (float) ( $ctx['looop']['price_spread'] ?? $json['price_spread'] ?? 0 );
	$json['location']         = 'Tajimi, Gifu';
	$json['target_date']      = (string) ( $ctx['pv']['target_date'] ?? $json['target_date'] ?? '' );

	return $json;
}

/**
 * Send UTF-8 Japanese mail via mb_send_mail. Never throws; returns bool.
 *
 * @param string $subject Subject.
 * @param string $body    Body.
 */
function gaming_hub_ai_optimizer_send_mail( $subject, $body ) {
	$to = GAMING_HUB_AI_OPTIMIZER_MAIL_TO;
	if ( ! function_exists( 'mb_send_mail' ) ) {
		error_log( '[ai_optimizer] mb_send_mail unavailable; skip mail to ' . $to );
		return false;
	}

	mb_language( 'Japanese' );
	mb_internal_encoding( 'UTF-8' );

	$headers = 'From: EcoFlow AI Optimizer <noreply@shinichiy-gaming-hub.com>';
	try {
		return (bool) mb_send_mail( $to, $subject, $body, $headers );
	} catch ( Throwable $e ) {
		error_log( '[ai_optimizer] mail failed: ' . $e->getMessage() );
		return false;
	}
}

/**
 * Format success email body.
 *
 * @param array<string, mixed> $review Today review.
 * @param array<string, mixed> $config Validated next-day config.
 * @param array<string, mixed> $looop  Looop stats.
 */
function gaming_hub_ai_optimizer_format_success_mail( array $review, array $config, array $looop ) {
	$today  = $review['date'] ?? wp_date( 'Y-m-d' );
	$target = $config['target_date'] ?? wp_date( 'Y-m-d', strtotime( '+1 day' ) );
	$pv_f   = $review['pv_forecast'];
	$ach    = $review['pv_achievement'];
	$pv_line = sprintf(
		'・PV発電：%.2f kWh（AI予測: %s / 達成率 %s）',
		(float) ( $review['pv_kwh'] ?? 0 ),
		null !== $pv_f ? sprintf( '%.2f kWh', $pv_f ) : '—',
		null !== $ach ? sprintf( '%.1f%%', $ach ) : '—'
	);

	$pro  = $config['pro'];
	$d15  = $config['d1500'];
	$eff  = (int) ( $review['effective_save'] ?? 0 );
	$cash = (int) ( $review['cashflow_save'] ?? 0 );
	$sign = static function ( $n ) {
		return ( $n >= 0 ? '+' : '' ) . $n;
	};

	$soc_pro = $review['soc22_pro'];
	$soc_d   = $review['soc22_delta'];

	$body  = "【EcoFlow AI最適化】{$today} 実績＆明日の運転計画\n\n";
	$body .= "■ 本日の実績振り返り（{$today}）\n";
	$body .= $pv_line . "\n";
	$body .= sprintf(
		"・Grid買電：%.2f kWh / ピーク放電：%.2f kWh\n",
		(float) ( $review['grid_in_kwh'] ?? 0 ),
		(float) ( $review['peak_out_kwh'] ?? 0 )
	);
	$body .= sprintf(
		"・実質SAVE：%s 円（キャッシュフロー: %s 円）\n",
		$sign( $eff ),
		$sign( $cash )
	);
	$body .= sprintf(
		"・22:00時点 残SOC：Pro %s%% / 1500 %s%%\n\n",
		null !== $soc_pro ? (string) $soc_pro : '—',
		null !== $soc_d ? (string) $soc_d : '—'
	);

	$body .= "■ 明日のAI最適運転計画（{$target}）\n";
	$body .= sprintf(
		"・多治見市 予想PV：%.2f kWh（午後予想: %.2f kWh）\n",
		(float) ( $config['forecast_pv_kwh'] ?? 0 ),
		(float) ( $config['afternoon_pv_kwh'] ?? 0 )
	);
	$body .= sprintf(
		"・Looop想定単価差：%.1f 円（判定しきい値: %.1f 円）\n",
		(float) ( $config['price_spread'] ?? ( $looop['price_spread'] ?? 0 ) ),
		(float) ( $config['price_spread_threshold'] ?? 0 )
	);
	$body .= sprintf(
		"・DELTA 3 Pro：補充電 %s〜%s（目標 %d%%） / 放電 %s〜%s\n",
		$pro['charge_start'],
		$pro['charge_end'],
		(int) $pro['target_soc'],
		$pro['peak_start'],
		$pro['peak_end']
	);
	$body .= sprintf(
		"・DELTA 3 1500：最安 %d時間充電（目標 %d%%） / 放電 %s〜%s\n\n",
		(int) $d15['charge_hours'],
		(int) $d15['target_soc'],
		$d15['peak_start'],
		$d15['peak_end']
	);

	$body .= "■ AI考察・変更理由\n";
	$body .= (string) ( $config['ai_reasoning'] ?? '' ) . "\n";

	return $body;
}

/**
 * Main optimizer run.
 *
 * @param bool $dry_run If true, skip write/mail (still call Gemini unless --skip-gemini).
 * @param bool $skip_gemini Use heuristic local plan without Gemini (for offline tests).
 * @return array<string, mixed>
 */
function gaming_hub_ai_optimizer_run( $dry_run = false, $skip_gemini = false ) {
	$started = microtime( true );
	$prior   = gaming_hub_ai_optimizer_read_config();
	$target  = wp_date( 'Y-m-d', strtotime( '+1 day' ) );
	$result  = array(
		'ok'          => false,
		'updated'     => false,
		'target_date' => $target,
		'dry_run'     => (bool) $dry_run,
		'error'       => null,
		'config'      => null,
		'mail'        => null,
	);

	$history = gaming_hub_ai_optimizer_collect_history( 14 );
	$review  = gaming_hub_ai_optimizer_today_review( $prior );

	// Resolve plan day from Looop availability first (tomorrow, else today catch-up).
	$looop = gaming_hub_ai_optimizer_looop_tomorrow( (float) $history['cumulative_loss_rate'] );
	if ( is_wp_error( $looop ) ) {
		return gaming_hub_ai_optimizer_fail( $result, $prior, $review, $looop->get_error_message(), $dry_run );
	}

	$target                 = (string) ( $looop['target_date'] ?? $target );
	$result['target_date']  = $target;

	$pv = gaming_hub_ai_optimizer_fetch_pv_forecast( $target );
	if ( is_wp_error( $pv ) ) {
		return gaming_hub_ai_optimizer_fail( $result, $prior, $review, $pv->get_error_message(), $dry_run );
	}
	$pv['target_date'] = $target;

	$ctx = array(
		'history' => $history,
		'pv'      => $pv,
		'looop'   => $looop,
		'review'  => $review,
	);

	if ( $skip_gemini ) {
		$raw = gaming_hub_ai_optimizer_heuristic_plan( $ctx );
	} else {
		$prompt = gaming_hub_ai_optimizer_build_prompt( $ctx );
		$raw    = gaming_hub_ai_optimizer_call_gemini( $prompt, $ctx );
		if ( is_wp_error( $raw ) ) {
			return gaming_hub_ai_optimizer_fail( $result, $prior, $review, $raw->get_error_message(), $dry_run );
		}
	}

	$validated = gaming_hub_ai_optimizer_validate_config( $raw );
	if ( is_wp_error( $validated ) ) {
		return gaming_hub_ai_optimizer_fail( $result, $prior, $review, $validated->get_error_message(), $dry_run );
	}
	// Keep plan day aligned with the Looop/PV source we actually used.
	$validated['target_date']      = $target;
	$validated['forecast_pv_kwh']  = (float) $pv['forecast_pv_kwh'];
	$validated['afternoon_pv_kwh'] = (float) $pv['afternoon_pv_kwh'];
	$validated['price_spread']     = (float) ( $looop['price_spread'] ?? 0 );

	if ( ! $dry_run ) {
		$written = gaming_hub_ai_optimizer_write_config_atomic( $validated );
		if ( is_wp_error( $written ) ) {
			return gaming_hub_ai_optimizer_fail( $result, $prior, $review, $written->get_error_message(), $dry_run );
		}
		gaming_hub_ai_optimizer_append_insight(
			array(
				'ts'         => wp_date( 'c' ),
				'target'     => $validated['target_date'],
				'config'     => $validated,
				'loss_rate'  => $history['cumulative_loss_rate'],
				'breakeven'  => $looop['breakeven_spread'],
				'elapsed_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			)
		);
	}

	$subject = sprintf( '【EcoFlow AI最適化】%s 実績＆明日の運転計画', $review['date'] );
	$body    = gaming_hub_ai_optimizer_format_success_mail( $review, $validated, $looop );
	$mail_ok = false;
	if ( ! $dry_run ) {
		$mail_ok = gaming_hub_ai_optimizer_send_mail( $subject, $body );
	}

	$result['ok']      = true;
	$result['updated'] = ! $dry_run;
	$result['config']  = $validated;
	$result['mail']    = $dry_run ? 'skipped' : ( $mail_ok ? 'sent' : 'failed' );
	$result['context'] = array(
		'forecast_pv_kwh'      => $pv['forecast_pv_kwh'],
		'afternoon_pv_kwh'     => $pv['afternoon_pv_kwh'],
		'price_spread'         => $looop['price_spread'],
		'breakeven_spread'     => $looop['breakeven_spread'],
		'cumulative_loss_rate' => $history['cumulative_loss_rate'],
		'history_days'         => count( $history['days'] ),
	);

	return $result;
}

/**
 * Offline / test heuristic matching the same weather rules (no Gemini).
 *
 * @param array<string, mixed> $ctx Context.
 * @return array<string, mixed>
 */
function gaming_hub_ai_optimizer_heuristic_plan( array $ctx ) {
	$pv_day = (float) ( $ctx['pv']['forecast_pv_kwh'] ?? 0 );
	$pv_pm  = (float) ( $ctx['pv']['afternoon_pv_kwh'] ?? 0 );
	$be     = (float) ( $ctx['looop']['breakeven_spread'] ?? 10 );
	$spread = (float) ( $ctx['looop']['price_spread'] ?? 0 );
	$thresh = min( 30.0, max( 10.0, round( $be + 6.0, 2 ) ) );
	$target = (string) ( $ctx['pv']['target_date'] ?? wp_date( 'Y-m-d', strtotime( '+1 day' ) ) );
	$win    = $ctx['looop']['cheapest_window'] ?? null;

	$pro_start = '13:30';
	$pro_end   = '15:00';
	$pro_soc   = 90;
	$peak_s    = '15:00';

	if ( $pv_day >= 3.5 || $pv_pm >= 0.8 ) {
		$pro_soc   = 82;
		$pro_start = '13:45';
		$pro_end   = '15:00';
		$reason    = "高PV予測（{$pv_day} kWh / 午後 {$pv_pm} kWh）。午後の太陽光空き枠を残すため Pro 目標SOCを82%に抑え、補充電は13:45開始。しきい値は損益分岐{$be}円+マージンで{$thresh}円。";
	} elseif ( $pv_day >= 1.5 ) {
		$pro_soc = 90;
		$reason  = "中PV予測（{$pv_day} kWh）。Pro 目標90%、13:30補充電を維持。しきい値{$thresh}円（breakeven {$be}+余裕）。";
	} else {
		$pro_soc = 98;
		if ( is_array( $win ) && ! empty( $win['start'] ) && ! empty( $win['end'] ) ) {
			$pro_start = $win['start'];
			$pro_end   = $win['end'];
		} else {
			$pro_start = '01:00';
			$pro_end   = '04:00';
		}
		$reason = "低PV予測（{$pv_day} kWh / 午後 {$pv_pm}）。昼間太陽光が見込めないため最安帯 {$pro_start}〜{$pro_end} へ前倒しし目標SOC98%。しきい値{$thresh}円。";
	}

	$high = 0;
	$n    = 0;
	foreach ( $ctx['history']['days'] ?? array() as $d ) {
		if ( isset( $d['soc22_pro'] ) && is_numeric( $d['soc22_pro'] ) ) {
			$n++;
			if ( (float) $d['soc22_pro'] >= 15 ) {
				$high++;
			}
		}
	}
	if ( $n > 0 && ( $high / $n ) >= 0.5 ) {
		$peak_s  = '14:30';
		$reason .= ' 22時残SOC余り傾向のためピーク開始を14:30へ前倒し。';
	}

	// Pad reasoning to pass min length.
	while ( mb_strlen( $reason ) < 120 ) {
		$reason .= ' 累計ロス率とLooop単価スプレッドを踏まえ、充放電の経済合理性を優先した。';
	}

	return array(
		'target_date'            => $target,
		'updated_at'             => wp_date( 'c' ),
		'location'               => 'Tajimi, Gifu',
		'forecast_pv_kwh'        => $pv_day,
		'afternoon_pv_kwh'       => $pv_pm,
		'price_spread'           => $spread,
		'price_spread_threshold' => $thresh,
		'ai_reasoning'           => $reason,
		'pro'                    => array(
			'charge_start' => $pro_start,
			'charge_end'   => $pro_end,
			'target_soc'   => $pro_soc,
			'peak_start'   => $peak_s,
			'peak_end'     => '22:00',
		),
		'd1500'                  => array(
			'charge_hours' => 3,
			'target_soc'   => 100,
			'peak_start'   => $peak_s,
			'peak_end'     => '22:00',
		),
	);
}

/**
 * Failure path: keep prior config, warn by mail.
 *
 * @param array<string, mixed>      $result Base result.
 * @param array<string, mixed>|null $prior  Prior config.
 * @param array<string, mixed>      $review Today review.
 * @param string                    $error  Error message.
 * @param bool                      $dry_run Dry run.
 * @return array<string, mixed>
 */
function gaming_hub_ai_optimizer_fail( array $result, $prior, array $review, $error, $dry_run ) {
	$result['ok']      = false;
	$result['updated'] = false;
	$result['error']   = (string) $error;
	$result['config']  = $prior;

	$date    = $review['date'] ?? wp_date( 'Y-m-d' );
	$subject = sprintf( '【警告・EcoFlow AI最適化】%s 最適化スキップ（前日設定維持）', $date );
	$body    = "最適化をスキップし、既存の strategy_config.json を維持しました。\n\n";
	$body   .= 'エラー: ' . $error . "\n\n";
	$body   .= '対象予定日: ' . ( $result['target_date'] ?? '' ) . "\n";
	if ( is_array( $prior ) ) {
		$body .= '維持中の設定 target_date: ' . ( $prior['target_date'] ?? '—' ) . "\n";
		$body .= 'price_spread_threshold: ' . ( $prior['price_spread_threshold'] ?? '—' ) . "\n";
	} else {
		$body .= "既存ファイルなし（デフォルト未書き込み）。\n";
	}

	if ( ! $dry_run ) {
		$mail_ok         = gaming_hub_ai_optimizer_send_mail( $subject, $body );
		$result['mail']  = $mail_ok ? 'sent' : 'failed';
		gaming_hub_ai_optimizer_append_insight(
			array(
				'ts'     => wp_date( 'c' ),
				'target' => $result['target_date'],
				'error'  => $error,
				'skip'   => true,
			)
		);
	} else {
		$result['mail'] = 'skipped';
	}

	return $result;
}

/**
 * Dashboard card payload: strategy_config + today's PV actual vs forecast.
 * Falls back to safe “default running” when file missing or date mismatched.
 *
 * @return array<string, mixed>
 */
function gaming_hub_ecoflow_ai_strategy_card_payload() {
	$today     = wp_date( 'Y-m-d' );
	$tomorrow  = wp_date( 'Y-m-d', strtotime( '+1 day' ) );
	$yesterday = wp_date( 'Y-m-d', strtotime( '-1 day' ) );
	$default   = gaming_hub_ai_optimizer_default_config( $tomorrow );
	$config    = gaming_hub_ai_optimizer_read_config();

	$target = is_array( $config ) ? (string) ( $config['target_date'] ?? '' ) : '';
	// Prefer today/tomorrow. If overnight catch-up has not run yet, keep yesterday's AI plan
	// visible instead of wiping to hardcoded defaults.
	$usable = is_array( $config ) && ( $target === $today || $target === $tomorrow || $target === $yesterday );

	$source = $usable ? $config : $default;
	$mode   = ( is_array( $config ) && ( $target === $today || $target === $tomorrow ) )
		? 'ai'
		: ( ( is_array( $config ) && $target === $yesterday ) ? 'stale' : 'default' );

	$actual_pv = 0.0;
	if ( function_exists( 'gaming_hub_ecoflow_energy_month_days' ) ) {
		$log = gaming_hub_ecoflow_energy_month_days( substr( $today, 0, 7 ) );
		$row = isset( $log[ $today ] ) && is_array( $log[ $today ] ) ? $log[ $today ] : null;
		if ( $row ) {
			$bal       = gaming_hub_ecoflow_energy_day_balance( $row );
			$actual_pv = null !== ( $bal['solar_kwh'] ?? null ) ? (float) $bal['solar_kwh'] : 0.0;
		}
	}
	if ( $actual_pv <= 0 && function_exists( 'gaming_hub_ecoflow_energy_today_solar' ) ) {
		$solar     = gaming_hub_ecoflow_energy_today_solar( null );
		$pro_wh    = max( 0.0, (float) ( $solar['pro_wh'] ?? 0 ) );
		$delta_wh  = max( 0.0, (float) ( $solar['delta_wh'] ?? 0 ) ) + max( 0.0, (float) ( $solar['pro_lv_wh'] ?? 0 ) );
		$actual_pv = round( ( $pro_wh + $delta_wh ) / 1000.0, 2 );
	}
	$actual_pv = round( max( 0.0, $actual_pv ), 2 );

	$forecast_pv = null;
	$compare_ok  = false;
	if ( $usable && $target === $today ) {
		$forecast_pv = round( max( 0.0, (float) ( $source['forecast_pv_kwh'] ?? 0 ) ), 2 );
		$compare_ok  = true;
	} elseif ( $usable && ( $target === $tomorrow || $target === $yesterday ) ) {
		// Tomorrow plan, or yesterday plan kept overnight until catch-up rewrite.
		$forecast_pv = round( max( 0.0, (float) ( $source['forecast_pv_kwh'] ?? 0 ) ), 2 );
		$compare_ok  = false;
	}

	$achievement = null;
	$delta_kwh   = null;
	$progress    = 0.0;
	if ( $compare_ok && null !== $forecast_pv ) {
		$delta_kwh = round( $actual_pv - $forecast_pv, 2 );
		if ( $forecast_pv > 0.01 ) {
			$achievement = round( ( $actual_pv / $forecast_pv ) * 100, 1 );
			$progress    = max( 0.0, min( 100.0, $achievement ) );
		} elseif ( $actual_pv > 0 ) {
			$achievement = 100.0;
			$progress    = 100.0;
		}
	}

	$pro = is_array( $source['pro'] ?? null ) ? $source['pro'] : $default['pro'];
	$d15 = is_array( $source['d1500'] ?? null ) ? $source['d1500'] : $default['d1500'];

	return array(
		'mode'                   => $mode,
		'today'                  => $today,
		'target_date'            => (string) ( $source['target_date'] ?? $tomorrow ),
		'location'               => (string) ( $source['location'] ?? 'Tajimi, Gifu' ),
		'forecast_pv_kwh'        => $forecast_pv,
		'afternoon_pv_kwh'       => isset( $source['afternoon_pv_kwh'] ) ? round( (float) $source['afternoon_pv_kwh'], 2 ) : null,
		'actual_pv_kwh'          => $actual_pv,
		'pv_compare_ready'       => $compare_ok,
		'pv_achievement_pct'     => $achievement,
		'pv_delta_kwh'           => $delta_kwh,
		'pv_progress_pct'        => $progress,
		'price_spread'           => isset( $source['price_spread'] ) ? round( (float) $source['price_spread'], 2 ) : null,
		'price_spread_threshold' => isset( $source['price_spread_threshold'] ) ? round( (float) $source['price_spread_threshold'], 2 ) : null,
		'ai_reasoning'           => (string) ( $source['ai_reasoning'] ?? '' ),
		'updated_at'             => (string) ( $source['updated_at'] ?? '' ),
		'pro'                    => array(
			'charge_start' => (string) ( $pro['charge_start'] ?? '13:30' ),
			'charge_end'   => (string) ( $pro['charge_end'] ?? '15:00' ),
			'target_soc'   => (int) ( $pro['target_soc'] ?? 80 ),
			'peak_start'   => (string) ( $pro['peak_start'] ?? '15:00' ),
			'peak_end'     => (string) ( $pro['peak_end'] ?? '22:00' ),
		),
		'd1500'                  => array(
			'charge_hours' => (int) ( $d15['charge_hours'] ?? 3 ),
			'target_soc'   => (int) ( $d15['target_soc'] ?? 100 ),
			'peak_start'   => (string) ( $d15['peak_start'] ?? '15:00' ),
			'peak_end'     => (string) ( $d15['peak_end'] ?? '22:00' ),
		),
	);
}

/**
 * Hourly guard: evening plan for tomorrow, morning catch-up for today.
 */
function gaming_hub_ai_optimizer_cron() {
	if ( ! function_exists( 'gaming_hub_ai_optimizer_run' ) ) {
		return;
	}
	if ( ! getenv( 'GEMINI_API_KEY' ) ) {
		return;
	}

	$hour   = (int) wp_date( 'G' );
	$today  = wp_date( 'Y-m-d' );
	$config = gaming_hub_ai_optimizer_read_config();
	$target = is_array( $config ) ? (string) ( $config['target_date'] ?? '' ) : '';

	$evening = ( $hour >= 20 && $hour <= 22 );
	$morning = ( $hour >= 5 && $hour <= 9 && $target !== $today );

	if ( ! $evening && ! $morning ) {
		return;
	}

	// Avoid re-running every hour once today's/tomorrow's plan already exists.
	if ( $evening && ( $target === wp_date( 'Y-m-d', strtotime( '+1 day' ) ) || $target === $today ) ) {
		// Allow one rewrite in the evening window for tomorrow after first catch-up.
		if ( $target === wp_date( 'Y-m-d', strtotime( '+1 day' ) ) ) {
			return;
		}
	}
	if ( $morning && $target === $today ) {
		return;
	}

	gaming_hub_ai_optimizer_run( false );
}

/**
 * Schedule hourly AI optimizer check.
 */
function gaming_hub_ai_optimizer_schedule_cron() {
	$hook = 'gaming_hub_ai_optimizer_cron';
	if ( ! wp_next_scheduled( $hook ) ) {
		wp_schedule_event( time() + 120, 'hourly', $hook );
	}
}

add_action( 'gaming_hub_ai_optimizer_cron', 'gaming_hub_ai_optimizer_cron' );
add_action( 'init', 'gaming_hub_ai_optimizer_schedule_cron', 40 );
