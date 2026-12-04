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
$is_ai     = 'ai' === $mode;
$forecast  = $card['forecast_pv_kwh'] ?? null;
$actual    = isset( $card['actual_pv_kwh'] ) ? (float) $card['actual_pv_kwh'] : 0.0;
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

$fmt_kwh = static function ( $v ) {
	if ( null === $v || '' === $v ) {
		return '—';
	}
	return number_format( (float) $v, 2 ) . ' kWh';
};
$fmt_yen = static function ( $v ) {
	if ( null === $v || '' === $v ) {
		return '—';
	}
	return number_format( (float) $v, 1 ) . ' 円';
};
$delta_label = '—';
if ( null !== $delta ) {
	$sign        = (float) $delta >= 0 ? '+' : '';
	$delta_label = $sign . number_format( (float) $delta, 2 ) . ' kWh';
}
?>
<section
	class="ecoflow-ai-strategy<?php echo $is_ai ? ' is-ai' : ' is-default'; ?>"
	aria-label="<?php esc_attr_e( 'AI strategy and PV forecast', 'gaming-hub' ); ?>"
	data-ecoflow-ai-strategy
	data-mode="<?php echo esc_attr( $mode ); ?>"
>
	<div class="ecoflow-ai-strategy-head">
		<div>
			<p class="ecoflow-plan-kicker"><?php esc_html_e( 'AI STRATEGY', 'gaming-hub' ); ?></p>
			<h3><?php esc_html_e( 'AI戦略＆PV予測比較', 'gaming-hub' ); ?></h3>
			<p class="ecoflow-plan-note">
				<?php
				if ( $is_ai ) {
					echo esc_html(
						sprintf(
							/* translators: 1: target date, 2: location */
							__( '対象日 %1$s · %2$s', 'gaming-hub' ),
							$target,
							(string) ( $card['location'] ?? 'Tajimi, Gifu' )
						)
					);
				} else {
					esc_html_e( 'strategy_config なし／日付不一致のためデフォルト稼働中', 'gaming-hub' );
				}
				?>
			</p>
		</div>
		<span class="ecoflow-ai-strategy-badge"><?php echo $is_ai ? esc_html__( 'AI適用中', 'gaming-hub' ) : esc_html__( 'デフォルト稼働中', 'gaming-hub' ); ?></span>
	</div>

	<div class="ecoflow-ai-strategy-grid">
		<div class="ecoflow-ai-strategy-pv">
			<p class="ecoflow-ai-strategy-label"><?php esc_html_e( '多治見市 予想PV vs 本日実績', 'gaming-hub' ); ?></p>
			<div class="ecoflow-ai-strategy-pv-nums">
				<div>
					<span><?php echo $compare ? esc_html__( 'AI予測', 'gaming-hub' ) : esc_html__( '予想PV', 'gaming-hub' ); ?></span>
					<strong><?php echo esc_html( $fmt_kwh( $forecast ) ); ?></strong>
				</div>
				<div>
					<span><?php esc_html_e( '本日実績', 'gaming-hub' ); ?></span>
					<strong><?php echo esc_html( $fmt_kwh( $actual ) ); ?></strong>
				</div>
				<div>
					<span><?php esc_html_e( '達成率', 'gaming-hub' ); ?></span>
					<strong><?php echo null !== $ach ? esc_html( number_format( (float) $ach, 1 ) . '%' ) : '—'; ?></strong>
				</div>
				<div>
					<span><?php esc_html_e( '差分', 'gaming-hub' ); ?></span>
					<strong class="<?php echo null !== $delta && (float) $delta < 0 ? 'is-neg' : 'is-pos'; ?>"><?php echo esc_html( $delta_label ); ?></strong>
				</div>
			</div>
			<div class="ecoflow-ai-strategy-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) round( $progress ) ); ?>" aria-label="<?php esc_attr_e( 'PV forecast achievement', 'gaming-hub' ); ?>">
				<span style="width: <?php echo esc_attr( (string) round( $progress, 1 ) ); ?>%;"></span>
			</div>
			<?php if ( ! $compare && $is_ai && $target !== $today ) : ?>
				<p class="ecoflow-ai-strategy-hint"><?php esc_html_e( '予測は翌日分。本日の達成率は target_date が本日の設定で表示されます。', 'gaming-hub' ); ?></p>
			<?php elseif ( ! $is_ai ) : ?>
				<p class="ecoflow-ai-strategy-hint"><?php esc_html_e( 'AI最適化が走ると予測比較と考察が表示されます。', 'gaming-hub' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="ecoflow-ai-strategy-params">
			<p class="ecoflow-ai-strategy-label"><?php esc_html_e( 'Looop単価差・適用スケジュール', 'gaming-hub' ); ?></p>
			<ul class="ecoflow-ai-strategy-list">
				<li>
					<span><?php esc_html_e( '想定単価差', 'gaming-hub' ); ?></span>
					<strong><?php echo esc_html( $fmt_yen( $spread ) ); ?></strong>
					<small><?php echo esc_html( sprintf( __( 'しきい値 %s', 'gaming-hub' ), $fmt_yen( $thresh ) ) ); ?></small>
				</li>
				<li>
					<span>DELTA 3 Pro</span>
					<strong>
						<?php
						echo esc_html(
							sprintf(
								'%s–%s → %d%% / 放電 %s–%s',
								(string) ( $pro['charge_start'] ?? '—' ),
								(string) ( $pro['charge_end'] ?? '—' ),
								(int) ( $pro['target_soc'] ?? 0 ),
								(string) ( $pro['peak_start'] ?? '—' ),
								(string) ( $pro['peak_end'] ?? '—' )
							)
						);
						?>
					</strong>
				</li>
				<li>
					<span>DELTA 3 1500</span>
					<strong>
						<?php
						echo esc_html(
							sprintf(
								__( '最安 %d時間 → %d%% / 放電 %s–%s', 'gaming-hub' ),
								(int) ( $d15['charge_hours'] ?? 0 ),
								(int) ( $d15['target_soc'] ?? 0 ),
								(string) ( $d15['peak_start'] ?? '—' ),
								(string) ( $d15['peak_end'] ?? '—' )
							)
						);
						?>
					</strong>
				</li>
			</ul>
		</div>
	</div>

	<div class="ecoflow-ai-strategy-reason">
		<p class="ecoflow-ai-strategy-label"><?php esc_html_e( 'AI考察', 'gaming-hub' ); ?></p>
		<p class="ecoflow-ai-strategy-text"><?php echo esc_html( $reasoning ); ?></p>
	</div>
</section>
