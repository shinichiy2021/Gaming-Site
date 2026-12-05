<?php
/**
 * AI strategy & PV forecast comparison card (dark dashboard).
 *
 * @package Gaming_Hub
 *
 * @var array<string, mixed> $card Card payload from gaming_hub_ecoflow_ai_strategy_card_payload().
 */

$card = isset( $args['card'] ) && is_array( $args['card'] ) ? $args['card'] : array();
if ( ! $card && function_exists( 'gaming_hub_ecoflow_ai_strategy_card_payload' ) ) {
	$card = gaming_hub_ecoflow_ai_strategy_card_payload();
}

$mode      = (string) ( $card['mode'] ?? 'default' );
$is_ai     = ( 'ai' === $mode || 'stale' === $mode );
$is_stale  = ( 'stale' === $mode );
$forecast  = $card['forecast_pv_kwh'] ?? null;
$actual    = isset( $card['actual_pv_kwh'] ) ? (float) $card['actual_pv_kwh'] : 0.0;
$afternoon = $card['afternoon_pv_kwh'] ?? null;
$ach       = $card['pv_achievement_pct'] ?? null;
$delta     = $card['pv_delta_kwh'] ?? null;
$progress  = isset( $card['pv_progress_pct'] ) ? (float) $card['pv_progress_pct'] : 0.0;
$compare   = ! empty( $card['pv_compare_ready'] );
$pro       = is_array( $card['pro'] ?? null ) ? $card['pro'] : array();
$d15       = is_array( $card['d1500'] ?? null ) ? $card['d1500'] : array();
$reasoning = (string) ( $card['ai_reasoning'] ?? '' );
$spread    = $card['price_spread'] ?? null;
$thresh    = $card['price_spread_threshold'] ?? null;
$target    = (string) ( $card['target_date'] ?? '' );
$today     = (string) ( $card['today'] ?? wp_date( 'Y-m-d' ) );

$fmt_kwh = static function ( $v, $digits = 2 ) {
	if ( null === $v || '' === $v ) {
		return '—';
	}
	return number_format( (float) $v, $digits );
};
$fmt_yen = static function ( $v ) {
	if ( null === $v || '' === $v ) {
		return '—';
	}
	return number_format( (float) $v, 1 );
};

$delta_label = '—';
$delta_class = '';
if ( null !== $delta ) {
	$sign        = (float) $delta >= 0 ? '+' : '';
	$delta_label = $sign . number_format( (float) $delta, 2 ) . ' kWh';
	$delta_class = (float) $delta < 0 ? 'is-neg' : 'is-pos';
}

$ach_label = null !== $ach ? number_format( (float) $ach, 1 ) . '%' : '—';
$progress  = max( 0.0, min( 100.0, $progress ) );
$ring_deg  = round( $progress * 3.6, 1 );

// Dual bar heights for forecast vs actual (relative to max of the two).
$pv_max   = max( 0.01, (float) ( $forecast ?? 0 ), $actual );
$fc_h     = null !== $forecast ? max( 8, min( 100, ( (float) $forecast / $pv_max ) * 100 ) ) : 8;
$act_h    = max( 8, min( 100, ( $actual / $pv_max ) * 100 ) );

// Spread vs threshold meter (cap display at 2× threshold for scale).
$spread_n  = null !== $spread ? (float) $spread : 0.0;
$thresh_n  = null !== $thresh ? max( 0.1, (float) $thresh ) : 15.0;
$spread_pct = max( 0.0, min( 100.0, ( $spread_n / ( $thresh_n * 2.0 ) ) * 100.0 ) );
$thresh_pct = max( 0.0, min( 100.0, ( $thresh_n / ( $thresh_n * 2.0 ) ) * 100.0 ) );
$spread_ok  = null !== $spread && null !== $thresh && $spread_n >= $thresh_n;

$hhmm_to_pct = static function ( $hhmm ) {
	if ( ! is_string( $hhmm ) || ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $hhmm, $m ) ) {
		return null;
	}
	$mins = ( (int) $m[1] * 60 ) + (int) $m[2];
	return max( 0.0, min( 100.0, ( $mins / ( 24 * 60 ) ) * 100.0 ) );
};

$pro_charge_a = $hhmm_to_pct( $pro['charge_start'] ?? null );
$pro_charge_b = $hhmm_to_pct( $pro['charge_end'] ?? null );
$pro_peak_a   = $hhmm_to_pct( $pro['peak_start'] ?? null );
$pro_peak_b   = $hhmm_to_pct( $pro['peak_end'] ?? null );
$d_peak_a     = $hhmm_to_pct( $d15['peak_start'] ?? null );
$d_peak_b     = $hhmm_to_pct( $d15['peak_end'] ?? null );

$target_label = $target;
if ( $target === $today ) {
	$target_label = $target . '（本日）';
} elseif ( $target === wp_date( 'Y-m-d', strtotime( '+1 day' ) ) ) {
	$target_label = $target . '（明日）';
} elseif ( $target === wp_date( 'Y-m-d', strtotime( '-1 day' ) ) ) {
	$target_label = $target . '（昨日）';
}
?>
<section
	class="ecoflow-ai-strategy<?php echo $is_ai ? ( $is_stale ? ' is-stale' : ' is-ai' ) : ' is-default'; ?><?php echo $compare ? ' has-compare' : ''; ?>"
	aria-label="<?php esc_attr_e( 'AI strategy and PV forecast', 'gaming-hub' ); ?>"
	data-ecoflow-ai-strategy
	data-mode="<?php echo esc_attr( $mode ); ?>"
>
	<div class="ecoflow-ai-strategy-head">
		<div class="ecoflow-ai-strategy-head-copy">
			<p class="ecoflow-plan-kicker"><?php esc_html_e( 'AI STRATEGY', 'gaming-hub' ); ?></p>
			<h3><?php esc_html_e( 'AI戦略＆PV予測比較', 'gaming-hub' ); ?></h3>
			<p class="ecoflow-ai-strategy-meta">
				<?php if ( $is_ai ) : ?>
					<span class="ecoflow-ai-strategy-chip"><?php echo esc_html( $target_label ); ?></span>
					<span class="ecoflow-ai-strategy-chip is-muted"><?php echo esc_html( (string) ( $card['location'] ?? 'Tajimi, Gifu' ) ); ?></span>
					<?php if ( null !== $afternoon ) : ?>
						<span class="ecoflow-ai-strategy-chip is-muted"><?php echo esc_html( sprintf( '午後予想 %s kWh', $fmt_kwh( $afternoon ) ) ); ?></span>
					<?php endif; ?>
					<?php if ( $is_stale ) : ?>
						<span class="ecoflow-ai-strategy-chip is-warn"><?php esc_html_e( '前日設定（更新待ち）', 'gaming-hub' ); ?></span>
					<?php endif; ?>
				<?php else : ?>
					<span class="ecoflow-ai-strategy-chip is-warn"><?php esc_html_e( '設定なし / 日付不一致', 'gaming-hub' ); ?></span>
				<?php endif; ?>
			</p>
		</div>
		<span class="ecoflow-ai-strategy-badge">
			<?php
			if ( $is_stale ) {
				esc_html_e( '前日AI設定', 'gaming-hub' );
			} elseif ( $is_ai ) {
				esc_html_e( 'AI適用中', 'gaming-hub' );
			} else {
				esc_html_e( 'デフォルト稼働中', 'gaming-hub' );
			}
			?>
		</span>
	</div>

	<div class="ecoflow-ai-strategy-grid">
		<div class="ecoflow-ai-strategy-panel ecoflow-ai-strategy-pv">
			<p class="ecoflow-ai-strategy-label"><?php esc_html_e( '多治見市 PV予測 vs 実績', 'gaming-hub' ); ?></p>

			<div class="ecoflow-ai-strategy-pv-main">
				<div
					class="ecoflow-ai-strategy-ring"
					style="--ring-deg: <?php echo esc_attr( (string) $ring_deg ); ?>deg;"
					role="img"
					aria-label="<?php echo esc_attr( sprintf( __( '達成率 %s', 'gaming-hub' ), $ach_label ) ); ?>"
				>
					<div class="ecoflow-ai-strategy-ring-inner">
						<span class="ecoflow-ai-strategy-ring-kicker"><?php esc_html_e( '達成率', 'gaming-hub' ); ?></span>
						<strong><?php echo esc_html( $ach_label ); ?></strong>
						<small class="<?php echo esc_attr( $delta_class ); ?>"><?php echo esc_html( $delta_label ); ?></small>
					</div>
				</div>

				<div class="ecoflow-ai-strategy-duel" aria-hidden="true">
					<div class="ecoflow-ai-strategy-duel-col">
						<div class="ecoflow-ai-strategy-duel-track">
							<span class="ecoflow-ai-strategy-duel-bar is-forecast" style="height: <?php echo esc_attr( (string) round( $fc_h, 1 ) ); ?>%;"></span>
						</div>
						<span class="ecoflow-ai-strategy-duel-val"><?php echo esc_html( $fmt_kwh( $forecast ) ); ?></span>
						<span class="ecoflow-ai-strategy-duel-lab"><?php echo $compare ? esc_html__( 'AI予測', 'gaming-hub' ) : esc_html__( '予想', 'gaming-hub' ); ?></span>
					</div>
					<div class="ecoflow-ai-strategy-duel-col">
						<div class="ecoflow-ai-strategy-duel-track">
							<span class="ecoflow-ai-strategy-duel-bar is-actual" style="height: <?php echo esc_attr( (string) round( $act_h, 1 ) ); ?>%;"></span>
						</div>
						<span class="ecoflow-ai-strategy-duel-val"><?php echo esc_html( $fmt_kwh( $actual ) ); ?></span>
						<span class="ecoflow-ai-strategy-duel-lab"><?php esc_html_e( '本日実績', 'gaming-hub' ); ?></span>
					</div>
				</div>
			</div>

			<div class="ecoflow-ai-strategy-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) round( $progress ) ); ?>" aria-label="<?php esc_attr_e( 'PV forecast achievement', 'gaming-hub' ); ?>">
				<span style="width: <?php echo esc_attr( (string) round( $progress, 1 ) ); ?>%;"></span>
			</div>
			<div class="ecoflow-ai-strategy-bar-caption">
				<span>0%</span>
				<span>100%</span>
			</div>

			<?php if ( ! $compare && $is_ai && $target !== $today ) : ?>
				<p class="ecoflow-ai-strategy-hint"><?php esc_html_e( 'いま表示中の予測は翌日分です。達成率は対象日が本日のときに比較されます。', 'gaming-hub' ); ?></p>
			<?php elseif ( ! $is_ai ) : ?>
				<p class="ecoflow-ai-strategy-hint"><?php esc_html_e( 'AI最適化が走ると予測比較と考察が表示されます。', 'gaming-hub' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="ecoflow-ai-strategy-panel ecoflow-ai-strategy-params">
			<p class="ecoflow-ai-strategy-label"><?php esc_html_e( '単価差と運転スケジュール', 'gaming-hub' ); ?></p>

			<div class="ecoflow-ai-strategy-spread <?php echo $spread_ok ? 'is-ok' : 'is-low'; ?>">
				<div class="ecoflow-ai-strategy-spread-head">
					<span><?php esc_html_e( 'Looop 想定単価差', 'gaming-hub' ); ?></span>
					<strong><?php echo esc_html( $fmt_yen( $spread ) ); ?><small>円</small></strong>
				</div>
				<div class="ecoflow-ai-strategy-spread-track" aria-hidden="true">
					<span class="ecoflow-ai-strategy-spread-fill" style="width: <?php echo esc_attr( (string) round( $spread_pct, 1 ) ); ?>%;"></span>
					<span class="ecoflow-ai-strategy-spread-mark" style="left: <?php echo esc_attr( (string) round( $thresh_pct, 1 ) ); ?>%;" title="<?php echo esc_attr( sprintf( 'しきい値 %s円', $fmt_yen( $thresh ) ) ); ?>"></span>
				</div>
				<div class="ecoflow-ai-strategy-spread-caption">
					<span><?php echo $spread_ok ? esc_html__( 'しきい値以上 · 充放電メリットあり', 'gaming-hub' ) : esc_html__( 'しきい値未満 · 控えめ運転', 'gaming-hub' ); ?></span>
					<span><?php echo esc_html( sprintf( __( '判定しきい値 %s円', 'gaming-hub' ), $fmt_yen( $thresh ) ) ); ?></span>
				</div>
			</div>

			<div class="ecoflow-ai-strategy-devices">
				<article class="ecoflow-ai-strategy-device">
					<header>
						<span class="ecoflow-ai-strategy-device-name">DELTA 3 Pro</span>
						<strong class="ecoflow-ai-strategy-soc"><?php echo esc_html( (string) (int) ( $pro['target_soc'] ?? 0 ) ); ?><small>%</small></strong>
					</header>
					<div class="ecoflow-ai-strategy-timeline" aria-hidden="true">
						<?php if ( null !== $pro_charge_a && null !== $pro_charge_b && $pro_charge_b > $pro_charge_a ) : ?>
							<span class="is-charge" style="left: <?php echo esc_attr( (string) $pro_charge_a ); ?>%; width: <?php echo esc_attr( (string) ( $pro_charge_b - $pro_charge_a ) ); ?>%;"></span>
						<?php endif; ?>
						<?php if ( null !== $pro_peak_a && null !== $pro_peak_b && $pro_peak_b > $pro_peak_a ) : ?>
							<span class="is-peak" style="left: <?php echo esc_attr( (string) $pro_peak_a ); ?>%; width: <?php echo esc_attr( (string) ( $pro_peak_b - $pro_peak_a ) ); ?>%;"></span>
						<?php endif; ?>
					</div>
					<dl class="ecoflow-ai-strategy-device-meta">
						<div>
							<dt><?php esc_html_e( '補充電', 'gaming-hub' ); ?></dt>
							<dd><?php echo esc_html( sprintf( '%s–%s', (string) ( $pro['charge_start'] ?? '—' ), (string) ( $pro['charge_end'] ?? '—' ) ) ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( '放電', 'gaming-hub' ); ?></dt>
							<dd><?php echo esc_html( sprintf( '%s–%s', (string) ( $pro['peak_start'] ?? '—' ), (string) ( $pro['peak_end'] ?? '—' ) ) ); ?></dd>
						</div>
					</dl>
				</article>

				<article class="ecoflow-ai-strategy-device">
					<header>
						<span class="ecoflow-ai-strategy-device-name">DELTA 3 1500</span>
						<strong class="ecoflow-ai-strategy-soc"><?php echo esc_html( (string) (int) ( $d15['target_soc'] ?? 0 ) ); ?><small>%</small></strong>
					</header>
					<div class="ecoflow-ai-strategy-timeline" aria-hidden="true">
						<?php if ( null !== $d_peak_a && null !== $d_peak_b && $d_peak_b > $d_peak_a ) : ?>
							<span class="is-peak" style="left: <?php echo esc_attr( (string) $d_peak_a ); ?>%; width: <?php echo esc_attr( (string) ( $d_peak_b - $d_peak_a ) ); ?>%;"></span>
						<?php endif; ?>
					</div>
					<dl class="ecoflow-ai-strategy-device-meta">
						<div>
							<dt><?php esc_html_e( '最安充電', 'gaming-hub' ); ?></dt>
							<dd><?php echo esc_html( sprintf( __( '%d時間', 'gaming-hub' ), (int) ( $d15['charge_hours'] ?? 0 ) ) ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( '放電', 'gaming-hub' ); ?></dt>
							<dd><?php echo esc_html( sprintf( '%s–%s', (string) ( $d15['peak_start'] ?? '—' ), (string) ( $d15['peak_end'] ?? '—' ) ) ); ?></dd>
						</div>
					</dl>
				</article>
			</div>

			<div class="ecoflow-ai-strategy-legend" aria-hidden="true">
				<span class="is-charge"><?php esc_html_e( '補充電', 'gaming-hub' ); ?></span>
				<span class="is-peak"><?php esc_html_e( 'ピーク放電', 'gaming-hub' ); ?></span>
			</div>
		</div>
	</div>

	<div class="ecoflow-ai-strategy-reason">
		<p class="ecoflow-ai-strategy-label"><?php esc_html_e( 'AI考察', 'gaming-hub' ); ?></p>
		<p class="ecoflow-ai-strategy-text"><?php echo esc_html( $reasoning ); ?></p>
	</div>
</section>
